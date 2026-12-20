<?php

namespace App\Http\Controllers\Api;

use App\Services\Mpwa\MpwaClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Apakah sebuah nomor terdaftar di WhatsApp.
 *
 * JAWABANNYA HANYA PUNYA DUA NILAI: "terbukti ada" atau "belum bisa
 * dipastikan". Tidak pernah "terbukti tidak ada".
 *
 * Itu bukan kehati-hatian berlebihan, melainkan batas nyata dari alat yang
 * dipakai. Baileys MEMBUANG entri nomor yang tidak terdaftar dari hasilnya
 * (`results.list.filter(a => !!a.contact)`), jadi nomor yang tidak ada tiba di
 * sini sebagai daftar kosong — tidak bisa dibedakan dari "sesi pengirim sedang
 * bermasalah". Uraian lengkapnya ada di MpwaClient::cekNomorRinci.
 *
 * Memaksakan `false` di balasan API akan mengubah keterbatasan itu menjadi
 * VONIS yang dipercaya pemanggil. Di dalam aplikasi ini, kesalahan persis itu
 * pernah membuang 193 kontak yang sudah tervalidasi valid dalam satu hari
 * (8 Agu 2026). Pemanggil API tidak punya cara mengetahui hal tersebut, jadi
 * batasnya harus terlihat dari bentuk balasannya sendiri: `terdaftar` bernilai
 * `true` atau `null`, dan `pasti` menyatakan mana yang sedang terjadi.
 */
class CekNomorController extends ApiController
{
    /** Kode yang berarti gerbang MENOLAK MENJAWAB, bukan menjawab "tidak". */
    private const KODE_GERBANG_MENOLAK = [401, 403, 429, 500, 502, 503, 504];

    public function __construct(private readonly MpwaClient $mpwa) {}

    public function __invoke(Request $request): JsonResponse
    {
        $data = $this->validasi($request, [
            'pengirim' => ['required', 'string', 'max:60'],
            'nomor' => ['required', 'string', 'max:32'],
        ]);

        // Pemeriksaan ini menempuh sesi WhatsApp milik sebuah nomor pengirim,
        // jadi ia butuh nomor yang benar-benar boleh dipakai pemegang kunci —
        // bukan nama device sembarangan.
        $device = $this->nomorPengirim($request, (string) $data['pengirim']);
        $tujuan = $this->nomorTujuan((string) $data['nomor']);

        if (! $device->terhubung()) {
            return $this->gagal(
                "Nomor pengirim {$device->nama} sedang tidak tersambung, jadi tidak bisa dipakai memeriksa.",
                400,
            );
        }

        $uji = $this->mpwa->cekNomorRinci($device->nama, $tujuan);
        $kode = (int) $uji['kode'];

        if (in_array($kode, self::KODE_GERBANG_MENOLAK, true)) {
            // Diteruskan sebagai 429 kalau memang soal laju, supaya pemanggil
            // tahu ia cukup menunggu; selain itu 500, karena yang bermasalah
            // pihak kami. Kode mentah gerbang TIDAK diteruskan apa adanya —
            // 401/403 dari gerbang berarti rahasia antar-server salah setel, dan
            // meneruskannya akan terbaca pemanggil sebagai "kunci API saya
            // ditolak" lalu ia menerbitkan kunci baru yang tidak memperbaiki apa
            // pun.
            return $this->gagal(
                'Gerbang sedang tidak bisa menjawab. Coba lagi sebentar lagi.',
                $kode === 429 ? 429 : 500,
            );
        }

        // `ada === false` tidak pernah terjadi lewat jalur ini (lihat catatan
        // kelas). Kalaupun suatu hari gerbang berubah dan mengirimkannya,
        // diperlakukan sebagai "belum bisa dipastikan" — bukan sebagai vonis
        // baru yang diam-diam masuk ke balasan API.
        $terbukti = $uji['ada'] === true;
        $pengirimBermasalah = ($uji['pengirim_bermasalah'] ?? false) === true;

        return $this->sukses([
            'nomor' => $tujuan,
            'terdaftar' => $terbukti ? true : null,
            'pasti' => $terbukti,
            'pengirim' => $device->nama,
        ], $terbukti
            ? 'Nomor ini terdaftar di WhatsApp.'
            : ($pengirimBermasalah
                ? "Sesi nomor pengirim {$device->nama} tidak menjawab, jadi status nomor ini belum bisa dipastikan."
                : 'Belum bisa dipastikan — WhatsApp tidak melaporkan nomor ini sebagai terdaftar, dan ketiadaannya tidak bisa dibuktikan.'));
    }
}
