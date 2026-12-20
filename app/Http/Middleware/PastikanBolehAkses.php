<?php

namespace App\Http\Middleware;

use App\Enums\Area;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Penjaga area. Dipasang sebagai `akses:<area>` pada GRUP rute, bukan pada
 * rute satuan — supaya setiap endpoint di dalamnya (termasuk yang membalas
 * JSON seperti /inbox/daftar dan /nomor/{d}/status) ikut terjaga tanpa perlu
 * diingat satu per satu.
 *
 * Menyembunyikan menu di sidebar SAJA tidak menutup apa pun: URL-nya masih
 * bisa diketik langsung, dan endpoint JSON-nya masih bisa dipanggil dari
 * konsol peramban. Di sinilah penolakan yang sebenarnya terjadi.
 *
 * BOLEH DIBERI LEBIH DARI SATU AREA: `akses:kampanye,inbox` meloloskan siapa
 * pun yang punya SALAH SATU-nya. Itu dibutuhkan endpoint yang melayani dua
 * area sekaligus — unggah media dipakai dari Kampanye DAN dari Inbox, dan
 * memaksanya memilih satu area akan mengunci separuh peran yang sah.
 *
 * Bentuk itu SENGAJA tidak dijadikan rute tanpa penjaga: penjaga drift di
 * AksesPeranTest mencari awalan `akses:` pada setiap rute ber-`auth`, dan
 * melubanginya demi satu endpoint akan membuat rute berikutnya yang benar-benar
 * lupa dijaga ikut lolos tanpa ada yang tahu.
 */
class PastikanBolehAkses
{
    public function handle(Request $request, Closure $next, string ...$area): Response
    {
        $pengguna = $request->user();

        // `auth` mestinya sudah menyaring ini lebih dulu; kalau grup rutenya
        // salah pasang, lebih baik menolak daripada meneruskan tanpa pemilik.
        if (! $pengguna) {
            abort(403);
        }

        // Nama area yang salah ketik harus menjadi kegagalan yang berisik,
        // bukan izin yang diam-diam terbuka. Diperiksa untuk SEMUA area yang
        // disebut, bukan hanya yang kebetulan cocok lebih dulu — kalau tidak,
        // `akses:kampanye,inbok` akan lolos diam-diam selama penggunanya
        // kebetulan punya Kampanye.
        $tujuan = array_map(
            fn (string $a) => Area::tryFrom($a)
                ?? throw new \InvalidArgumentException("Area tidak dikenal: {$a}"),
            $area,
        );

        foreach ($tujuan as $satu) {
            if ($pengguna->boleh($satu)) {
                return $next($request);
            }
        }

        $judul = implode(' atau ', array_map(fn (Area $a) => $a->judul(), $tujuan));

        abort(403, 'Peran '.$pengguna->peran->label().' tidak punya akses ke '.$judul.'.');
    }
}
