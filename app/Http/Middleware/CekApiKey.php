<?php

namespace App\Http\Middleware;

use App\Enums\Area;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Penjaga API publik. Dipasang sebagai `api.kunci` (atau `api.kunci:<area>`)
 * pada GRUP rute di routes/api.php.
 *
 * KENAPA KUNCINYA DISIMPAN SEBAGAI SIDIK, BUKAN APA ADANYA
 *
 * `users.api_key` menampung SHA-256 dari kunci, bukan kuncinya sendiri. Jadi
 * yang dibandingkan di sini adalah sidik lawan sidik — kunci aslinya hanya
 * pernah ada satu kali, di layar orang yang menerbitkannya.
 *
 * Kolomnya `varchar(64)` dan SHA-256 heksadesimal panjangnya persis 64, jadi
 * keputusan ini tidak menuntut migrasi apa pun.
 *
 * Konsekuensi yang disengaja: kunci yang hilang TIDAK BISA dipulihkan, hanya
 * bisa diterbitkan ulang. Itu memang harga dari "bocornya dump `users` tidak
 * memberi siapa pun kuasa mengirim WhatsApp atas nama sistem ini".
 *
 * PERINGATAN UNTUK KODE LAIN: siapa pun yang menulis `users.api_key` WAJIB
 * lewat [[sidik()]]. Menaruh kunci mentah di kolom itu tidak akan menimbulkan
 * galat apa pun — ia hanya membuat kuncinya tidak pernah cocok, diam-diam.
 *
 * KENAPA ADA ARGUMEN AREA
 *
 * Kunci API bukan peran tersendiri: ia bertindak ATAS NAMA pemiliknya, jadi
 * kuasanya tidak boleh melebihi apa yang orang itu boleh lakukan lewat layar.
 * Matriksnya dibaca dari Peran::area() yang sama dengan sidebar dan rute web —
 * bukan salinan baru yang bisa menyimpang diam-diam.
 */
class CekApiKey
{
    public const HEADER = 'X-Api-Key';

    /** Awalan kunci. Bukan rahasia — gunanya supaya kunci yang bocor di log atau
     *  repo bisa dikenali sebagai kunci DANWA dan dicabut, bukan disangka teks acak. */
    public const AWALAN = 'dnw_';

    /** Nilai `users.status` yang berarti masih boleh masuk (lihat migrasi 2026_08_09_190000). */
    public const STATUS_AKTIF = 'aktif';

    public static function sidik(string $mentah): string
    {
        return hash('sha256', $mentah);
    }

    public function handle(Request $request, Closure $next, ?string $area = null): Response
    {
        $kunci = $this->kunciDari($request);

        if ($kunci === null) {
            return $this->tolak(401, 'Kunci API tidak disertakan. Kirim lewat header '.self::HEADER.'.');
        }

        $sidik = self::sidik($kunci);
        $pengguna = User::query()->where('api_key', $sidik)->first();

        // `hash_equals` dipakai walau barisnya sudah ditemukan lewat indeks
        // unik. Pencarian di database memang bukan perbandingan byte-per-byte
        // yang bisa diukur waktunya, tapi perbandingan PENUTUP ini yang menjadi
        // vonisnya — dan `===` di sini berhenti di byte pertama yang berbeda.
        //
        // Keduanya sudah berupa sidik dengan panjang tetap, jadi tidak ada
        // panjang kunci yang bocor lewat lamanya perbandingan.
        if (! $pengguna || ! hash_equals((string) $pengguna->api_key, $sidik)) {
            // Sengaja satu pesan yang sama untuk "tidak ada kuncinya" dan
            // "kuncinya salah". Membedakan keduanya memberi tahu penebak bahwa
            // ia sudah menemukan kunci yang ADA dan tinggal salah pemiliknya.
            return $this->tolak(401, 'Kunci API tidak dikenali.');
        }

        if ($pengguna->status !== self::STATUS_AKTIF) {
            // Menonaktifkan akun HARUS langsung mematikan kuncinya juga.
            // Kalau tidak, satu-satunya cara mencabut akses orang yang sudah
            // pergi adalah menghapus barisnya di `users` — dan baris itu dirujuk
            // `wa_devices.dibuat_oleh` serta `kampanye.dibuat_oleh`, jadi
            // menghapusnya ikut menyeret atribusi kepemilikan data.
            Log::warning('Kunci API dipakai akun nonaktif.', [
                'user_id' => $pengguna->id,
                'status' => $pengguna->status,
            ]);

            return $this->tolak(403, 'Akun pemilik kunci ini sedang dinonaktifkan.');
        }

        if ($area !== null) {
            // Nama area salah ketik harus jadi kegagalan yang berisik, bukan
            // izin yang diam-diam terbuka — sama persis dengan PastikanBolehAkses.
            $tujuan = Area::tryFrom($area)
                ?? throw new \InvalidArgumentException("Area tidak dikenal: {$area}");

            if (! $pengguna->boleh($tujuan)) {
                return $this->tolak(403, 'Peran '.$pengguna->peran->label().' tidak boleh memakai endpoint ini.');
            }
        }

        // Membuat `$request->user()` terisi, dan itu bukan kemudahan belaka:
        // WaDevice::resolveRouteBinding() serta scope `terlihatOleh` membaca
        // `request()->user()` untuk membatasi nomor yang boleh disentuh. Tanpa
        // baris ini, setiap pemegang kunci melihat SELURUH kolam nomor.
        $request->setUserResolver(fn () => $pengguna);

        $respons = $next($request);

        // Log pemakaian (P1b) untuk halaman API & Integrasi. Kunci TIDAK
        // dicatat, hanya pemilik + endpoint + status. Permintaan yang
        // kuncinya tidak dikenali sengaja tidak dicatat (middleware ini
        // berjalan sebelum throttle — mencatatnya membuka banjir baris
        // dari penebak kunci). Gagal mencatat tidak boleh menggagalkan
        // permintaan yang sudah sah.
        try {
            DB::table('log_api')->insert([
                'user_id' => $pengguna->id,
                'endpoint' => mb_substr((string) ($request->route()?->getName() ?? $request->path()), 0, 64),
                'metode' => $request->method(),
                'status' => $respons->getStatusCode(),
                'ip' => $request->ip(),
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            report($e);
        }

        return $respons;
    }

    /**
     * Kunci hanya diterima dari header.
     *
     * MPWA menerimanya lewat query string (`?api_key=...`), dan itu sengaja
     * TIDAK ditiru: query string tercatat di access log nginx, di riwayat
     * peramban, dan di header Referer yang ikut terkirim ke pihak ketiga.
     * Rahasia yang tertulis di URL bukan lagi rahasia.
     */
    private function kunciDari(Request $request): ?string
    {
        $kunci = trim((string) $request->header(self::HEADER));

        // Header kosong diperlakukan sama dengan header yang tidak ada, jadi
        // `X-Api-Key: ` yang terkirim tanpa isi tetap jatuh ke Bearer.
        if ($kunci === '') {
            $kunci = trim((string) $request->bearerToken());
        }

        return $kunci === '' ? null : $kunci;
    }

    private function tolak(int $kode, string $pesan): Response
    {
        // Bentuknya sama dengan seluruh balasan API lain (lihat ApiController):
        // klien tidak perlu punya dua cara membaca kegagalan.
        return response()->json([
            'success' => false,
            'data' => null,
            'message' => $pesan,
        ], $kode);
    }
}
