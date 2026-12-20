<?php

namespace Tests\Feature;

use App\Models\Kampanye;
use App\Models\Pengaturan;
use App\Models\Sasaran;
use App\Models\WaDevice;
use App\Models\WaSendLog;
use App\Services\Kirim\KeputusanKirim;
use App\Services\Kirim\PemilihNomor;
use App\Services\Kirim\PenjagaKirim;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MesinKirimTest extends TestCase
{
    use RefreshDatabase;

    private function device(string $nama, int $kuota = 50, string $status = WaDevice::STATUS_CONNECTED): WaDevice
    {
        return WaDevice::create([
            'nama' => $nama,
            'status' => $status,
            'aktif' => true,
            'kuota_harian' => $kuota,
        ]);
    }

    private function kampanye(array $ubah = []): Kampanye
    {
        return Kampanye::create(array_merge([
            'nama' => 'Uji',
            'pesan' => 'Halo {nama}',
            'jam_mulai' => '00:00',
            'jam_selesai' => '23:59',
            'jeda_min' => 45,
            'jeda_maks' => 120,
            'kuota_harian' => 0,
            'status' => Kampanye::STATUS_BERJALAN,
        ], $ubah));
    }

    private function catatKirim(WaDevice $device, string $tujuan = '628000000000'): void
    {
        WaSendLog::create([
            'wa_device_id' => $device->id,
            'tujuan' => $tujuan,
            'status' => WaSendLog::STATUS_SENT,
            'dikirim_at' => now(),
        ]);
    }

    // ---- PemilihNomor -----------------------------------------------------

    public function test_memilih_nomor_yang_paling_sedikit_mengirim_hari_ini(): void
    {
        // Aturan "paling sedikit" ini khas mode SERENTAK. Di mode bergiliran
        // urutannya sengaja dibalik — lihat KirimBergiliranTest.
        Pengaturan::simpanBanyak([Pengaturan::MODE_KIRIM => Pengaturan::MODE_SERENTAK]);

        $sibuk = $this->device('sibuk');
        $santai = $this->device('santai');

        $this->catatKirim($sibuk, '628111111111');
        $this->catatKirim($sibuk, '628222222222');

        $terpilih = app(PemilihNomor::class)->pilih($this->kampanye());

        $this->assertSame($santai->id, $terpilih?->id);
    }

    public function test_melewati_nomor_yang_kuotanya_habis(): void
    {
        $penuh = $this->device('penuh', kuota: 1);
        $kosong = $this->device('kosong', kuota: 50);

        $this->catatKirim($penuh, '628111111111');

        $terpilih = app(PemilihNomor::class)->pilih($this->kampanye());

        $this->assertSame($kosong->id, $terpilih?->id);
    }

    public function test_melewati_nomor_yang_tidak_tersambung(): void
    {
        $this->device('putus', status: WaDevice::STATUS_DISCONNECTED);
        $hidup = $this->device('hidup');

        $terpilih = app(PemilihNomor::class)->pilih($this->kampanye());

        $this->assertSame($hidup->id, $terpilih?->id);
    }

    public function test_hanya_memakai_nomor_di_kolam_kampanye(): void
    {
        $dipilih = $this->device('dipilih');
        $this->device('di-luar-kolam');

        $kampanye = $this->kampanye();
        $kampanye->devices()->sync([$dipilih->id]);

        $terpilih = app(PemilihNomor::class)->pilih($kampanye);

        $this->assertSame($dipilih->id, $terpilih?->id);
    }

    public function test_mengembalikan_null_kalau_semua_nomor_habis_kuota(): void
    {
        $d = $this->device('satu', kuota: 1);
        $this->catatKirim($d, '628111111111');

        $this->assertNull(app(PemilihNomor::class)->pilih($this->kampanye()));
    }

    // ---- PenjagaKirim -----------------------------------------------------

    public function test_menahan_di_luar_jam_kerja(): void
    {
        $this->device('a');
        $kampanye = $this->kampanye(['jam_mulai' => '09:00', 'jam_selesai' => '17:00']);

        $keputusan = app(PenjagaKirim::class)->periksa($kampanye, now()->setTime(22, 0));

        $this->assertFalse($keputusan->boleh);
        $this->assertSame(KeputusanKirim::DI_LUAR_JAM, $keputusan->alasan);
    }

    public function test_mengizinkan_di_dalam_jam_kerja(): void
    {
        $this->device('a');
        $kampanye = $this->kampanye(['jam_mulai' => '09:00', 'jam_selesai' => '17:00']);

        $keputusan = app(PenjagaKirim::class)->periksa($kampanye, now()->setTime(10, 0));

        $this->assertTrue($keputusan->boleh);
    }

    /**
     * Jeda TIDAK lagi ditahan di tingkat kampanye.
     *
     * Sejak tiap nomor berjalan sendiri-sendiri, jedanya disimpan per NOMOR dan
     * ditegakkan penjadwal saat membagi antrean. Kalau gerbang kampanye ikut
     * menahan, seluruh nomor kembali antre di satu jalur — persis keadaan yang
     * ditinggalkan (lihat KirimParalelPerNomorTest).
     */
    public function test_jeda_tidak_lagi_menahan_di_tingkat_kampanye(): void
    {
        $this->device('a');
        $kampanye = $this->kampanye(['kirim_berikutnya_pada' => now()->addMinute()]);

        $keputusan = app(PenjagaKirim::class)->periksa($kampanye);

        $this->assertTrue($keputusan->boleh,
            'Jeda per nomor tidak boleh menahan seluruh kampanye.');
    }

    public function test_menahan_saat_kuota_kampanye_habis(): void
    {
        $this->device('a');
        $kampanye = $this->kampanye(['kuota_harian' => 1]);

        Sasaran::create([
            'kampanye_id' => $kampanye->id,
            'nomor' => '628111111111',
            'status' => Sasaran::STATUS_TERKIRIM,
            'dikirim_pada' => now(),
        ]);

        $keputusan = app(PenjagaKirim::class)->periksa($kampanye);

        $this->assertFalse($keputusan->boleh);
        $this->assertSame(KeputusanKirim::KUOTA_KAMPANYE_HABIS, $keputusan->alasan);
    }

    public function test_menahan_saat_tidak_ada_nomor_bersisa(): void
    {
        $d = $this->device('satu', kuota: 1);
        $this->catatKirim($d, '628111111111');

        $keputusan = app(PenjagaKirim::class)->periksa($this->kampanye());

        $this->assertFalse($keputusan->boleh);
        $this->assertSame(KeputusanKirim::TIDAK_ADA_NOMOR, $keputusan->alasan);
    }

    public function test_menahan_sebelum_jadwal_mulai(): void
    {
        $this->device('a');
        $kampanye = $this->kampanye(['mulai_pada' => now()->addHour()]);

        $keputusan = app(PenjagaKirim::class)->periksa($kampanye);

        $this->assertFalse($keputusan->boleh);
        $this->assertSame(KeputusanKirim::BELUM_MULAI, $keputusan->alasan);
    }

    public function test_satu_nomor_tujuan_hanya_sekali_sehari_lintas_kampanye(): void
    {
        $d = $this->device('a');
        $penjaga = app(PenjagaKirim::class);

        $this->assertTrue($penjaga->bolehKirimKe('628999999999'));

        $this->catatKirim($d, '628999999999');

        $this->assertFalse($penjaga->bolehKirimKe('628999999999'));
    }

    public function test_jeda_berikutnya_berada_di_rentang_yang_diminta(): void
    {
        $kampanye = $this->kampanye(['jeda_min' => 30, 'jeda_maks' => 60]);
        $penjaga = app(PenjagaKirim::class);

        for ($i = 0; $i < 30; $i++) {
            $jeda = $penjaga->jedaBerikutnya($kampanye);
            $this->assertGreaterThanOrEqual(30, $jeda);
            $this->assertLessThanOrEqual(60, $jeda);
        }
    }
}
