<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WaDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfilDeviceTest extends TestCase
{
    use RefreshDatabase;

    private function siap(): array
    {
        // Admin: peran terendah yang boleh menyentuh area Nomor WhatsApp.
        $user = User::factory()->admin()->create();
        $device = WaDevice::create([
            'nama' => 'Test-jalan',
            'status' => WaDevice::STATUS_CONNECTED,
            'aktif' => true,
            'kuota_harian' => 50,
        ]);

        return [$user, $device];
    }

    public function test_menyimpan_nomor_dan_nama_profil(): void
    {
        [$user, $device] = $this->siap();

        $this->actingAs($user)->postJson("/nomor/{$device->id}/profil", [
            'nomor' => '6281200001234:24@s.whatsapp.net',
            'nama_profil' => 'Toko Contoh',
            'avatar' => 'https://contoh/pp.jpg',
        ])->assertOk();

        $segar = $device->fresh();
        // JID lengkap harus dipotong jadi nomornya saja.
        $this->assertSame('6281200001234', $segar->nomor);
        $this->assertSame('Toko Contoh', $segar->nama_profil);
        $this->assertSame('https://contoh/pp.jpg', $segar->avatar);
    }

    public function test_nomor_polos_tanpa_jid_tetap_diterima(): void
    {
        [$user, $device] = $this->siap();

        $this->actingAs($user)->postJson("/nomor/{$device->id}/profil", ['nomor' => '6281200001234'])->assertOk();

        $this->assertSame('6281200001234', $device->fresh()->nomor);
    }

    public function test_kolom_yang_tidak_dikirim_tidak_menghapus_data_lama(): void
    {
        [$user, $device] = $this->siap();
        $device->update(['nomor' => '6281200001234', 'nama_profil' => 'Toko Contoh']);

        $this->actingAs($user)->postJson("/nomor/{$device->id}/profil", [
            'avatar' => 'https://contoh/baru.jpg',
        ])->assertOk();

        $segar = $device->fresh();
        $this->assertSame('6281200001234', $segar->nomor);
        $this->assertSame('Toko Contoh', $segar->nama_profil);
        $this->assertSame('https://contoh/baru.jpg', $segar->avatar);
    }

    public function test_butuh_login(): void
    {
        [, $device] = $this->siap();

        $this->postJson("/nomor/{$device->id}/profil", ['nomor' => '628'])->assertUnauthorized();
    }
}
