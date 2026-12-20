<?php

namespace App\Http\Controllers;

use App\Enums\Peran;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Kelola akun yang boleh masuk.
 *
 * Sistem ini tidak punya pendaftaran mandiri — akun HARUS dibuat dari sini
 * (atau lewat `php artisan wa:user`). Login Google pun menolak email yang
 * belum terdaftar, jadi halaman ini satu-satunya pintu penambahan akses.
 *
 * SELURUH controller ini hanya bisa dicapai peran Pemilik (`akses:pengguna` di
 * routes/web.php). Itu disengaja: siapa pun yang bisa membuat akun di sini bisa
 * membuat akun Pemilik, jadi memberi akses halaman ini ke peran lain sama saja
 * memberi mereka kuasa penuh lewat pintu belakang.
 */
class PenggunaController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('pengguna/index', [
            'pengguna' => User::orderBy('id')->get()->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'peran' => $u->peran->value,
                'peran_label' => $u->peran->label(),
                'punya_sandi' => $u->password !== null,
                // HANYA "punya atau tidak", BUKAN kuncinya. `api_key` menyimpan
                // sidik SHA-256 dan wajib $hidden — yang boleh sampai ke layar
                // cuma keberadaannya, supaya tombol bisa memilih Terbitkan vs
                // Terbitkan Ulang / Cabut.
                'punya_kunci_api' => $u->api_key !== null,
                'terhubung_google' => $u->google_id !== null,
                'avatar' => $u->avatar,
                'dibuat' => $u->created_at?->toIso8601String(),
                'diri_sendiri' => $u->id === $request->user()?->id,
            ]),
            'daftar_peran' => Peran::daftar(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190', Rule::unique('users', 'email')],
            // Boleh kosong: akun tanpa sandi hanya bisa masuk lewat Google.
            'password' => ['nullable', 'confirmed', Password::min(8)],
            'peran' => ['required', new Enum(Peran::class)],
        ], [
            'email.unique' => 'Email itu sudah terdaftar.',
            'peran.required' => 'Pilih dulu peran akunnya.',
        ]);

        $peran = Peran::from($data['peran']);

        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'password' => ! empty($data['password']) ? Hash::make($data['password']) : null,
            'email_verified_at' => now(),
        ]);

        // `peran` bukan atribut fillable — harus lewat jalur ini (lihat User).
        $user->setPeran($peran);

        $catatan = empty($data['password'])
            ? ' Akun ini hanya bisa masuk lewat Google.'
            : '';

        return back()->with('success', "Akun {$data['email']} dibuat sebagai {$peran->label()}.".$catatan);
    }

    /**
     * Ubah peran akun lain.
     *
     * Peran diri sendiri sengaja TIDAK bisa diubah dari sini. Selain mencegah
     * Pemilik terakhir salah menurunkan dirinya dan mengunci seluruh sistem
     * (tidak ada pendaftaran mandiri untuk memulihkannya), aturan ini juga yang
     * menjaga sistem selalu punya minimal satu Pemilik: yang mengubah peran
     * pasti seorang Pemilik, dan ia tidak bisa menyentuh dirinya sendiri.
     */
    public function ubahPeran(Request $request, User $pengguna): RedirectResponse
    {
        $data = $request->validate([
            'peran' => ['required', new Enum(Peran::class)],
        ]);

        if ($pengguna->id === $request->user()?->id) {
            return back()->with('error',
                'Peran sendiri tidak bisa diubah. Minta Pemilik lain yang melakukannya.');
        }

        $baru = Peran::from($data['peran']);

        if ($pengguna->peran === $baru) {
            return back()->with('success', "{$pengguna->email} memang sudah {$baru->label()}.");
        }

        // Pagar rangkap: aturan "tidak bisa mengubah diri sendiri" di atas sudah
        // menjamin ini, tapi invariannya terlalu penting untuk hanya tersirat.
        if ($pengguna->adalahPemilik() && User::where('peran', Peran::PEMILIK)->count() <= 1) {
            return back()->with('error',
                'Ini satu-satunya Pemilik — menurunkannya membuat tidak ada lagi yang bisa mengelola akun.');
        }

        $lama = $pengguna->peran->label();
        $pengguna->setPeran($baru);

        return back()->with('success', "Peran {$pengguna->email} diubah dari {$lama} ke {$baru->label()}.");
    }

    /** Ganti atau hapus kata sandi akun lain. */
    public function ubahSandi(Request $request, User $pengguna): RedirectResponse
    {
        $data = $request->validate([
            'password' => ['nullable', 'confirmed', Password::min(8)],
        ]);

        // Mengosongkan sandi akun yang belum tertaut Google akan mengunci
        // pemiliknya keluar sepenuhnya — tidak ada jalan masuk tersisa.
        if (empty($data['password']) && ! $pengguna->google_id) {
            return back()->with('error',
                'Sandi tidak bisa dikosongkan: akun ini belum tertaut Google, jadi tidak akan ada cara masuk lagi.');
        }

        $pengguna->forceFill([
            'password' => ! empty($data['password']) ? Hash::make($data['password']) : null,
        ])->save();

        return back()->with('success', empty($data['password'])
            ? "Sandi {$pengguna->email} dihapus — sekarang hanya bisa masuk lewat Google."
            : "Sandi {$pengguna->email} diperbarui.");
    }

    public function destroy(Request $request, User $pengguna): RedirectResponse
    {
        // Dua pagar terhadap terkunci keluar dari sistem sendiri.
        if ($pengguna->id === $request->user()?->id) {
            return back()->with('error', 'Tidak bisa menghapus akun yang sedang dipakai masuk.');
        }

        if (User::count() <= 1) {
            return back()->with('error', 'Ini akun terakhir — menghapusnya membuat sistem tidak bisa dimasuki lagi.');
        }

        // Sama seperti di ubahPeran: tanpa Pemilik tersisa, tak ada lagi yang
        // bisa membuat akun atau mengatur peran, dan sistem tidak punya
        // pendaftaran mandiri untuk memulihkannya.
        if ($pengguna->adalahPemilik() && User::where('peran', Peran::PEMILIK)->count() <= 1) {
            return back()->with('error', 'Ini satu-satunya Pemilik — sistem harus selalu punya minimal satu.');
        }

        $email = $pengguna->email;
        $pengguna->delete();

        return back()->with('success', "Akun {$email} dihapus.");
    }
}
