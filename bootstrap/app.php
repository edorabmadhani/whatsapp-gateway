<?php

use App\Http\Middleware\CekApiKey;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\PastikanBolehAkses;
use App\Http\Middleware\PastikanBolehAksi;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Panel berada di belakang proxy (Cloudflare/Caddy/Nginx). Tanpa ini Laravel
        // membaca skema sebagai http, sehingga redirect_uri OAuth yang dikirim ke
        // Google jadi http:// dan ditolak ("redirect_uri_mismatch").
        $middleware->trustProxies(at: '*');

        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->alias([
            'akses' => PastikanBolehAkses::class,
            'aksi' => PastikanBolehAksi::class,
            'api.kunci' => CekApiKey::class,
        ]);

        // CekApiKey HARUS berjalan sebelum ThrottleRequests.
        //
        // Tanpa baris ini, Laravel menaruh ThrottleRequests lebih dulu karena ia
        // ada di daftar prioritas bawaan sedangkan CekApiKey tidak. Akibatnya
        // limiter menghitung ember per `$request->ip()` — dan karena aplikasi ini
        // memakai trustProxies(at: '*'), IP itu diambil dari X-Forwarded-For yang
        // dikirim pemanggil sendiri. Satu pemegang kunci cukup mengacak header itu
        // untuk mengirim tanpa batas laju sama sekali, dan sebaliknya penyerang
        // TANPA kunci bisa menghabiskan jatah klien sah yang sekantor NAT.
        $middleware->priority([
            EncryptCookies::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            Authenticate::class,
            CekApiKey::class,
            ThrottleRequests::class,
            SubstituteBindings::class,
            PastikanBolehAkses::class,
            PastikanBolehAksi::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Tanpa ini, penolakan akses tampil sebagai halaman error Laravel yang
        // polos di luar aplikasi — pengguna terlempar keluar dari antarmuka dan
        // harus menekan tombol mundur. 403 adalah kondisi normal di sistem
        // berperan, jadi layak ditampilkan sebagai halaman aplikasi.
        $exceptions->respond(function (Response $response, Throwable $e, Request $request) {
            if ($response->getStatusCode() !== 403 || $request->expectsJson()) {
                return $response;
            }

            return Inertia::render('error-akses', [
                'pesan' => $e->getMessage() ?: 'Kamu tidak punya akses ke halaman itu.',
            ])->toResponse($request)->setStatusCode(403);
        });
    })->create();
