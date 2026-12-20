<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PenggunaTest extends TestCase
{
    use RefreshDatabase;

    private function pemilik(): User
    {
        // Hanya Pemilik yang boleh membuka /pengguna sama sekali; peran lain
        // ditolak sebelum sampai ke controller (lihat EskalasiPeranTest).
        return User::factory()->pemilik()->create([
            'name' => 'Edo',
            'email' => 'edo@contoh.com',
            'password' => Hash::make('rahasia12345'),
        ]);
    }

    public function test_halaman_butuh_login(): void
    {
        $this->get('/pengguna')->assertRedirect('/login');
    }

    public function test_menambah_pengguna_dengan_sandi(): void
    {
        $this->actingAs($this->pemilik())->post('/pengguna', [
            'name' => 'Dandy',
            'email' => 'dandy@contoh.com',
            'password' => 'sandibaru123',
            'password_confirmation' => 'sandibaru123',
            'peran' => 'agen',
        ])->assertRedirect();

        $baru = User::where('email', 'dandy@contoh.com')->first();
        $this->assertNotNull($baru);
        $this->assertTrue(Hash::check('sandibaru123', $baru->password));
    }

    public function test_menambah_pengguna_tanpa_sandi_untuk_login_google(): void
    {
        $this->actingAs($this->pemilik())->post('/pengguna', [
            'name' => 'Hanya Google',
            'email' => 'google@contoh.com',
            'peran' => 'agen',
        ])->assertRedirect();

        $this->assertNull(User::where('email', 'google@contoh.com')->first()->password);
    }

    public function test_menolak_email_kembar(): void
    {
        $pemilik = $this->pemilik();

        $this->actingAs($pemilik)->post('/pengguna', [
            'name' => 'Kembar',
            'email' => $pemilik->email,
            'peran' => 'agen',
        ])->assertSessionHasErrors('email');

        $this->assertSame(1, User::count());
    }

    public function test_menolak_sandi_terlalu_pendek(): void
    {
        $this->actingAs($this->pemilik())->post('/pengguna', [
            'name' => 'Pendek',
            'email' => 'pendek@contoh.com',
            'password' => 'abc',
            'password_confirmation' => 'abc',
            'peran' => 'agen',
        ])->assertSessionHasErrors('password');
    }

    public function test_tidak_bisa_menghapus_akun_sendiri(): void
    {
        $pemilik = $this->pemilik();
        User::create(['name' => 'Lain', 'email' => 'lain@contoh.com', 'password' => Hash::make('rahasia12345')]);

        $this->actingAs($pemilik)->delete("/pengguna/{$pemilik->id}")->assertSessionHas('error');

        $this->assertDatabaseHas('users', ['id' => $pemilik->id]);
    }

    public function test_tidak_bisa_menghapus_akun_terakhir(): void
    {
        // Kalau akun terakhir bisa dihapus, sistemnya tidak bisa dimasuki lagi
        // sama sekali — tidak ada pendaftaran mandiri untuk memulihkannya.
        $pemilik = $this->pemilik();
        $lain = User::create(['name' => 'Lain', 'email' => 'lain@contoh.com', 'password' => Hash::make('rahasia12345')]);

        $this->actingAs($pemilik)->delete("/pengguna/{$lain->id}")->assertSessionHas('success');
        $this->assertSame(1, User::count());

        // Sisa satu: bahkan lewat rute langsung pun harus tertolak.
        $this->actingAs($pemilik)->delete("/pengguna/{$pemilik->id}")->assertSessionHas('error');
        $this->assertSame(1, User::count());
    }

    public function test_bisa_menghapus_pengguna_lain(): void
    {
        $pemilik = $this->pemilik();
        $lain = User::create(['name' => 'Lain', 'email' => 'lain@contoh.com', 'password' => Hash::make('rahasia12345')]);

        $this->actingAs($pemilik)->delete("/pengguna/{$lain->id}")->assertSessionHas('success');

        $this->assertDatabaseMissing('users', ['id' => $lain->id]);
    }

    public function test_mengubah_sandi_pengguna_lain(): void
    {
        $pemilik = $this->pemilik();
        $lain = User::create(['name' => 'Lain', 'email' => 'lain@contoh.com', 'password' => Hash::make('lama12345678')]);

        $this->actingAs($pemilik)->post("/pengguna/{$lain->id}/sandi", [
            'password' => 'barubanget123',
            'password_confirmation' => 'barubanget123',
        ])->assertSessionHas('success');

        $this->assertTrue(Hash::check('barubanget123', $lain->fresh()->password));
    }

    public function test_menolak_mengosongkan_sandi_akun_yang_belum_tertaut_google(): void
    {
        // Tanpa sandi DAN tanpa Google, akun itu tidak punya cara masuk apa pun.
        $pemilik = $this->pemilik();
        $lain = User::create(['name' => 'Lain', 'email' => 'lain@contoh.com', 'password' => Hash::make('lama12345678')]);

        $this->actingAs($pemilik)->post("/pengguna/{$lain->id}/sandi", ['password' => ''])
            ->assertSessionHas('error');

        $this->assertNotNull($lain->fresh()->password);
    }

    public function test_boleh_mengosongkan_sandi_kalau_google_sudah_tertaut(): void
    {
        $pemilik = $this->pemilik();
        $lain = User::create([
            'name' => 'Lain',
            'email' => 'lain@contoh.com',
            'password' => Hash::make('lama12345678'),
            'google_id' => '123456',
        ]);

        $this->actingAs($pemilik)->post("/pengguna/{$lain->id}/sandi", ['password' => ''])
            ->assertSessionHas('success');

        $this->assertNull($lain->fresh()->password);
    }
}
