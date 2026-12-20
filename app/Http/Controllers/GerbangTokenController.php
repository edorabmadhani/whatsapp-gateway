<?php

namespace App\Http\Controllers;

use App\Models\WaDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Menerbitkan token socket.io gerbang.
 *
 * KENAPA ADA
 *
 * Socket.io gerbang bisa memicu `LogoutDevice` — yang MENGHAPUS kredensial
 * sebuah nomor, memaksanya scan ulang. Rencana lama menjaganya lewat nginx
 * `auth_request`, tapi nginx aaPanel di produksi tidak dikompilasi dengan modul
 * itu, jadi penjagaan itu tidak pernah aktif dan kanal socket terbuka untuk
 * siapa saja yang bisa menjangkau `/gerbang/socket.io`. Penutupan yang benar ada
 * di sisi gerbang: `io.use()` memeriksa token HMAC (gateway/server/lib/auth.js).
 * Controller inilah yang menerbitkan token itu.
 *
 * BENTUK TOKEN (harus sama persis dengan auth.js)
 *   <payload-base64url>.<hmac-base64url>
 *   payload = {"d":["nama-device", ...],"exp":<unix detik>}
 *   hmac    = HMAC-SHA256(payload-base64url, WA_SOCKET_SECRET)
 *
 * `d` = daftar nama device yang boleh disentuh pemegang token, dibatasi ke yang
 * TERLIHAT olehnya (WaDevice::scopeTerlihatOleh). Hanya PHP yang tahu peran dan
 * kepemilikan nomor, jadi hanya PHP yang boleh menyusun daftar ini.
 *
 * Rutenya dijaga `akses:nomor` — sama dengan halaman Nomor. Pengguna tanpa akses
 * nomor tidak bisa menerbitkan token, jadi tidak bisa menyentuh socket sama
 * sekali.
 */
class GerbangTokenController extends Controller
{
    /**
     * Umur token, dalam detik.
     *
     * Sengaja longgar (2 jam): `bolehSentuh` di gerbang memverifikasi ulang exp
     * PER-EVENT, jadi token yang kedaluwarsa menghentikan aksi di tengah sesi
     * yang masih hidup. Halaman Nomor bisa terbuka lama saat menaut beberapa
     * nomor berturut-turut; umur pendek akan memutusnya di tengah jalan. Frontend
     * tetap menyegarkan token pada tiap sambung ulang dan sebelum tiap aksi yang
     * menyentuh device, jadi jendela pencurian efektifnya jauh lebih pendek dari
     * 2 jam untuk token yang benar-benar dipakai.
     */
    private const UMUR_DETIK = 7200;

    public function __invoke(Request $request): JsonResponse
    {
        $rahasia = (string) config('whatsapp.gerbang.socket_secret', '');

        // Kalau penjagaan socket dimatikan (rahasia kosong), gerbang meloloskan
        // semua handshake — token apa pun diterima, jadi menerbitkan yang "asli"
        // tidak perlu. Frontend tetap memanggil endpoint ini; balasan token
        // kosong sudah cukup dan tidak membocorkan apakah rahasianya disetel.
        if ($rahasia === '') {
            return response()->json(['token' => '']);
        }

        $device = WaDevice::query()
            ->terlihatOleh($request->user())
            ->pluck('nama')
            ->map(fn ($n) => (string) $n)
            ->values()
            ->all();

        $payload = json_encode([
            'd' => $device,
            'exp' => time() + self::UMUR_DETIK,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $p = $this->b64url($payload);
        $h = $this->b64url(hash_hmac('sha256', $p, $rahasia, true));

        return response()->json(['token' => "{$p}.{$h}"]);
    }

    /** base64url tanpa padding — sama dengan b64url() di auth.js. */
    private function b64url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
