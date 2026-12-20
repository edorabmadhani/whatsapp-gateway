<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;

class GoogleController extends Controller
{
    /**
     * Lempar pengguna ke halaman izin Google.
     */
    public function redirect(): RedirectResponse
    {
        return Socialite::driver('google')->redirect();
    }

    /**
     * Google mengembalikan pengguna ke sini.
     *
     * Sistem ini SATU PEMILIK: tidak ada pendaftaran mandiri. Email yang belum
     * terdaftar ditolak — bukan dibuatkan akun. Kalau tidak, siapa pun yang punya
     * akun Google bisa masuk ke sistem broadcast.
     */
    public function callback(): RedirectResponse
    {
        try {
            $googleUser = Socialite::driver('google')->user();
        } catch (\Throwable $e) {
            Log::warning('Login Google gagal: '.$e->getMessage());

            return redirect()->route('login')
                ->withErrors(['email' => 'Login dengan Google gagal. Coba lagi.']);
        }

        $email = $googleUser->getEmail();

        if (! $email) {
            return redirect()->route('login')
                ->withErrors(['email' => 'Akun Google tidak memberikan alamat email.']);
        }

        $user = User::where('email', $email)->first();

        if (! $user) {
            return redirect()->route('login')
                ->withErrors(['email' => 'Akun '.$email.' belum terdaftar. Hubungi admin untuk mendapat akses.']);
        }

        // Simpan tautan ke akun Google pada login pertama.
        if (! $user->google_id) {
            $user->forceFill([
                'google_id' => $googleUser->getId(),
                'avatar' => $googleUser->getAvatar(),
            ])->save();
        }

        Auth::login($user, remember: true);

        request()->session()->regenerate();

        return redirect()->intended($user->berandaUrl());
    }
}
