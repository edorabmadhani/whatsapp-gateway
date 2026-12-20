<?php

namespace Tests\Feature;

use App\Enums\Peran;
use App\Models\User;
use App\Models\WaDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Token socket.io gerbang: penjaga socket yang sebenarnya.
 *
 * nginx aaPanel produksi tak punya modul auth_request, jadi kanal socket.io tidak
 * dijaga di lapisan proxy. Penutupannya token HMAC yang diterbitkan endpoint ini
 * dan diverifikasi gerbang (gateway/server/lib/auth.js). Yang diuji di sini:
 * bentuk tokennya PERSIS sama dengan yang dituntut auth.js, dan cakupannya benar.
 */
class GerbangTokenTest extends TestCase
{
    use RefreshDatabase;

    private function device(string $nama, ?int $pemilik = null): WaDevice
    {
        return WaDevice::create([
            'nama' => $nama,
            'nomor' => null,
            'status' => WaDevice::STATUS_DISCONNECTED,
            'aktif' => true,
            'kuota_harian' => 0,
            'dibuat_oleh' => $pemilik,
        ]);
    }

    /** Verifikasi token dengan algoritma yang SAMA persis dengan auth.js. */
    private function bongkar(string $token, string $rahasia): array
    {
        [$p, $h] = explode('.', $token, 2);
        $b64 = fn (string $d) => rtrim(strtr(base64_encode($d), '+/', '-_'), '=');

        $this->assertSame($b64(hash_hmac('sha256', $p, $rahasia, true)), $h,
            'Tanda tangan HMAC tidak cocok dengan yang akan dihitung auth.js.');

        $json = base64_decode(strtr($p, '-_', '+/'));

        return json_decode($json, true);
    }

    public function test_token_ditandatangani_dan_memuat_nomor_yang_terlihat(): void
    {
        config()->set('whatsapp.gerbang.socket_secret', 'rahasia-uji');

        $this->device('Anglingdarma-3');
        $this->device('LaundryBarokah');

        $balasan = $this->actingAs(User::factory()->pemilik()->create())
            ->getJson('/gerbang/token')
            ->assertOk();

        $token = $balasan->json('token');
        $this->assertNotEmpty($token);

        $isi = $this->bongkar($token, 'rahasia-uji');

        $this->assertEqualsCanonicalizing(['Anglingdarma-3', 'LaundryBarokah'], $isi['d']);
        $this->assertGreaterThan(time(), $isi['exp'], 'exp harus di masa depan.');
    }

    public function test_secret_kosong_membalas_token_kosong(): void
    {
        // Penjagaan socket mati -> gerbang meloloskan semua -> token "asli" tak
        // perlu. Balasannya kosong, bukan galat, supaya frontend tetap jalan.
        config()->set('whatsapp.gerbang.socket_secret', '');

        $this->actingAs(User::factory()->pemilik()->create())
            ->getJson('/gerbang/token')
            ->assertOk()
            ->assertJson(['token' => '']);
    }

    public function test_token_hanya_memuat_nomor_milik_pengguna_berperan_terbatas(): void
    {
        // Peran yang tak punya NOMOR_SEMUA hanya melihat nomor buatannya sendiri
        // (scopeTerlihatOleh). Tokennya tidak boleh memberi kuasa atas nomor
        // orang lain — kalau bocor, ia tetap tak bisa menyentuh nomor di luar
        // cakupannya karena bolehSentuh mengecek daftar `d`.
        config()->set('whatsapp.gerbang.socket_secret', 'rahasia-uji');

        $penaut = User::factory()->create(['peran' => Peran::PENAUT]);
        $lain = User::factory()->create(['peran' => Peran::PENAUT]);
        $this->device('Punyaku', $penaut->id);
        $this->device('PunyaOrangLain', $lain->id);

        $token = $this->actingAs($penaut)->getJson('/gerbang/token')->json('token');
        $isi = $this->bongkar($token, 'rahasia-uji');

        $this->assertContains('Punyaku', $isi['d']);
        $this->assertNotContains('PunyaOrangLain', $isi['d'],
            'Token tidak boleh memuat nomor di luar cakupan pengguna.');
    }

    public function test_tanpa_login_ditolak(): void
    {
        // Permintaan JSON tanpa sesi -> 401, bukan redirect ke /login.
        $this->getJson('/gerbang/token')->assertUnauthorized();
    }
}
