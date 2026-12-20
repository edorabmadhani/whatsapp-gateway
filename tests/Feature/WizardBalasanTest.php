<?php

namespace Tests\Feature;

use App\Models\DaftarKontak;
use App\Models\Kampanye;
use App\Models\Kontak;
use App\Models\User;
use App\Models\WaDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WizardBalasanTest extends TestCase
{
    use RefreshDatabase;

    private function siap(): array
    {
        // Operator: peran terendah yang boleh membuat kampanye.
        $user = User::factory()->operator()->create();

        WaDevice::create(['nama' => 'dandy-01', 'status' => WaDevice::STATUS_CONNECTED, 'aktif' => true, 'kuota_harian' => 50]);

        $daftar = DaftarKontak::create([
            'nama' => 'Daftar', 'berkas_nama_asli' => 'a.csv', 'berkas_path' => 'kontak/a.csv',
            'berkas_ukuran' => 10,
        ]);
        Kontak::create([
            'daftar_kontak_id' => $daftar->id, 'nomor' => '628123456789',
            'nomor_asli' => '08123456789', 'status' => Kontak::STATUS_VALID,
        ]);

        return [$user, $daftar];
    }

    private function payload(DaftarKontak $daftar, array $balasan = []): array
    {
        return array_filter([
            'nama' => 'Promo',
            'daftar_kontak_id' => $daftar->id,
            'pesan' => 'Halo {nama}',
            'jam_mulai' => '09:00',
            'jam_selesai' => '17:00',
            'jeda_min' => 45,
            'jeda_maks' => 120,
            'kuota_harian' => 0,
            'balasan' => $balasan,
        ], fn ($v) => $v !== []);
    }

    public function test_skrip_balasan_ikut_tersimpan_saat_kampanye_dibuat(): void
    {
        [$user, $daftar] = $this->siap();

        $this->actingAs($user)->post('/kampanye', $this->payload($daftar, [
            ['isi' => 'Balasan satu', 'aktif' => true],
            ['isi' => 'Balasan dua', 'aktif' => true],
        ]))->assertRedirect();

        $k = Kampanye::first();
        $this->assertSame(2, $k->balasanOtomatis()->count());
        $this->assertSame('Balasan satu', $k->balasanOtomatis()->where('urutan', 1)->first()->isi);
        $this->assertSame('Balasan dua', $k->balasanOtomatis()->where('urutan', 2)->first()->isi);
    }

    public function test_kampanye_tanpa_skrip_tetap_bisa_dibuat(): void
    {
        [$user, $daftar] = $this->siap();

        $this->actingAs($user)->post('/kampanye', $this->payload($daftar))->assertRedirect();

        $this->assertSame(0, Kampanye::first()->balasanOtomatis()->count());
    }

    public function test_menolak_langkah_balasan_yang_kosong(): void
    {
        [$user, $daftar] = $this->siap();

        $this->actingAs($user)
            ->post('/kampanye', $this->payload($daftar, [['isi' => '', 'aktif' => true]]))
            ->assertSessionHasErrors('balasan.0.isi');

        $this->assertSame(0, Kampanye::count());
    }
}
