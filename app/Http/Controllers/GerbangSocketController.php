<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

/**
 * Penjaga untuk proxy socket.io gerbang.
 *
 * nginx memanggil rute ini lewat `auth_request` sebelum meneruskan koneksi
 * socket.io ke proses Node MPWA. Kalau bukan pengguna yang sudah login, nginx
 * langsung menolak — jadi kanal socket.io tidak terbuka untuk umum.
 *
 * Ini penting karena socket.io MPWA sendiri TIDAK punya autentikasi apa pun:
 * siapa saja yang tersambung bisa memicu penautan atau `LogoutDevice` (yang
 * menghapus kredensial) untuk token device mana pun yang ia tahu.
 */
class GerbangSocketController extends Controller
{
    public function __invoke(): Response
    {
        // Middleware `auth` sudah menjamin pengguna login; sampai di sini
        // artinya boleh lewat. 204 = tidak ada isi, cukup untuk auth_request.
        return response()->noContent();
    }
}
