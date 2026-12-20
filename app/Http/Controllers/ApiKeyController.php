<?php

namespace App\Http\Controllers;

use App\Http\Middleware\CekApiKey;
use App\Models\User;
use App\Services\Panel\AuditPanel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Menerbitkan dan mencabut kunci API milik seorang pengguna.
 *
 * KENAPA BUKAN LAYANAN MANDIRI DI HALAMAN PROFIL
 *
 * Kunci API bisa mengirim WhatsApp atas nama nomor sistem ini — kuasa yang sama
 * dengan membalas dari Inbox, tapi tanpa layar, tanpa jeda antar-klik, dan tanpa
 * seorang pun yang menonton. Kalau siapa pun boleh menerbitkan kuncinya sendiri,
 * seorang Agen yang niatnya berubah bisa menghabiskan kuota seluruh armada dalam
 * hitungan menit dan tak ada satu pun catatan yang menunjukkan siapa yang
 * memberinya izin.
 *
 * Karena itu penerbitan diletakkan di area Pengguna — area yang HANYA boleh
 * dibuka Pemilik, tempat peran dan sandi orang lain juga diatur. Kuncinya tetap
 * kuncinya SI PENGGUNA (ia bertindak dengan peran orang itu), tapi yang memberi
 * dan mencabutnya adalah orang yang sama yang memberi dan mencabut aksesnya.
 *
 * KUNCI HANYA DITAMPILKAN SEKALI
 *
 * Yang disimpan di `users.api_key` adalah SIDIK SHA-256-nya, bukan kuncinya
 * (lihat CekApiKey). Jadi "tampilkan lagi kunci saya" bukan fitur yang sengaja
 * tidak dibuat — ia benar-benar tidak mungkin. Yang lupa mencatat kuncinya harus
 * menerbitkan yang baru, dan penerbitan baru MEMBATALKAN yang lama.
 */
class ApiKeyController extends Controller
{
    /**
     * Panjang bagian acak kunci, dalam karakter.
     *
     * 48 karakter dari alfabet 62-simbol milik Str::random ≈ 285 bit keacakan.
     * Jauh di atas kebutuhan, dan sengaja: kunci ini tidak punya masa berlaku
     * dan tidak dilindungi kata sandi kedua, jadi satu-satunya yang menjaganya
     * dari tebakan adalah panjangnya sendiri.
     */
    private const PANJANG_ACAK = 48;

    public function terbitkan(Request $request, User $pengguna): RedirectResponse
    {
        // Kunci untuk akun yang sudah dinonaktifkan tidak akan pernah bisa
        // dipakai (CekApiKey menolaknya), jadi menerbitkannya hanya menciptakan
        // rahasia yang beredar tanpa guna.
        if ($pengguna->status !== CekApiKey::STATUS_AKTIF) {
            return back()->with('error',
                "Akun {$pengguna->email} sedang dinonaktifkan — aktifkan dulu sebelum menerbitkan kunci.");
        }

        $adaSebelumnya = $pengguna->api_key !== null;

        $kunci = CekApiKey::AWALAN.Str::random(self::PANJANG_ACAK);

        // `forceFill`, karena `api_key` sengaja BUKAN atribut fillable — sama
        // alasannya dengan `peran` (lihat catatan di model User): satu
        // `update($request->all())` yang lolos di kemudian hari tidak boleh bisa
        // menjadi jalan memasang kunci pilihan sendiri.
        $pengguna->forceFill(['api_key' => CekApiKey::sidik($kunci)])->save();

        Log::info('Kunci API diterbitkan.', [
            'untuk' => $pengguna->id,
            'oleh' => $request->user()?->id,
            'menimpa_kunci_lama' => $adaSebelumnya,
        ]);

        $catatan = $adaSebelumnya
            ? ' Kunci lamanya langsung berhenti berlaku.'
            : '';

        // Kunci MENTAH-nya dititipkan di sesi sekali pakai. Ia tidak ikut
        // tersimpan di mana pun — halaman berikutnyalah satu-satunya kesempatan
        // menyalinnya.
        return back()
            ->with('api_key_baru', $kunci)
            ->with('success', "Kunci API untuk {$pengguna->email} diterbitkan. Salin sekarang — kunci ini tidak bisa ditampilkan lagi.".$catatan);
    }

    public function cabut(Request $request, User $pengguna): RedirectResponse
    {
        if ($pengguna->api_key === null) {
            return back()->with('error', "Akun {$pengguna->email} memang belum punya kunci API.");
        }

        $pengguna->forceFill(['api_key' => null])->save();

        Log::info('Kunci API dicabut.', [
            'untuk' => $pengguna->id,
            'oleh' => $request->user()?->id,
        ]);

        return back()->with('success', "Kunci API {$pengguna->email} dicabut. Permintaan yang memakainya langsung ditolak.");
    }

    /**
     * Rotate dari halaman API & Integrasi (P2): cabut + terbit atomik
     * dalam satu update — kunci lama berhenti berlaku pada saat yang
     * sama kunci baru lahir, tidak ada jendela dua kunci hidup.
     * Destruktif: wajib ketik ulang nama pengguna. Kunci baru tampil
     * SEKALI lewat flash api_key_baru (modal), sesudah itu ter-hash.
     * Audit mencatat aksinya saja — kunci tidak pernah ke log/audit.
     */
    public function rotate(Request $request, User $pengguna): RedirectResponse
    {
        $data = $request->validate(['konfirmasi' => ['required', 'string', 'max:191']]);
        if ($data['konfirmasi'] !== ($pengguna->name ?? $pengguna->email)) {
            return back()->withErrors(['konfirmasi' => 'Ketik ulang nama pengguna persis untuk me-rotate kuncinya.']);
        }
        if ($pengguna->api_key === null) {
            return back()->with('error', "Akun {$pengguna->email} belum punya kunci — terbitkan dulu lewat Pengguna.");
        }
        if ($pengguna->status !== CekApiKey::STATUS_AKTIF) {
            return back()->with('error', "Akun {$pengguna->email} sedang dinonaktifkan — rotate ditolak.");
        }

        $kunci = CekApiKey::AWALAN.Str::random(self::PANJANG_ACAK);
        $pengguna->forceFill(['api_key' => CekApiKey::sidik($kunci)])->save();

        Log::info('Kunci API di-rotate.', ['untuk' => $pengguna->id, 'oleh' => $request->user()?->id]);
        AuditPanel::catat($request, 'api.kunci.rotate', (string) $pengguna->id, ['email' => $pengguna->email]);

        return back()
            ->with('api_key_baru', $kunci)
            ->with('success', "Kunci API {$pengguna->email} di-rotate. Kunci lama langsung berhenti berlaku — salin kunci baru sekarang, tidak bisa ditampilkan lagi.");
    }

    /** Revoke dari halaman API & Integrasi (P2): modal ketik ulang nama + audit. */
    public function cabutPanel(Request $request, User $pengguna): RedirectResponse
    {
        $data = $request->validate(['konfirmasi' => ['required', 'string', 'max:191']]);
        if ($data['konfirmasi'] !== ($pengguna->name ?? $pengguna->email)) {
            return back()->withErrors(['konfirmasi' => 'Ketik ulang nama pengguna persis untuk mencabut kuncinya.']);
        }
        if ($pengguna->api_key === null) {
            return back()->with('error', "Akun {$pengguna->email} memang belum punya kunci API.");
        }

        $pengguna->forceFill(['api_key' => null])->save();

        Log::info('Kunci API dicabut (panel API).', ['untuk' => $pengguna->id, 'oleh' => $request->user()?->id]);
        AuditPanel::catat($request, 'api.kunci.cabut', (string) $pengguna->id, ['email' => $pengguna->email]);

        return back()->with('success', "Kunci API {$pengguna->email} dicabut. Permintaan yang memakainya langsung ditolak.");
    }
}
