<?php

namespace App\Http\Controllers\Api;

use App\Models\Pengaturan;
use App\Models\WaDevice;
use App\Models\WaSendLog;
use App\Rules\UrlGerbang;
use App\Services\Mpwa\MpwaClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

/**
 * Kirim pesan lewat API publik.
 *
 * SETIAP KIRIMAN DI SINI WAJIB MENCATAT WaSendLog.
 *
 * `wa_send_logs` adalah SATU-SATUNYA sumber kebenaran kuota harian dan
 * pemanasan — WaDevice::terpakaiHariIni() menghitung dari sana, bukan dari
 * kolom penghitung mana pun. API yang mengirim tanpa mencatat membuat SELURUH
 * pengaman anti-ban buta terhadapnya: nomor yang sudah mengirim 200 pesan lewat
 * API tetap terbaca "belum mengirim apa-apa", lalu kampanye dan balasan Inbox
 * menumpuk jatah penuhnya di atas itu. Itu cara paling cepat membuat nomor
 * kena banned, dan tidak ada satu pun layar yang akan memperlihatkannya.
 *
 * Kesalahan yang sama pernah terjadi pada balasan Inbox (lihat catatan panjang
 * di InboxController::balas) — bedanya, di sana volumenya dibatasi kecepatan
 * jari manusia. Di sini tidak ada batas seperti itu.
 *
 * `asal` diisi ASAL_API supaya kiriman ini bisa dipisahkan dari kampanye dan
 * inbox saat mendiagnosis; `tipe` diisi jenis pesannya, karena untuk media,
 * lokasi, dan vcard isi yang tercatat memang bukan teks yang dibaca penerima.
 *
 * YANG SENGAJA TIDAK DIBERLAKUKAN DI SINI
 *
 * PenjagaKirim::bolehKirimKe() — aturan "satu nomor cukup sekali sehari" —
 * TIDAK dipakai. Aturan itu pengaman terhadap kampanye promosi yang tumpang
 * tindih. API dipakai untuk pesan transaksional (OTP, tagihan, notifikasi
 * pesanan), dan di sana orang yang sama memang wajar menerima beberapa pesan
 * dalam sehari. Memakainya di sini akan menelan pesan kedua tanpa jejak yang
 * bisa dimengerti pemanggil.
 */
class KirimController extends ApiController
{
    public function __construct(private readonly MpwaClient $mpwa) {}

    public function teks(Request $request): JsonResponse
    {
        $data = $this->validasi($request, $this->aturanUmum() + [
            'pesan' => ['required', 'string', 'max:4000'],
            'footer' => ['nullable', 'string', 'max:200'],
        ]);

        return $this->kirim($request, $data, WaSendLog::TIPE_TEKS, $data['pesan'],
            fn (WaDevice $d, string $tujuan) => $this->mpwa->kirimTeks(
                $d->nama, $tujuan, $data['pesan'], $data['footer'] ?? null,
            ));
    }

    public function media(Request $request): JsonResponse
    {
        $data = $this->validasi($request, $this->aturanUmum() + [
            // Gerbang mengunduh sendiri berkasnya dari URL ini, jadi ia harus
            // bisa dijangkau dari server — bukan dari peramban pemanggil.
            'url' => ['required', 'string', 'max:2048', new UrlGerbang],
            'tipe' => ['required', Rule::in(['image', 'video', 'audio', 'document'])],
            'caption' => ['nullable', 'string', 'max:1000'],
        ], [
            'tipe.in' => 'Tipe media harus salah satu dari: image, video, audio, document.',
        ]);

        $ringkas = '['.$data['tipe'].'] '.$data['url']
            .(($data['caption'] ?? '') !== '' ? ' — '.$data['caption'] : '');

        return $this->kirim($request, $data, WaSendLog::TIPE_MEDIA, $ringkas,
            fn (WaDevice $d, string $tujuan) => $this->mpwa->kirimMedia(
                $d->nama, $tujuan, $data['url'], $data['tipe'], $data['caption'] ?? null,
            ));
    }

    public function stiker(Request $request): JsonResponse
    {
        $data = $this->validasi($request, $this->aturanUmum() + [
            'url' => ['required', 'string', 'max:2048', new UrlGerbang],
        ]);

        return $this->kirim($request, $data, WaSendLog::TIPE_STIKER, '[stiker] '.$data['url'],
            fn (WaDevice $d, string $tujuan) => $this->mpwa->kirimStiker($d->nama, $tujuan, $data['url']));
    }

    public function lokasi(Request $request): JsonResponse
    {
        $data = $this->validasi($request, $this->aturanUmum() + [
            'latitude' => ['required', 'numeric', 'between:-90,90', 'not_in:0'],
            'longitude' => ['required', 'numeric', 'between:-180,180', 'not_in:0'],
            'nama' => ['nullable', 'string', 'max:120'],
        ], [
            // Titik nol itu SAH secara geografi (khatulistiwa / meridian
            // Greenwich) tapi guard gerbang membaca angka 0 sebagai "parameter
            // tidak dikirim". Ditolak di sini supaya pemanggil mendapat alasan
            // yang sebenarnya, bukan "Check your parameter" dari gerbang.
            'latitude.not_in' => 'Gerbang menolak koordinat bernilai tepat 0 — geser sedikit titiknya.',
            'longitude.not_in' => 'Gerbang menolak koordinat bernilai tepat 0 — geser sedikit titiknya.',
        ]);

        $lat = (float) $data['latitude'];
        $lon = (float) $data['longitude'];

        return $this->kirim($request, $data, WaSendLog::TIPE_LOKASI, "[lokasi] {$lat},{$lon}",
            fn (WaDevice $d, string $tujuan) => $this->mpwa->kirimLokasi(
                $d->nama, $tujuan, $lat, $lon, $data['nama'] ?? null,
            ));
    }

    public function vcard(Request $request): JsonResponse
    {
        $data = $this->validasi($request, $this->aturanUmum() + [
            'nama' => ['required', 'string', 'max:120'],
            // Nomor kontak adalah aturan yang SUDAH PASTI, jadi ditegakkan di
            // sini. Tanpa ini, "nanti saya kirim" lolos validasi lalu ditolak
            // MpwaClient — pemanggil menerima 500 untuk salah ketik miliknya
            // sendiri, plus satu baris `failed` di wa_send_logs dan satu
            // Log::warning: tiga jejak palsu "gerbang gagal" untuk satu salah ketik.
            'telepon' => ['required', 'string', 'max:32', 'regex:/[0-9]/'],
        ]);

        return $this->kirim($request, $data, WaSendLog::TIPE_VCARD,
            "[vcard] {$data['nama']} <{$data['telepon']}>",
            fn (WaDevice $d, string $tujuan) => $this->mpwa->kirimVcard(
                $d->nama, $tujuan, $data['nama'], $data['telepon'],
            ));
    }

    public function polling(Request $request): JsonResponse
    {
        $data = $this->validasi($request, $this->aturanUmum() + [
            'nama' => ['required', 'string', 'max:200'],
            // WhatsApp menolak polling berpilihan tunggal, dan batas atasnya 12.
            // Ditolak di sini supaya pemanggil mendapat alasan yang jelas alih-
            // alih kegagalan tanpa keterangan dari gerbang.
            'opsi' => ['required', 'array', 'min:2', 'max:12'],
            // `distinct`: suara polling kembali dari WhatsApp sebagai HASH dari
            // teks pilihan, bukan nomor urut. Dua pilihan yang bunyinya sama
            // persis menghasilkan hash yang sama, dan suaranya tidak bisa lagi
            // dibedakan milik pilihan yang mana.
            'opsi.*' => ['required', 'string', 'max:100', 'distinct'],
            'boleh_ganda' => ['nullable', 'boolean'],
        ]);

        $opsi = array_values($data['opsi']);
        $bolehGanda = (bool) ($data['boleh_ganda'] ?? false);

        return $this->kirim($request, $data, WaSendLog::TIPE_POLLING,
            '[polling] '.$data['nama'].' — '.implode(' | ', $opsi),
            fn (WaDevice $d, string $tujuan) => $this->mpwa->kirimPolling(
                $d->nama, $tujuan, $data['nama'], $opsi, $bolehGanda,
            ));
    }

    /**
     * Bentuk tiap tombol sengaja TIDAK dipagari ketat di sini.
     *
     * MpwaClient::susunTombol menerima empat tipe (balas, tautan, salin,
     * telepon) dengan beberapa nama kunci yang sama artinya, dan menolak yang
     * salah dengan pesan yang menyebut tombol KE BERAPA yang bermasalah.
     * Menuliskan ulang aturan itu di sini hanya akan melahirkan dua daftar yang
     * lambat laun berbeda — dan yang lebih ketat di antaranya akan menolak
     * bentuk yang sebenarnya didukung.
     */
    public function tombol(Request $request): JsonResponse
    {
        $data = $this->validasi($request, $this->aturanUmum() + [
            'pesan' => ['required', 'string', 'max:1000'],
            // Batas 3 datang dari WhatsApp, bukan dari gerbang.
            'tombol' => ['required', 'array', 'min:1', 'max:3'],
            'tombol.*' => ['required'],
            'footer' => ['nullable', 'string', 'max:200'],
            // Opsional: MpwaClient memasang gambar header bawaan kalau kosong,
            // karena gerbang mewajibkan `image` dan menolak tanpa penjelasan.
            'gambar' => ['nullable', 'string', 'max:2048', new UrlGerbang],
        ]);

        $tombol = array_values($data['tombol']);

        return $this->kirim($request, $data, WaSendLog::TIPE_TOMBOL,
            '[tombol] '.$data['pesan'].' — '.count($tombol).' tombol',
            fn (WaDevice $d, string $tujuan) => $this->mpwa->kirimTombol(
                $d->nama, $tujuan, $data['pesan'], $tombol,
                $data['footer'] ?? null, $data['gambar'] ?? null,
            ));
    }

    /**
     * Tidak ada kolom `judul` yang terpisah — itu disengaja.
     *
     * Gerbang MEWAJIBKAN `title` non-kosong agar lolos guard, padahal
     * wa.sendListMessage tidak pernah membacanya: yang benar-benar tampil di
     * layar penerima adalah `buttonText`. Menyediakan dua kolom berarti
     * menyediakan satu judul hantu yang disunting orang tapi tidak pernah
     * muncul. MpwaClient mengisi keduanya dari `teks_tombol` yang sama.
     */
    public function daftar(Request $request): JsonResponse
    {
        $data = $this->validasi($request, $this->aturanUmum() + [
            'teks' => ['required', 'string', 'max:1000'],
            'teks_tombol' => ['required', 'string', 'max:20'],
            'daftar' => ['required', 'array', 'min:1', 'max:10'],
            'daftar.*.judul' => ['nullable', 'string', 'max:60'],
            'daftar.*.baris' => ['required', 'array', 'min:1', 'max:10'],
            'daftar.*.baris.*' => ['required'],
            'footer' => ['nullable', 'string', 'max:200'],
            'gambar' => ['nullable', 'string', 'max:2048', new UrlGerbang],
        ]);

        $daftar = array_values($data['daftar']);

        return $this->kirim($request, $data, WaSendLog::TIPE_DAFTAR,
            '[daftar] '.$data['teks_tombol'].' — '.$data['teks'],
            fn (WaDevice $d, string $tujuan) => $this->mpwa->kirimDaftar(
                $d->nama, $tujuan, $data['teks'], $daftar, $data['teks_tombol'],
                $data['footer'] ?? null, $data['gambar'] ?? null,
            ));
    }

    /**
     * Kolom yang wajib ada di setiap jenis kiriman.
     *
     * @return array<string, mixed>
     */
    private function aturanUmum(): array
    {
        return [
            'pengirim' => ['required', 'string', 'max:60'],
            'tujuan' => ['required', 'string', 'max:32'],
        ];
    }

    /**
     * Jalur yang sama untuk kedelapan jenis pesan: pilih nomor, periksa
     * pengaman, tembak gerbang, CATAT.
     *
     * Sengaja satu tempat, bukan disalin ke tiap metode. Pencatatan WaSendLog
     * adalah syarat hidup seluruh pengaman anti-ban, dan jenis pesan yang
     * ditambahkan besok tidak boleh bisa lupa melakukannya.
     *
     * @param  array<string, mixed>  $data
     * @param  callable(WaDevice, string): array{ok: bool, pesan: ?string, mentah: array}  $panggil
     */
    private function kirim(
        Request $request,
        array $data,
        string $tipe,
        string $isi,
        callable $panggil,
    ): JsonResponse {
        $device = $this->nomorPengirim($request, (string) $data['pengirim']);
        $tujuan = $this->nomorTujuan((string) $data['tujuan']);

        if (! $device->aktif || ! $device->terhubung()) {
            return $this->gagal(
                "Nomor pengirim {$device->nama} sedang tidak siap dipakai (status: {$device->status}).",
                400,
            );
        }

        // KUOTA DITEGAKKAN, BUKAN CUMA DICATAT.
        //
        // Mencatat tanpa menolak hanya membuat pelanggarannya terlihat SESUDAH
        // terjadi. Nomor yang sama dipakai kampanye, Inbox, dan API — jatahnya
        // satu, risiko banned-nya satu.
        //
        // 429 dipilih dengan sadar: ini bukan permintaan yang salah bentuk
        // (400) dan bukan pula soal izin (403) — pemanggil hanya perlu berhenti
        // sampai jatah hariannya pulih.
        if (! $device->masihAdaKuota()) {
            return $this->gagal(
                "Kuota harian nomor {$device->nama} sudah habis ({$device->kuotaEfektif()} pesan/hari).",
                429,
            );
        }

        // REM LAJU PER NOMOR — bukan cuma kuota.
        //
        // Kuota membatasi VOLUME sehari; `kirim_berikutnya_pada` membatasi LAJU.
        // Tanpa pemeriksaan ini, nomor berkuota 200 bisa diperintah API mengirim
        // 200 pesan beruntun tanpa jeda satu detik pun — persis pola keberangkatan
        // serempak yang dihindari mati-matian oleh penjadwal kampanye, dan yang
        // pada 8 Agustus 2026 membuat WhatsApp mencabut 21 perangkat tertaut
        // dalam 38 detik.
        //
        // Ini juga rem yang dibaca penjadwal kampanye (PemilihNomor menyaringnya,
        // JalankanKampanye memeriksanya). Dengan ikut menghormatinya, API dan
        // kampanye berbagi satu antrean untuk satu nomor — bukan dua jalur yang
        // menumpuk jadi satu lonjakan.
        //
        // API SENGAJA TIDAK MENEROBOS ANTREAN. Kalau nomornya sedang dipakai
        // kampanye, pemanggil menerima 429 + Retry-After dan bisa mencoba lagi,
        // atau memakai nomor lain lewat parameter `pengirim`.
        if ($device->kirim_berikutnya_pada?->isFuture()) {
            $tunggu = max(1, (int) ceil(now()->diffInSeconds($device->kirim_berikutnya_pada, absolute: true)));

            return $this->gagal(
                "Nomor {$device->nama} sedang menunggu jeda kirim. Coba lagi dalam {$tunggu} detik.",
                429,
            )->header('Retry-After', (string) $tunggu);
        }

        $hasil = $panggil($device, $tujuan);

        if (! $hasil['ok']) {
            $alasan = $hasil['pesan'] ?? 'Gerbang menolak pesan.';

            // Kegagalan ikut dicatat — sama seperti di KirimSatuPesanJob.
            // Tidak memakan kuota (yang dihitung hanya `status = sent`), tapi
            // tanpanya pertanyaan "kenapa API ini banyak gagal" tidak punya
            // satu pun baris untuk dijawab.
            $this->catat($device, $tujuan, $tipe, null, WaSendLog::STATUS_FAILED, $alasan);

            Log::warning('Kirim lewat API gagal.', [
                'device' => $device->nama,
                'tipe' => $tipe,
                'alasan' => $alasan,
            ]);

            // 500, bukan 400: permintaannya sudah lolos validasi di sini, jadi
            // yang tersisa adalah keadaan di pihak kami — sesi mati, gerbang
            // tidak menjawab, atau WA_GERBANG_LANGSUNG belum dinyalakan
            // (MpwaClient menolak sebagian besar jenis pesan tanpa itu).
            //
            // SISI KASARNYA, DISADARI: MpwaClient juga menolak payload yang
            // salah bentuk dengan cara yang sama persis (`ok:false` + pesan),
            // dan penolakan itu ikut terbaca 500 padahal sebenarnya salah
            // pemanggil. Nilai baliknya tidak membawa pembeda apa pun, jadi
            // menebaknya dari kalimat pesan akan rapuh. Jalan keluarnya bukan
            // menebak: aturan yang sudah pasti (tipe media, jumlah pilihan,
            // koordinat nol) divalidasi lebih dulu di atas, sehingga yang
            // sampai ke sini tinggal sisa yang memang jarang.
            //
            // Pesan gerbang ikut dibawa karena itulah satu-satunya petunjuk yang
            // berguna bagi pemanggil — dipangkas supaya tidak ada jejak internal
            // yang panjang ikut terbawa keluar.
            return $this->gagal('Gagal mengirim: '.mb_substr($alasan, 0, 200), 500);
        }

        $log = $this->catat($device, $tujuan, $tipe, $isi, WaSendLog::STATUS_SENT);

        // DUA KOLOM, DUA GUNA — dan hanya yang kedua yang benar-benar menahan.
        //
        // `terakhir_kirim_at` cuma pemutus seri di PemilihNomor: ia memengaruhi
        // nomor mana yang dipilih, bukan kapan boleh mengirim lagi. Sebelumnya
        // hanya kolom ini yang ditulis, dengan anggapan penjadwal kampanye jadi
        // tidak memakai ulang nomornya — anggapan itu keliru, dan akibatnya
        // penjadwal membaca nomor ini "siap sekarang" tepat sesudah API mengirim,
        // lalu menembakkan pesannya sendiri pada detik yang sama.
        //
        // `kirim_berikutnya_pada` inilah remnya.
        $jeda = Pengaturan::jedaApi();

        $device->update([
            'terakhir_kirim_at' => now(),
            'kirim_berikutnya_pada' => $jeda > 0 ? now()->addSeconds($jeda) : null,
        ]);

        $kuota = $device->kuotaEfektif();
        $terpakai = $device->terpakaiHariIni();

        return $this->sukses([
            'id' => $log->id,
            'pengirim' => $device->nama,
            'tujuan' => $tujuan,
            'tipe' => $tipe,
            'dikirim_at' => $log->dikirim_at?->toIso8601String(),
            'kuota' => [
                'terpakai_hari_ini' => $terpakai,
                'sisa_hari_ini' => $kuota === 0 ? null : max(0, $kuota - $terpakai),
            ],
        ], "Pesan terkirim ke {$tujuan}.", 201);
    }

    private function catat(
        WaDevice $device,
        string $tujuan,
        string $tipe,
        ?string $isi,
        string $status,
        ?string $error = null,
    ): WaSendLog {
        return WaSendLog::create([
            'wa_device_id' => $device->id,
            'tujuan' => $tujuan,
            'isi' => $isi,
            'tipe' => $tipe,
            'asal' => WaSendLog::ASAL_API,
            'status' => $status,
            'pesan_error' => $error,
            'dikirim_at' => now(),
        ]);
    }
}
