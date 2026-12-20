<?php

namespace Tests\Feature;

use App\Models\DaftarKontak;
use App\Models\Kampanye;
use App\Models\User;
use App\Models\WaDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Halaman detail kampanye tidak boleh mengirim seluruh baris wa_devices ke peramban.
 *
 * Dulu `KampanyeController::show` memanggil `load('daftar', 'devices')` lalu
 * mengirim `$kampanye` utuh ke Inertia, sehingga SETIAP kolom wa_devices untuk
 * setiap nomor kolam ikut ter-serialisasi ke props halaman — padahal
 * resources/js/pages/kampanye/show.tsx tidak pernah membacanya sama sekali.
 *
 * Saat itu payload-nya cuma pemborosan. Ia berubah jadi KEBOCORAN begitu
 * wa_devices ditambahi kolom milik gerbang: URL webhook memuat rahasia yang
 * merupakan satu-satunya penjaga endpoint pesan masuk, dan halaman kampanye
 * boleh dibuka peran Operator — peran yang sengaja TIDAK diberi akses ke area
 * nomor.
 *
 * Tes ini menjaga batas itu supaya tidak pulih diam-diam lewat `load()` atau
 * eager-load global di kemudian hari.
 */
class PropsKampanyeTest extends TestCase
{
    use RefreshDatabase;

    private function kampanye(): Kampanye
    {
        $device = WaDevice::create([
            'nama' => 'dandy-01',
            'status' => WaDevice::STATUS_CONNECTED,
            'aktif' => true,
            'kuota_harian' => 50,
        ]);

        $daftar = DaftarKontak::create([
            'nama' => 'Daftar uji',
            'berkas_nama_asli' => 'uji.xlsx',
            'berkas_path' => 'kontak/uji.xlsx',
            'berkas_ukuran' => 100,
        ]);

        $k = Kampanye::create([
            'nama' => 'Promo',
            'daftar_kontak_id' => $daftar->id,
            'pesan' => 'Halo',
            'jam_mulai' => '09:00',
            'jam_selesai' => '17:00',
            'jeda_min' => 45,
            'jeda_maks' => 120,
            'status' => Kampanye::STATUS_DRAFT,
        ]);
        $k->devices()->sync([$device->id]);

        return $k;
    }

    public function test_props_kampanye_tidak_memuat_relasi_devices(): void
    {
        $k = $this->kampanye();

        $this->actingAs(User::factory()->pemilik()->create())
            ->get("/kampanye/{$k->id}")
            ->assertOk()
            ->assertInertia(
                fn ($page) => $page
                    ->component('kampanye/show')
                    // Inti tes: relasi devices TIDAK ikut terkirim.
                    ->missing('kampanye.devices')
            );
    }

    public function test_nomor_pengirim_tetap_terkirim_meski_relasi_tidak_dimuat(): void
    {
        // Pagar terhadap perbaikan yang kebablasan: menghapus load('devices')
        // tidak boleh ikut mengosongkan daftar nomor pengirim, yang dihitung
        // lewat builder relasi dan memang tetap dibutuhkan halaman.
        $k = $this->kampanye();

        $this->actingAs(User::factory()->pemilik()->create())
            ->get("/kampanye/{$k->id}")
            ->assertOk()
            ->assertInertia(
                fn ($page) => $page
                    ->has('nomorPengirim', 1)
                    ->where('nomorPengirim.0.nama', 'dandy-01')
            );
    }
}
