<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Uji pendaftaran mandiri bawaan starter kit sengaja DIBALIK.
 *
 * Sistem ini satu pemilik: rute `register` dihapus dan `GoogleController`
 * menolak email yang belum terdaftar. Akun dibuat lewat `php artisan wa:user`.
 * Yang diuji sekarang justru kebalikannya — memastikan pintu pendaftaran
 * benar-benar tertutup dan tidak diam-diam terbuka lagi saat starter kit
 * diperbarui.
 */
class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_halaman_pendaftaran_tidak_tersedia(): void
    {
        $this->get('/register')->assertNotFound();
    }

    public function test_pendaftaran_mandiri_ditolak(): void
    {
        $this->post('/register', [
            'name' => 'Orang Asing',
            'email' => 'asing@contoh.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])->assertNotFound();

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'asing@contoh.com']);
    }

    public function test_rute_register_tidak_terdaftar(): void
    {
        $this->assertFalse(
            app('router')->getRoutes()->hasNamedRoute('register'),
            'Rute register harus tetap tidak ada — sistem ini satu pemilik.'
        );
    }
}
