<?php

namespace Tests\Feature;

use App\Enums\Peran;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Naik pangkat sendiri adalah kebocoran yang paling merugikan: sekali berhasil,
 * seluruh matriks peran tidak ada artinya lagi. Berkas ini menutup jalannya
 * satu per satu.
 */
class EskalasiPeranTest extends TestCase
{
    use RefreshDatabase;

    public function test_selain_pemilik_tidak_bisa_menyentuh_kelola_akun(): void
    {
        $korban = User::factory()->agen()->create();

        foreach (['admin', 'operator', 'agen'] as $peran) {
            $user = User::factory()->create(['peran' => Peran::from($peran)]);

            // Bukan cuma halamannya — setiap aksi di dalamnya ikut ditutup.
            $this->actingAs($user)->get('/pengguna')->assertForbidden();

            $this->actingAs($user)->post('/pengguna', [
                'name' => 'Sisipan',
                'email' => "sisipan-{$peran}@contoh.com",
                'peran' => 'pemilik',
            ])->assertForbidden();

            $this->actingAs($user)->post("/pengguna/{$korban->id}/peran", ['peran' => 'pemilik'])
                ->assertForbidden();

            $this->actingAs($user)->post("/pengguna/{$korban->id}/sandi", [
                'password' => 'sandibaru123',
                'password_confirmation' => 'sandibaru123',
            ])->assertForbidden();

            $this->actingAs($user)->delete("/pengguna/{$korban->id}")->assertForbidden();
        }

        // Tidak ada satu pun yang berhasil menaikkan peran siapa pun. Skenario
        // ini sengaja tanpa Pemilik sama sekali, jadi kalau ada yang muncul,
        // dia lahir dari salah satu percobaan di atas.
        $this->assertSame(Peran::AGEN, $korban->fresh()->peran);
        $this->assertSame(0, User::where('peran', Peran::PEMILIK)->count(),
            'Ada akun Pemilik baru — berarti salah satu percobaan eskalasi tembus.');
    }

    public function test_peran_tidak_bisa_disisipkan_lewat_ubah_profil(): void
    {
        // `peran` bukan atribut fillable, jadi sisipan seperti ini harus jatuh
        // tanpa efek — bukan bergantung pada validasi yang bisa lupa ditulis.
        $agen = User::factory()->agen()->create();

        $this->actingAs($agen)->patch('/settings/profile', [
            'name' => 'Agen',
            'email' => $agen->email,
            'peran' => 'pemilik',
        ]);

        $this->assertSame(Peran::AGEN, $agen->fresh()->peran);
    }

    public function test_pemilik_tidak_bisa_mengubah_peran_dirinya_sendiri(): void
    {
        // Kalau boleh, Pemilik terakhir bisa salah klik dan mengunci semua orang
        // keluar: tak ada lagi yang bisa mengelola akun, dan sistem ini tidak
        // punya pendaftaran mandiri untuk memulihkannya.
        $pemilik = User::factory()->pemilik()->create();

        $this->actingAs($pemilik)->post("/pengguna/{$pemilik->id}/peran", ['peran' => 'agen'])
            ->assertSessionHas('error');

        $this->assertSame(Peran::PEMILIK, $pemilik->fresh()->peran);
    }

    public function test_pemilik_terakhir_tidak_bisa_diturunkan(): void
    {
        $pemilik = User::factory()->pemilik()->create();
        $lain = User::factory()->admin()->create();

        // Lewat Admin pun tidak bisa — dia tidak punya akses ke sana sama sekali.
        $this->actingAs($lain)->post("/pengguna/{$pemilik->id}/peran", ['peran' => 'agen'])
            ->assertForbidden();

        $this->assertSame(Peran::PEMILIK, $pemilik->fresh()->peran);
    }

    public function test_pemilik_terakhir_tidak_bisa_dihapus(): void
    {
        $pemilik = User::factory()->pemilik()->create();
        $kedua = User::factory()->pemilik()->create();

        // Dua Pemilik: yang satu boleh dihapus.
        $this->actingAs($pemilik)->delete("/pengguna/{$kedua->id}")->assertSessionHas('success');

        // Sisa satu: sekarang terkunci, meski dia sendiri yang meminta.
        $sisa = User::factory()->agen()->create();
        $this->actingAs($pemilik)->delete("/pengguna/{$sisa->id}")->assertSessionHas('success');
        $this->assertSame(1, User::where('peran', Peran::PEMILIK)->count());
    }

    public function test_pemilik_bisa_menurunkan_pemilik_lain_selama_masih_ada_sisa(): void
    {
        $pemilik = User::factory()->pemilik()->create();
        $kedua = User::factory()->pemilik()->create();

        $this->actingAs($pemilik)->post("/pengguna/{$kedua->id}/peran", ['peran' => 'operator'])
            ->assertSessionHas('success');

        $this->assertSame(Peran::OPERATOR, $kedua->fresh()->peran);
    }

    public function test_peran_asal_asalan_ditolak(): void
    {
        $pemilik = User::factory()->pemilik()->create();

        $this->actingAs($pemilik)->post('/pengguna', [
            'name' => 'Ngawur',
            'email' => 'ngawur@contoh.com',
            'peran' => 'superadmin',
        ])->assertSessionHasErrors('peran');

        $this->assertDatabaseMissing('users', ['email' => 'ngawur@contoh.com']);
    }

    public function test_akun_baru_lahir_dengan_peran_yang_dipilih(): void
    {
        $pemilik = User::factory()->pemilik()->create();

        $this->actingAs($pemilik)->post('/pengguna', [
            'name' => 'Operator Baru',
            'email' => 'operator@contoh.com',
            'peran' => 'operator',
        ])->assertRedirect();

        $this->assertSame(Peran::OPERATOR, User::where('email', 'operator@contoh.com')->first()->peran);
    }
}
