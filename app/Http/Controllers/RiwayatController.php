<?php

namespace App\Http\Controllers;

use App\Models\WaDevice;
use App\Models\WaSendLog;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Riwayat pesan terkirim.
 *
 * KENAPA HANYA `wa_send_logs`, BUKAN GABUNGAN DENGAN `pesan`
 *
 * Ada dua tempat yang menyimpan teks pesan, dan keduanya menjawab pertanyaan
 * yang berbeda:
 *
 *   wa_send_logs  — satu baris per PERCOBAAN KIRIM. Punya status, pesan_error,
 *                   nomor pengirim, dan asal. Inilah sumber kebenaran kuota
 *                   harian (lihat migrasi create_wa_send_logs).
 *   pesan         — isi thread percakapan: masuk DAN keluar, tanpa status kirim
 *                   dan tanpa jejak kegagalan.
 *
 * Halaman ini menjawab "apa yang sudah kita KIRIM, dan berapa yang gagal", jadi
 * ia membaca `wa_send_logs`. Menggabungkannya dengan pesan masuk lewat UNION
 * terdengar rapi tapi merusak dua hal sekaligus: kolom status jadi kosong untuk
 * separuh baris (gagal/berhasil tidak berlaku bagi pesan yang kita terima), dan
 * paginasi harus mengurutkan hasil gabungan sehingga tidak ada satu indeks pun
 * yang bisa dipakai. Pesan masuk sudah punya rumahnya sendiri: Inbox.
 *
 * SEMUA PENYARINGAN DILAKUKAN DI DATABASE
 *
 * Tabel ini tumbuh satu baris per pesan terkirim — di produksi ia yang paling
 * cepat membesar dari seluruh tabel yang ada. Menarik semuanya lalu menyaring
 * di peramban akan mati sendiri dalam hitungan bulan, jadi setiap saringan di
 * sini berupa klausa WHERE dan halaman diambil per 50 baris.
 */
class RiwayatController extends Controller
{
    private const PER_HALAMAN = 50;

    /** Jumlah baris yang ditarik sekali jalan saat menulis CSV. */
    private const UKURAN_BONGKAH = 500;

    private const PANJANG_CARI_MAKS = 100;

    /** Nilai `status` yang boleh datang dari URL — bukan nilai kolomnya. */
    private const STATUS_BERHASIL = 'berhasil';

    private const STATUS_GAGAL = 'gagal';

    public function index(Request $request): Response
    {
        $filter = $this->filter($request);

        // Kartu "berhasil" dan "gagal" dihitung dari kueri TANPA saringan
        // status. Kalau saringannya ikut, kartu yang sedang aktif selalu
        // menampilkan angka yang sama dengan jumlah baris dan yang satunya
        // selalu nol — dua angka yang tidak memberi tahu apa pun.
        $tanpaStatus = fn (): Builder => $this->kueri($filter, denganStatus: false);

        $riwayat = $this->kueri($filter)
            // Kolomnya dibatasi: halaman ini cuma butuh nama dan nomor
            // pengirim, sedangkan wa_devices memuat kolom milik gerbang
            // (termasuk rahasia webhook) yang tidak boleh sampai ke peramban.
            ->with('device:id,nama,label,nomor')
            ->orderByDesc('dikirim_at')
            // Pemecah seri WAJIB. Kampanye menulis puluhan baris dengan
            // `dikirim_at` berdetik sama; tanpa urutan kedua yang unik, MySQL
            // maupun SQLite bebas menyusunnya berbeda di tiap kueri, sehingga
            // baris yang sama muncul di halaman 2 DAN 3 sementara baris lain
            // tidak muncul sama sekali.
            ->orderByDesc('id')
            ->paginate(self::PER_HALAMAN)
            ->withQueryString()
            ->through(fn (WaSendLog $log) => $this->baris($log));

        return Inertia::render('riwayat/index', [
            'riwayat' => $riwayat,
            'filter' => $filter,
            'ringkasan' => [
                'berhasil' => $tanpaStatus()->where('status', WaSendLog::STATUS_SENT)->count(),
                'gagal' => $tanpaStatus()->where('status', '!=', WaSendLog::STATUS_SENT)->count(),
            ],
            // JANGAN saring daftar ini (maupun kuerinya) dengan
            // WaDevice::terlihatOleh(). Scope itu hanya melewatkan semua nomor
            // bagi pemegang izin NOMOR_SEMUA — Pemilik dan Admin — sedangkan
            // Operator, yang justru menjalankan kampanye, tidak memiliki satu
            // nomor pun atas namanya. Memasangnya di sini membuat riwayat
            // tampak KOSONG bagi orang yang paling sering membukanya, dan
            // kekosongan itu terbaca sebagai "kampanye tidak mengirim apa-apa".
            //
            // Pembatasan halaman ini dilakukan satu tingkat di atas: hanya
            // peran yang diberi Area::RIWAYAT yang bisa membukanya sama sekali.
            'nomorPengirim' => WaDevice::query()
                ->orderBy('nama')
                ->get(['id', 'nama', 'label', 'nomor']),
            'pilihanAsal' => [
                ['nilai' => WaSendLog::ASAL_KAMPANYE, 'label' => 'Kampanye'],
                ['nilai' => WaSendLog::ASAL_INBOX, 'label' => 'Balasan Inbox'],
                ['nilai' => WaSendLog::ASAL_API, 'label' => 'API'],
            ],
        ]);
    }

    /**
     * Unduh riwayat yang SEDANG tersaring sebagai CSV.
     *
     * Saringannya dibaca dari URL yang sama dengan halaman daftar, jadi isinya
     * persis baris yang terlihat di layar — bukan seluruh tabel. Itu bukan
     * sekadar kenyamanan: mengekspor semuanya saat orang hanya ingin satu hari
     * berarti berkas ratusan ribu baris berisi nomor telepon orang lain.
     */
    public function ekspor(Request $request): StreamedResponse
    {
        $filter = $this->filter($request);
        $namaBerkas = 'riwayat-pesan-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($filter) {
            $keluaran = fopen('php://output', 'w');

            // BOM UTF-8. Tanpa ini Excel di Windows membaca berkas sebagai ANSI
            // dan setiap huruf beraksen, emoji, atau tanda baca cerdas di isi
            // pesan tampil sebagai sampah.
            fwrite($keluaran, "\xEF\xBB\xBF");

            $this->tulisBaris($keluaran, [
                'Waktu', 'Nomor pengirim', 'Tujuan', 'Asal', 'Tipe', 'Status', 'Isi pesan', 'Keterangan gagal',
            ]);

            $this->kueri($filter)
                ->with('device:id,nama,label,nomor')
                // chunkByIdDesc, bukan get(): ekspor tanpa batas atas harus
                // tetap muat di memori berapa pun besarnya tabel. Urutannya
                // menjadi id menurun — bukan dikirim_at menurun seperti di
                // layar — karena melanjutkan bongkah berikutnya menuntut kunci
                // urut yang unik. Kumpulan barisnya persis sama; hanya urutan
                // antar-baris berdetik sama yang bisa berbeda.
                ->chunkByIdDesc(self::UKURAN_BONGKAH, function ($bongkah) use ($keluaran) {
                    foreach ($bongkah as $log) {
                        $this->tulisBaris($keluaran, [
                            $log->dikirim_at?->format('Y-m-d H:i:s'),
                            $log->device?->nomor ?: $log->device?->nama,
                            $log->tujuan,
                            $log->asal,
                            $log->tipe,
                            $log->status,
                            $log->isi,
                            $log->pesan_error,
                        ]);
                    }
                });

            fclose($keluaran);
        }, $namaBerkas, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            // Isinya nomor telepon dan isi pesan orang lain — jangan sampai
            // mengendap di cache proxy atau riwayat peramban bersama.
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /**
     * Bentuk satu baris untuk tabel di peramban.
     *
     * @return array<string, mixed>
     */
    private function baris(WaSendLog $log): array
    {
        return [
            'id' => $log->id,
            // ISO8601 lengkap dengan offset. Bentuk "Y-m-d H:i:s" berspasi
            // tanpa zona waktu diperlakukan berbeda-beda oleh peramban dan bisa
            // menghasilkan Invalid Date di Safari.
            'dikirim_at' => $log->dikirim_at?->toIso8601String(),
            'pengirim' => $log->device?->label ?: $log->device?->nama,
            'pengirim_nomor' => $log->device?->nomor,
            'tujuan' => $log->tujuan,
            'isi' => $log->isi,
            'tipe' => $log->tipe,
            'asal' => $log->asal,
            'status' => $log->status,
            'berhasil' => $log->status === WaSendLog::STATUS_SENT,
            'pesan_error' => $log->pesan_error,
        ];
    }

    /**
     * Saringan yang sudah dibersihkan, siap dipakai kueri DAN dikirim balik ke
     * formulir. Isinya selalu string — bentuk yang sama dengan yang dibaca
     * `<input>` di peramban, jadi tidak ada penerjemahan bolak-balik.
     *
     * Nilai yang tidak dikenal DIBUANG diam-diam, bukan ditolak lewat
     * validate(). Untuk halaman daftar, ValidationException akan melempar
     * pengguna kembali ke halaman sebelumnya — dan kalau halaman sebelumnya
     * adalah URL bersaringan rusak itu sendiri, ia memantul tanpa henti.
     * Membuang saringan yang tidak dikenal menghasilkan daftar yang lebih luas,
     * tidak pernah lebih bocor: kolom yang disaring semuanya berupa daftar
     * putih, bukan input yang diteruskan apa adanya ke kueri.
     *
     * @return array<string, string>
     */
    private function filter(Request $request): array
    {
        $asal = $this->teks($request, 'asal');
        $status = $this->teks($request, 'status');
        $device = (int) $this->teks($request, 'device');

        return [
            'dari' => $this->tanggal($this->teks($request, 'dari'))?->toDateString() ?? '',
            'sampai' => $this->tanggal($this->teks($request, 'sampai'))?->toDateString() ?? '',
            'device' => $device > 0 ? (string) $device : '',
            'asal' => in_array($asal, [
                WaSendLog::ASAL_KAMPANYE, WaSendLog::ASAL_INBOX, WaSendLog::ASAL_API,
            ], strict: true) ? $asal : '',
            'status' => in_array($status, [self::STATUS_BERHASIL, self::STATUS_GAGAL], strict: true) ? $status : '',
            'cari' => mb_substr(trim($this->teks($request, 'cari')), 0, self::PANJANG_CARI_MAKS),
        ];
    }

    /**
     * @param  array<string, string>  $filter
     */
    private function kueri(array $filter, bool $denganStatus = true): Builder
    {
        $q = WaSendLog::query();

        // Perbandingan rentang, BUKAN whereDate(). whereDate() membungkus kolom
        // dalam fungsi tanggal, dan kolom yang dibungkus fungsi tidak bisa
        // memakai indeks — seluruh indeks (status, dikirim_at) dan
        // (asal, dikirim_at) yang sudah dibuat migrasi jadi percuma.
        if ($dari = $this->tanggal($filter['dari'])) {
            $q->where('dikirim_at', '>=', $dari->startOfDay());
        }

        // endOfDay() wajib. `<= '2026-08-09'` berarti `<= 2026-08-09 00:00:00`
        // dan membuang seluruh kiriman hari itu kecuali yang tepat tengah
        // malam — salah yang tidak terlihat sampai ada yang menyaring satu hari
        // saja lalu melapor "riwayat hari ini kosong".
        if ($sampai = $this->tanggal($filter['sampai'])) {
            $q->where('dikirim_at', '<=', $sampai->endOfDay());
        }

        if ($filter['device'] !== '') {
            $q->where('wa_device_id', (int) $filter['device']);
        }

        if ($filter['asal'] !== '') {
            $q->where('asal', $filter['asal']);
        }

        if ($denganStatus && $filter['status'] === self::STATUS_BERHASIL) {
            $q->where('status', WaSendLog::STATUS_SENT);
        }

        // "Gagal" berarti SEMUA yang bukan terkirim, bukan hanya status
        // `failed`. Kegagalan punya tiga rasa di tabel ini — failed,
        // invalid_number, dan banned — dan `banned` justru yang paling perlu
        // dilihat orang. Menyamakan "gagal" dengan `failed` akan
        // menyembunyikannya tepat di saringan yang dipakai untuk mencarinya.
        if ($denganStatus && $filter['status'] === self::STATUS_GAGAL) {
            $q->where('status', '!=', WaSendLog::STATUS_SENT);
        }

        if ($filter['cari'] !== '') {
            $pola = $this->pola($filter['cari']);

            $q->where(function (Builder $w) use ($pola) {
                // ESCAPE '!' ditulis manual karena Query Builder tidak punya
                // cara menyatakannya. Tanpa itu, orang yang mencari "diskon
                // 50%" mendapat SELURUH tabel: tanda persen miliknya
                // diperlakukan sebagai jokernya LIKE, dan hasilnya terlihat
                // seperti pencarian yang rusak, bukan seperti salah ketik.
                // Nama kolomnya konstanta di kode ini; yang datang dari
                // pengguna tetap masuk sebagai parameter terikat.
                $w->whereRaw("isi LIKE ? ESCAPE '!'", [$pola])
                    ->orWhereRaw("tujuan LIKE ? ESCAPE '!'", [$pola]);
            });
        }

        return $q;
    }

    /** Pola LIKE yang joker bawaan penggunanya sudah dilucuti. */
    private function pola(string $cari): string
    {
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $cari).'%';
    }

    private function tanggal(string $nilai): ?Carbon
    {
        if ($nilai === '') {
            return null;
        }

        try {
            // Tanda seru di depan format mengosongkan jam ke 00:00:00. Tanpa
            // itu, bagian waktu diisi JAM SEKARANG, sehingga "dari 9 Agustus"
            // diam-diam berarti "sejak pukul sekian tanggal 9".
            $tanggal = Carbon::createFromFormat('!Y-m-d', $nilai) ?: null;
        } catch (\Throwable) {
            return null;
        }

        // MELUAP HARUS DITOLAK, BUKAN DIBULATKAN.
        //
        // createFromFormat menerima 2026-13-45 tanpa melempar apa pun dan
        // mengembalikan 2027-02-14. Orang yang salah ketik — atau menerima
        // tautan yang salah ketik — melihat daftar yang tampak wajar untuk
        // rentang yang sama sekali berbeda, dan kolom tanggal di layar ikut
        // menampilkan tanggal hasil luapan itu, jadi tidak ada tanda apa pun
        // bahwa yang ia minta sudah diganti. Tombol Unduh CSV kemudian
        // mengekspor rentang salah itu juga.
        return $tanggal?->format('Y-m-d') === $nilai ? $tanggal : null;
    }

    /**
     * Ambil satu parameter kueri sebagai teks, apa pun bentuk kirimannya.
     *
     * `$request->string('cari')` memanggil Str::of() atas nilainya — dan kalau
     * pemanggil mengirim `?cari[]=a`, nilainya array, sehingga PHP melempar
     * "Array to string conversion" yang oleh HandleExceptions dinaikkan jadi
     * ErrorException: halaman 500, bukan daftar tanpa saringan.
     *
     * Itu membatalkan janji yang ditulis di docblock filter() — saringan yang
     * tidak dikenal DIBUANG diam-diam, tidak pernah menghentikan halaman.
     * Cukup satu crawler yang menambahkan `[]` pada query untuk memicunya.
     */
    private function teks(Request $request, string $kunci): string
    {
        $nilai = $request->query($kunci);

        return is_scalar($nilai) ? trim((string) $nilai) : '';
    }

    /**
     * @param  resource  $keluaran
     * @param  list<string|null>  $kolom
     */
    private function tulisBaris($keluaran, array $kolom): void
    {
        // escape: '' mematikan mekanisme escape khas PHP yang bukan bagian dari
        // CSV mana pun (backslash di dalam sel bisa membuat tanda kutip
        // sesudahnya tidak lagi dianggap penutup). Sejak PHP 8.4 argumen ini
        // juga wajib ditulis eksplisit.
        fputcsv($keluaran, array_map($this->amanUntukSel(...), $kolom), escape: '');
    }

    /**
     * Lucuti sel yang akan dieksekusi Excel sebagai rumus.
     *
     * Isi pesan dan nama kontak datang dari berkas unggahan pihak lain, dan sel
     * yang diawali `=`, `+`, `-`, atau `@` dijalankan sebagai formula begitu
     * berkasnya dibuka — termasuk formula yang menembak URL luar. Berkasnya
     * memang dibuat pengguna kita sendiri, tapi yang membukanya bisa siapa saja
     * yang dikirimi laporan itu.
     */
    private function amanUntukSel(?string $nilai): string
    {
        $nilai = (string) $nilai;

        return preg_match("/^[=+\-@\t\r]/", $nilai) === 1 ? "'".$nilai : $nilai;
    }
}
