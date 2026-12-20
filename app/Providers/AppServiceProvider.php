<?php

namespace App\Providers;

use App\Services\Mpwa\MpwaClient;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Konstruktornya menerima string biasa, jadi container tidak bisa
        // menebaknya sendiri. Didaftarkan sebagai singleton supaya sekali
        // request cukup satu instans.
        $this->app->singleton(MpwaClient::class, fn () => MpwaClient::fromConfig());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->daftarkanBatasLaju();
    }

    /**
     * Batas laju API publik.
     *
     * DIDAFTARKAN DI SINI, BUKAN DI routes/api.php. Begitu `route:cache`
     * dijalankan — langkah deploy Laravel yang paling lumrah — berkas rute
     * tidak pernah dimuat lagi, sedangkan rute hasil cache tetap membawa
     * `throttle:api-kirim`. Limiter yang namanya tidak terdaftar membuat
     * SETIAP permintaan API membalas 500, sementara aplikasi web tetap sehat
     * sehingga penyebabnya tidak kelihatan dari mana pun.
     */
    private function daftarkanBatasLaju(): void
    {
        /*
         * Dihitung per PEMILIK KUNCI, bukan per IP. Satu klien bisa berjalan
         * dari banyak IP (kontainer, serverless, ponsel), dan membatasi per IP
         * berarti batasnya berlipat sebanyak IP yang ia punya.
         *
         * Cadangannya pun BUKAN $request->ip(): aplikasi ini memakai
         * trustProxies(at: '*'), jadi IP diambil dari X-Forwarded-For kiriman
         * pemanggil — bisa diacak sesuka hati untuk memecah ember. Sidik kunci
         * mentah tetap milik pemanggil dan tidak bisa dipalsukan tanpa kunci.
         *
         * Ini BUKAN pengganti kuota harian. Kuota menjaga nomor WhatsApp dari
         * banned; batas laju menjaga gerbang dari lonjakan sesaat.
         */
        $ember = function (Request $request): string {
            $id = $request->user()?->getAuthIdentifier();

            if ($id !== null) {
                return 'pengguna:'.$id;
            }

            $kunci = (string) $request->header('X-Api-Key', '');

            return $kunci !== '' ? 'kunci:'.hash('sha256', $kunci) : 'anonim';
        };

        $tolak = fn (string $pesan) => fn () => response()->json([
            'success' => false,
            'data' => null,
            'message' => $pesan,
        ], 429);

        // Gerbang sendiri membatasi 60 permintaan/menit per IP untuk SEMUA
        // endpoint sekaligus, jadi angka ini sengaja tidak melebihi separuhnya —
        // sisanya harus tetap ada untuk kampanye, polling status, dan
        // pemeriksaan nomor yang berjalan bersamaan.
        RateLimiter::for('api-kirim', fn (Request $r) => Limit::perMinute(30)->by($ember($r))
            ->response($tolak('Terlalu banyak permintaan kirim. Tunggu sebentar lalu coba lagi.')));

        // Lebih longgar karena tidak ada pesan yang keluar — tapi tetap ada,
        // sebab /cek-nomor menempuh sesi WhatsApp sungguhan.
        RateLimiter::for('api-baca', fn (Request $r) => Limit::perMinute(120)->by($ember($r))
            ->response($tolak('Terlalu banyak permintaan. Tunggu sebentar lalu coba lagi.')));
    }
}
