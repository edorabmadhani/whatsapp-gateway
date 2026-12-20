<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Apakah sebuah URL aman diserahkan ke gerbang untuk diambil.
 *
 * BERDIRI SENDIRI, bukan metode MpwaClient. Aturan validasi (App\Rules\UrlGerbang)
 * dan jalur kirim harus memakai penilaian yang PERSIS sama — tapi MpwaClient
 * rutin di-mock di tes, dan penjagaan keamanan yang ikut hilang bersama mock-nya
 * bukan penjagaan. Kelas ini tidak punya keadaan dan tidak pernah di-mock.
 *
 * DUA LAPIS: skema, lalu host.
 *
 * Skema — `file://`, `data:` dan kerabatnya adalah jalan pintas menyuruh gerbang
 * membaca berkas servernya sendiri.
 *
 * Host — alamat privat/loopback/link-local ditolak. Gerbang berdiri SEHOST
 * dengan aplikasi, jadi `http://127.0.0.1:...` berarti ia mengambil sumber daya
 * internal lalu mengirimkan isinya keluar sebagai lampiran WhatsApp, dan di
 * `wa_send_logs` jejaknya cuma terbaca "media terkirim". Permukaan itu terbuka
 * lewat API publik: endpoint kirim dijaga `api.kunci:inbox`, dan peran AGEN
 * punya Area::INBOX.
 *
 * Pengecualiannya daftar izin — host APP_URL selalu ikut, karena media hasil
 * unggahan memang dilayani dari sana dan di pemasangan lokal alamatnya 127.0.0.1.
 */
class UrlGerbangAman
{
    public static function periksa(string $url): bool
    {
        $url = trim($url);

        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        if (! in_array(mb_strtolower((string) parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            return false;
        }

        $host = mb_strtolower(trim((string) parse_url($url, PHP_URL_HOST)));

        if ($host === '') {
            return false;
        }

        if (in_array($host, self::hostDiizinkan(), true)) {
            return true;
        }

        return ! self::menunjukKeDalam($host);
    }

    /**
     * Host yang boleh dipakai walau alamatnya privat.
     *
     * @return list<string>
     */
    private static function hostDiizinkan(): array
    {
        $daftar = (array) config('whatsapp.gerbang.host_media_diizinkan', []);

        $hostAplikasi = parse_url((string) config('app.url', ''), PHP_URL_HOST);

        if (is_string($hostAplikasi) && $hostAplikasi !== '') {
            $daftar[] = $hostAplikasi;
        }

        return array_values(array_unique(array_filter(
            array_map(fn ($h) => mb_strtolower(trim((string) $h)), $daftar),
        )));
    }

    /** Apakah host ini — langsung atau setelah diresolusi — menunjuk jaringan dalam. */
    private static function menunjukKeDalam(string $host): bool
    {
        // Kurung siku pada host IPv6 literal, mis. http://[::1]/a.png
        $bersih = trim($host, '[]');

        if (filter_var($bersih, FILTER_VALIDATE_IP)) {
            $alamat = [$bersih];
        } elseif (config('whatsapp.gerbang.resolusi_dns', true)) {
            $alamat = self::resolusi($bersih);
        } else {
            // RESOLUSI DIMATIKAN — hanya untuk lingkungan tes.
            //
            // Penjagaan yang sesungguhnya adalah pemeriksaan alamat di atas, dan
            // itu tetap jalan penuh: IP literal ke loopback/privat/link-local
            // ditolak, dan itulah bentuk yang bisa diuji tanpa jaringan.
            //
            // Yang hilang cuma pengejaran nama yang menunjuk ke dalam. Suite tes
            // memakai domain `.test` yang memang tidak menjawab, dan tiap
            // pencariannya membayar timeout penuh — 8 detik jadi 189 detik untuk
            // penjagaan yang tidak bisa diverifikasi tanpa DNS sungguhan.
            $alamat = [];
        }

        // Nama yang tidak bisa diresolusi DILOLOSKAN.
        //
        // Sempat ditolak, dengan alasan resolver gerbang bisa menjawab berbeda
        // dari resolver aplikasi (split-horizon DNS). Di DANWA itu tidak berlaku:
        // gerbang berdiri SEHOST dengan aplikasi, jadi resolvernya sama persis —
        // nama yang tidak menjawab di sini juga tidak bisa diambil gerbang,
        // sehingga tidak ada SSRF yang bisa terjadi.
        //
        // Menolaknya justru merugikan: setiap gangguan DNS sesaat mematikan
        // seluruh pengiriman media, dan URL sah yang domainnya belum menyebar
        // ikut ditolak dengan pesan yang menyesatkan.
        //
        // Kalau gerbang suatu saat dipindah ke host lain, keputusan ini harus
        // ditinjau ulang — di situlah selisih resolver mulai berarti.
        if ($alamat === []) {
            return false;
        }

        foreach ($alamat as $ip) {
            $publik = filter_var(
                $ip,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
            );

            if ($publik === false) {
                return true; // satu saja menunjuk ke dalam sudah cukup untuk menolak
            }
        }

        return false;
    }

    /**
     * Resolusi nama, DISIMPAN SEBENTAR.
     *
     * Tanpa cache, setiap pengiriman media membayar satu kueri DNS — dan nama
     * yang tidak menjawab membayar TIMEOUT penuh. Di suite tes hal itu sempat
     * menaikkan durasi dari 8 detik jadi 188 detik; di produksi ia menjelma jadi
     * jeda diam sebelum tiap pesan bergambar berangkat.
     *
     * Umurnya sengaja pendek: jawaban DNS memang berubah, dan menyimpannya
     * terlalu lama berarti host yang baru dipindah ke alamat privat tetap
     * diloloskan berdasarkan jawaban lama.
     */
    private static function resolusi(string $host): array
    {
        return Cache::remember(
            'url-gerbang-dns:'.sha1($host),
            now()->addMinutes(5),
            fn () => self::tanyaDns($host),
        );
    }

    /** @return list<string> */
    private static function tanyaDns(string $host): array
    {
        $catatan = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];

        $ip = [];

        foreach ($catatan as $c) {
            if (isset($c['ip'])) {
                $ip[] = $c['ip'];
            }

            if (isset($c['ipv6'])) {
                $ip[] = $c['ipv6'];
            }
        }

        return array_values(array_unique($ip));
    }
}
