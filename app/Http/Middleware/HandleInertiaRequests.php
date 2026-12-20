<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        [$message, $author] = str(Inspiring::quotes()->random())->explode('-');

        return array_merge(parent::share($request), [
            ...parent::share($request),
            'name' => config('app.name'),
            'quote' => ['message' => trim($message), 'author' => trim($author)],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                // Kunci API mentah, HANYA ada di permintaan ini. Tidak tersimpan
                // di mana pun — layar inilah satu-satunya kesempatan menyalinnya,
                // sebab yang masuk database cuma sidiknya.
                'api_key_baru' => fn () => $request->session()->get('api_key_baru'),
            ],
            'auth' => [
                'user' => $request->user(),
                'peran' => $request->user()?->peran->value,
            ],

            // Menu sidebar dibangkitkan di server dari peran pengguna, bukan
            // ditulis ulang sebagai daftar tetap di React. Dengan begitu menu
            // dan penjaga rute membaca matriks yang SAMA (Peran::area()), jadi
            // tidak mungkin ada menu tampil yang rutenya menolak — atau menu
            // hilang padahal rutenya terbuka.
            'menu' => $request->user()?->menu() ?? [],

            // Izin aksi berbahaya, dipakai antarmuka untuk menyembunyikan tombol
            // yang memang akan ditolak server. Ini KENYAMANAN, bukan pengaman —
            // penolakan sebenarnya ada di middleware `aksi`.
            'izin' => array_map(
                fn ($a) => $a->value,
                $request->user()?->peran->aksi() ?? [],
            ),
        ]);
    }
}
