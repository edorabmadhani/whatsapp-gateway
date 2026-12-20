<?php

namespace Tests\Feature;

use App\Models\Kampanye;
use App\Models\Pengaturan;
use App\Models\Sasaran;
use App\Models\WaDevice;
use App\Models\WaSendLog;
use App\Services\Kirim\PemilihNomor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ZzScratchCadanganTest extends TestCase
{
    use RefreshDatabase;

    private function buatKampanye(): Kampanye
    {
        return Kampanye::create([
            'nama' => 'Promo', 'pesan' => 'Halo {nama}',
            'jam_mulai' => '00:00', 'jam_selesai' => '23:59',
            'jeda_min' => 5, 'jeda_maks' => 5,
            'status' => Kampanye::STATUS_BERJALAN, 'kuota_harian' => 0,
        ]);
    }

    private function log(WaDevice $d, int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            WaSendLog::create([
                'wa_device_id' => $d->id, 'tujuan' => '62899'.$i,
                'status' => WaSendLog::STATUS_SENT, 'dikirim_at' => now(),
            ]);
        }
        $d->update(['terakhir_kirim_at' => now()]);
    }

    public function test_skenario_temuan(): void
    {
        $this->freezeTime();
        Pengaturan::simpanBanyak([
            Pengaturan::MODE_KIRIM => Pengaturan::MODE_BERGILIRAN,
            Pengaturan::JATAH_GILIRAN => 20,
        ]);

        $k = $this->buatKampanye();

        $d = [];
        for ($i = 1; $i <= 3; $i++) {
            $d[$i] = WaDevice::create([
                'nama' => "dandy-{$i}", 'status' => WaDevice::STATUS_CONNECTED,
                'nomor' => '6281100000'.$i, 'aktif' => true, 'kuota_harian' => 50,
            ]);
        }
        $k->devices()->sync(collect($d)->pluck('id')->all());

        // dandy-1 sudah selesai gilirannya (20/20), jadwalnya sudah lewat
        $this->log($d[1], 20);
        $d[1]->update(['kirim_berikutnya_pada' => now()->subMinutes(5)]);

        // dandy-2 baru 5 pesan lalu terputus
        $this->log($d[2], 5);
        $d[2]->update(['status' => WaDevice::STATUS_DISCONNECTED, 'kirim_berikutnya_pada' => now()->addSeconds(5)]);

        // dandy-3 masih segar (kirim_berikutnya_pada null)

        $pilih = app(PemilihNomor::class)->pilih($k->fresh());

        dump('pilih() => '.($pilih?->nama ?? 'NULL'));

        // Berapa banyak job cadangan yang bisa ada? cek jumlah in-flight utk dandy-2
        $this->assertTrue(true);
    }

    public function test_berapa_slot_in_flight_per_tik(): void
    {
        $this->freezeTime();
        Queue::fake();
        Pengaturan::simpanBanyak([
            Pengaturan::MODE_KIRIM => Pengaturan::MODE_BERGILIRAN,
            Pengaturan::JATAH_GILIRAN => 20,
        ]);

        $k = $this->buatKampanye();
        $d = [];
        for ($i = 1; $i <= 3; $i++) {
            $d[$i] = WaDevice::create([
                'nama' => "dandy-{$i}", 'status' => WaDevice::STATUS_CONNECTED,
                'nomor' => '6281100000'.$i, 'aktif' => true, 'kuota_harian' => 50,
            ]);
        }
        $k->devices()->sync(collect($d)->pluck('id')->all());

        for ($i = 1; $i <= 200; $i++) {
            Sasaran::create([
                'kampanye_id' => $k->id, 'nama' => "Orang {$i}",
                'nomor' => '628990000'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'status' => Sasaran::STATUS_MENUNGGU,
            ]);
        }

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $bagi = Sasaran::whereNotNull('wa_device_id')->get()->countBy('wa_device_id');
        dump('pembagian tik-1: '.json_encode($bagi->all()));

        // simulasikan nomor bertugas terputus SESUDAH job dititipkan
        $bertugasId = (int) $bagi->keys()->first();
        WaDevice::find($bertugasId)->update(['status' => WaDevice::STATUS_DISCONNECTED]);

        // apa yang dipilih cadangan sekarang?
        $pilih = app(PemilihNomor::class)->pilih($k->fresh());
        dump('cadangan setelah bertugas tumbang => '.($pilih?->nama ?? 'NULL'));

        $this->assertTrue(true);
    }
}
