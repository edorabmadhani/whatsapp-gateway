<?php

namespace Tests\Feature;

use App\Models\DaftarKontak;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Hapus daftar kontak dimatikan sementara lewat satu saklar
 * (`config/whatsapp.php` → `izin.hapus_daftar_kontak`).
 *
 * Menyembunyikan tombolnya saja tidak menutup apa pun: rutenya masih bisa
 * dipanggil langsung, dan penghapusan di sini ikut membuang berkas unggahan
 * aslinya — tidak bisa dibatalkan.
 */
class HapusDaftarKontakTest extends TestCase
{
    use RefreshDatabase;

    private function daftar(): DaftarKontak
    {
        return DaftarKontak::create([
            'nama' => 'DB1',
            'berkas_nama_asli' => 'DB1.xlsx',
            'berkas_path' => 'kontak/uji-db1.xlsx',
            'berkas_ukuran' => 15000,
        ]);
    }

    public function test_rute_hapus_ditolak_saat_saklar_mati(): void
    {
        config(['whatsapp.izin.hapus_daftar_kontak' => false]);

        $d = $this->daftar();

        $this->actingAs(User::factory()->pemilik()->create())
            ->delete("/kontak/{$d->id}")
            ->assertSessionHas('error');

        $this->assertDatabaseHas('daftar_kontak', ['id' => $d->id]);
    }

    public function test_tombol_hapus_tidak_ditawarkan_saat_saklar_mati(): void
    {
        config(['whatsapp.izin.hapus_daftar_kontak' => false]);

        $this->actingAs(User::factory()->pemilik()->create())
            ->get('/kontak')
            ->assertInertia(fn ($page) => $page->where('bolehHapus', false));
    }

    public function test_bisa_dihidupkan_lagi_lewat_saklar_yang_sama(): void
    {
        // Bukti bahwa ini benar-benar sementara: satu setelan mengembalikan
        // tombol DAN rutenya sekaligus, tanpa mengubah kode.
        config(['whatsapp.izin.hapus_daftar_kontak' => true]);

        $d = $this->daftar();

        $this->actingAs(User::factory()->pemilik()->create())
            ->delete("/kontak/{$d->id}")
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('daftar_kontak', ['id' => $d->id]);

        $this->actingAs(User::factory()->pemilik()->create())
            ->get('/kontak')
            ->assertInertia(fn ($page) => $page->where('bolehHapus', true));
    }
}
