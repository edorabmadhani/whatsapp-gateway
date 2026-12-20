<?php

namespace App\Http\Middleware;

use App\Enums\Aksi;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Penjaga aksi berbahaya DI DALAM area yang sudah boleh dibuka.
 *
 * Dipasang berdampingan dengan `akses:<area>`, bukan menggantikannya — rute
 * tetap butuh keduanya. Contoh: `akses:nomor` + `aksi:nomor_kelola` pada rute
 * hapus nomor berarti "harus boleh masuk area Nomor DAN boleh membongkar".
 *
 * Menyembunyikan tombolnya di antarmuka tidak menutup apa pun; ini yang menutup.
 */
class PastikanBolehAksi
{
    public function handle(Request $request, Closure $next, string $aksi): Response
    {
        $pengguna = $request->user();

        if (! $pengguna) {
            abort(403);
        }

        $tujuan = Aksi::tryFrom($aksi)
            ?? throw new \InvalidArgumentException("Aksi tidak dikenal: {$aksi}");

        if (! $pengguna->bolehAksi($tujuan)) {
            abort(403, 'Peran '.$pengguna->peran->label().' tidak boleh: '.$tujuan->judul().'.');
        }

        return $next($request);
    }
}
