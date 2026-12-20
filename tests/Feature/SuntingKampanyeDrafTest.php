<?php

namespace Tests\Feature;

use App\Models\BalasanOtomatis;
use App\Models\DaftarKontak;
use App\Models\Kampanye;
use App\Models\Kontak;
use App\Models\Sasaran;
use App\Models\User;
use App\Models\WaDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Menyunting kampanye yang masih DRAF.
 *
 * Sengaja dibatasi ke draf. Begitu kampanye berjalan, sebagian orang sudah
 * menerima pesannya — mengubah isi pesan setelah itu membuat satu daftar
 * penerima menerima dua tawaran berbeda tanpa jejak mana yang mana, dan
 * mengganti daftar kontaknya akan membuang sasaran yang sudah terkirim.
 */
class SuntingKampanyeDrafTest extends TestCase
{
    use RefreshDatabase;

    private WaDevice $device;

    protected function setUp(): void
    {
        parent::setUp();

        $this->device = WaDevice::create([
            'nama' => 'dandy-01', 'status' => WaDevice::STATUS_CONNECTED,
            'aktif' => true, 'kuota_harian' => 50,
        ]);
    }

    private function daftar(string $nama, int $jumlah): DaftarKontak
    {
        $d = DaftarKontak::create([
            'nama' => $nama, 'berkas_nama_asli' => "{$nama}.xlsx",
            'berkas_path' => "kontak/{$nama}.xlsx", 'berkas_ukuran' => 100,
        ]);

        for ($i = 1; $i <= $jumlah; $i++) {
            $nomor = '6281'.substr(md5($nama), 0, 6).str_pad((string) $i, 3, '0', STR_PAD_LEFT);

            Kontak::create([
                'daftar_kontak_id' => $d->id, 'nomor' => $nomor, 'nomor_asli' => $nomor,
                'status' => Kontak::STATUS_VALID,
            ]);
        }

        return $d;
    }

    private function kampanye(DaftarKontak $daftar, string $status = Kampanye::STATUS_DRAFT): Kampanye
    {
        $k = Kampanye::create([
            'nama' => 'Promo', 'daftar_kontak_id' => $daftar->id, 'pesan' => 'Pesan lama',
            'jam_mulai' => '09:00', 'jam_selesai' => '17:00',
            'jeda_min' => 45, 'jeda_maks' => 120, 'status' => $status,
        ]);
        $k->devices()->sync([$this->device->id]);

        foreach ($daftar->kontak as $kontak) {
            Sasaran::create([
                'kampanye_id' => $k->id, 'kontak_id' => $kontak->id,
                'nama' => $kontak->nama, 'nomor' => $kontak->nomor,
                'status' => Sasaran::STATUS_MENUNGGU,
            ]);
        }

        return $k;
    }

    private function isian(Kampanye $k, array $ganti = []): array
    {
        return array_merge([
            'nama' => $k->nama,
            'daftar_kontak_id' => $k->daftar_kontak_id,
            'pesan' => $k->pesan,
            'devices' => [$this->device->id],
            'jam_mulai' => '09:00',
            'jam_selesai' => '17:00',
            'jeda_min' => 45,
            'jeda_maks' => 120,
        ], $ganti);
    }

    public function test_bisa_mengubah_isi_pesan_draf(): void
    {
        $k = $this->kampanye($this->daftar('A', 3));

        $this->actingAs(User::factory()->pemilik()->create())
            ->put("/kampanye/{$k->id}", $this->isian($k, ['pesan' => 'Pesan baru {nama}']))
            ->assertRedirect("/kampanye/{$k->id}");

        $this->assertSame('Pesan baru {nama}', $k->fresh()->pesan);
    }

    public function test_sasaran_tidak_dibangun_ulang_kalau_daftar_kontaknya_sama(): void
    {
        // Membangun ulang percuma justru membuang catatan yang sudah menempel
        // di tiap sasaran.
        $k = $this->kampanye($this->daftar('A', 3));
        $idAwal = $k->sasaran()->pluck('id')->all();

        $this->actingAs(User::factory()->pemilik()->create())
            ->put("/kampanye/{$k->id}", $this->isian($k, ['pesan' => 'Pesan baru']));

        $this->assertSame($idAwal, $k->fresh()->sasaran()->pluck('id')->all());
    }

    public function test_ganti_daftar_kontak_membangun_ulang_sasaran(): void
    {
        $k = $this->kampanye($this->daftar('A', 3));
        $lain = $this->daftar('B', 7);

        $this->actingAs(User::factory()->pemilik()->create())
            ->put("/kampanye/{$k->id}", $this->isian($k, ['daftar_kontak_id' => $lain->id]));

        $this->assertSame(7, $k->fresh()->sasaran()->count());
        $this->assertSame($lain->id, $k->fresh()->daftar_kontak_id);
    }

    public function test_kampanye_yang_sudah_berjalan_tidak_bisa_disunting(): void
    {
        $k = $this->kampanye($this->daftar('A', 3), Kampanye::STATUS_BERJALAN);
        $pemilik = User::factory()->pemilik()->create();

        $this->actingAs($pemilik)->get("/kampanye/{$k->id}/edit")->assertForbidden();
        $this->actingAs($pemilik)->put("/kampanye/{$k->id}", $this->isian($k, ['pesan' => 'Diubah']))
            ->assertForbidden();

        $this->assertSame('Pesan lama', $k->fresh()->pesan);
    }

    public function test_kampanye_selesai_juga_terkunci(): void
    {
        $k = $this->kampanye($this->daftar('A', 3), Kampanye::STATUS_SELESAI);

        $this->actingAs(User::factory()->pemilik()->create())
            ->put("/kampanye/{$k->id}", $this->isian($k, ['pesan' => 'Diubah']))
            ->assertForbidden();
    }

    public function test_skrip_balasan_ikut_tersunting(): void
    {
        $k = $this->kampanye($this->daftar('A', 3));
        BalasanOtomatis::create(['kampanye_id' => $k->id, 'urutan' => 1, 'isi' => 'Lama', 'aktif' => true]);

        $this->actingAs(User::factory()->pemilik()->create())
            ->put("/kampanye/{$k->id}", $this->isian($k, [
                'balasan' => [
                    ['isi' => 'Balasan 1 baru', 'aktif' => true],
                    ['isi' => 'Balasan 2 baru', 'aktif' => false],
                ],
            ]));

        $balasan = $k->fresh()->balasanOtomatis()->orderBy('urutan')->get();

        $this->assertCount(2, $balasan);
        $this->assertSame('Balasan 1 baru', $balasan[0]->isi);
        $this->assertFalse((bool) $balasan[1]->aktif);
    }

    public function test_aturan_validasi_sama_dengan_saat_membuat(): void
    {
        // Kalau aturannya terpisah, sunting bisa meloloskan hal yang ditolak
        // saat membuat — mis. jeda maksimal lebih kecil dari minimal.
        $k = $this->kampanye($this->daftar('A', 3));

        $this->actingAs(User::factory()->pemilik()->create())
            ->put("/kampanye/{$k->id}", $this->isian($k, ['jeda_min' => 100, 'jeda_maks' => 10]))
            ->assertSessionHasErrors('jeda_maks');
    }

    public function test_operator_boleh_menyunting_agen_tidak(): void
    {
        $k = $this->kampanye($this->daftar('A', 3));

        $this->actingAs(User::factory()->operator()->create())
            ->get("/kampanye/{$k->id}/edit")->assertOk();

        $this->actingAs(User::factory()->agen()->create())
            ->get("/kampanye/{$k->id}/edit")->assertForbidden();
    }
}
