<?php

namespace Tests\Feature;

use App\Jobs\KirimSatuPesanJob;
use App\Models\Kampanye;
use App\Models\Sasaran;
use App\Models\WaDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Laju pengiriman kampanye harus mengikuti `jeda_min`/`jeda_maks`.
 *
 * BUG YANG DITUTUP BERKAS INI (7 Agu 2026). Dulu tiap denyut penjadwal
 * mengirim TEPAT SATU pesan. Karena penjadwal berdenyut tiap menit, laju
 * sebenarnya terkunci di 1 pesan/menit — setelan jeda tidak pernah berpengaruh,
 * 5 detik maupun 50 detik hasilnya sama. Kampanye 100 penerima butuh 100 menit,
 * jauh melebihi jendela kirim yang biasa dipakai (mis. 13:10–14:00), jadi tidak
 * pernah selesai dalam sehari.
 */
class LajuKirimKampanyeTest extends TestCase
{
    use RefreshDatabase;

    private Kampanye $kampanye;

    protected function setUp(): void
    {
        parent::setUp();

        $device = WaDevice::create([
            'nama' => 'dandy-01', 'status' => WaDevice::STATUS_CONNECTED,
            'nomor' => '628111111111', 'aktif' => true, 'kuota_harian' => 500,
        ]);

        $this->kampanye = Kampanye::create([
            'nama' => 'Promo', 'pesan' => 'Halo {nama}',
            'jam_mulai' => '00:00', 'jam_selesai' => '23:59',
            'jeda_min' => 6, 'jeda_maks' => 6,   // tetap, supaya hitungannya pasti
            'status' => Kampanye::STATUS_BERJALAN, 'kuota_harian' => 0,
        ]);
        $this->kampanye->devices()->sync([$device->id]);
    }

    private function isiSasaran(int $jumlah): void
    {
        for ($i = 1; $i <= $jumlah; $i++) {
            Sasaran::create([
                'kampanye_id' => $this->kampanye->id,
                'nama' => "Orang {$i}",
                'nomor' => '62812345'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'status' => Sasaran::STATUS_MENUNGGU,
            ]);
        }
    }

    public function test_satu_denyut_menjadwalkan_seminutan_pesan_bukan_satu(): void
    {
        Queue::fake();
        $this->isiSasaran(50);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        // Jeda 6 detik, jendela penjadwalan 60 detik → sekitar 10-11 pesan
        // (jumlah persisnya bergeser sedikit tergantung detik saat dijalankan).
        // Yang penting: JAUH lebih dari satu, karena dulu selalu tepat satu.
        $jumlah = Sasaran::whereNotNull('dijadwalkan_pada')->count();

        $this->assertGreaterThanOrEqual(9, $jumlah, "Hanya {$jumlah} pesan dijadwalkan — laju masih terkunci.");
        $this->assertLessThanOrEqual(11, $jumlah);
    }

    public function test_jeda_yang_lebih_lebar_menghasilkan_lebih_sedikit_pesan(): void
    {
        // Bukti bahwa setelan jeda benar-benar berpengaruh — dulu tidak.
        Queue::fake();
        $this->kampanye->update(['jeda_min' => 30, 'jeda_maks' => 30]);
        $this->isiSasaran(50);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        // Jeda 30 detik dalam jendela 60 detik → 2-3 pesan, jauh lebih sedikit
        // daripada jeda 6 detik yang menghasilkan ~10.
        $jumlah = Sasaran::whereNotNull('dijadwalkan_pada')->count();

        $this->assertGreaterThanOrEqual(2, $jumlah);
        $this->assertLessThanOrEqual(3, $jumlah, 'Jeda lebar seharusnya menekan jumlah pesan per denyut.');
    }

    public function test_tiap_pesan_dititipkan_dengan_penundaan_bertingkat(): void
    {
        // Kalau semuanya dilepas tanpa penundaan, pekerja antrean
        // menghabiskannya beruntun dalam hitungan detik — jeda yang jadi
        // pengaman utama terhadap pemblokiran hilang sama sekali.
        Queue::fake();
        $this->isiSasaran(5);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $penundaan = [];
        Queue::assertPushed(KirimSatuPesanJob::class, function ($job) use (&$penundaan) {
            $penundaan[] = $job->delay;

            return true;
        });

        $this->assertGreaterThan(1, count($penundaan));

        // Yang pertama boleh langsung; sisanya harus makin mundur.
        $this->assertNotNull($penundaan[1], 'Pesan kedua harus ditunda, bukan dilepas bersamaan.');
        $this->assertTrue(
            $penundaan[2]->greaterThan($penundaan[1]),
            'Penundaan harus bertingkat naik, bukan sama rata.',
        );
    }

    public function test_sasaran_yang_sudah_dijadwalkan_tidak_dijadwalkan_lagi(): void
    {
        // Pesan yang dijadwalkan 40 detik lagi masih berstatus "menunggu" saat
        // denyut berikutnya berjalan semenit kemudian. Tanpa penjaga, orang yang
        // sama menerima pesan yang sama berkali-kali.
        Queue::fake();
        $this->isiSasaran(50);

        $this->artisan('kampanye:jalankan')->assertSuccessful();
        $putaranPertama = Sasaran::whereNotNull('dijadwalkan_pada')->pluck('id')->all();
        $jadwalPertama = Sasaran::whereIn('id', $putaranPertama)
            ->pluck('dijadwalkan_pada', 'id')->map(fn ($t) => (string) $t)->all();

        // Denyut berikutnya semenit kemudian, seperti penjadwal sungguhan.
        $this->travel(1)->minutes();
        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $semua = Sasaran::whereNotNull('dijadwalkan_pada')->pluck('id')->all();

        // Denyut kedua menambah pesan baru, bukan berhenti total.
        $this->assertGreaterThan(count($putaranPertama), count($semua),
            'Denyut kedua harus menjadwalkan sasaran berikutnya.');

        // Dan yang sudah dijadwalkan TIDAK disentuh lagi — kalau jadwalnya
        // berubah, artinya orang yang sama dititipkan dua kali.
        foreach ($jadwalPertama as $id => $waktu) {
            $this->assertSame($waktu, (string) Sasaran::find($id)->dijadwalkan_pada,
                "Sasaran {$id} dijadwalkan ulang padahal titipan pertamanya belum jalan.");
        }
    }

    public function test_tidak_menjadwalkan_melewati_jam_tutup(): void
    {
        // Pesan tertunda tidak memeriksa ulang jam kerja saat gilirannya tiba,
        // jadi menitipkan yang jatuh sesudah jam tutup berarti mengirim di luar
        // jam yang diizinkan.
        Queue::fake();
        $this->travelTo(today()->setTime(13, 59, 30));
        $this->kampanye->update(['jam_mulai' => '13:00', 'jam_selesai' => '14:00']);
        $this->isiSasaran(50);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        // Sisa 30 detik, jeda 6 detik → 13:59:30, :36, :42, :48, :54. Lima.
        //
        // Dulu enam, karena detik 14:00:00 ikut terhitung. Itu keliru: penjaga
        // jam kerja sendiri memakai `lessThan($selesai)`, jadi 14:00:00 sudah DI
        // LUAR jendela. Penjadwal dan penjaga sekarang sepakat — sebelumnya
        // penjadwal menitipkan satu pesan tepat di detik tutup, dan pesan
        // tertunda tidak memeriksa ulang jam kerja saat gilirannya tiba.
        Queue::assertPushed(KirimSatuPesanJob::class, 5);
    }

    public function test_kuota_harian_kampanye_tetap_dihormati(): void
    {
        Queue::fake();
        $this->kampanye->update(['kuota_harian' => 4]);
        $this->isiSasaran(50);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        Queue::assertPushed(KirimSatuPesanJob::class, 4);
    }
}
