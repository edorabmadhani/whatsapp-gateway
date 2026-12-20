<?php

namespace Tests\Feature;

use App\Models\Kampanye;
use App\Models\Pengaturan;
use App\Models\Sasaran;
use App\Models\WaDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ZzProbeFasaTunggalTest extends TestCase
{
    use RefreshDatabase;

    private function buat(int $putaran, int $jedaMin, int $jedaMaks, string $mode): array
    {
        Pengaturan::simpanBanyak([Pengaturan::MODE_KIRIM => $mode]);

        $kampanye = Kampanye::create([
            'nama' => "Promo {$putaran}", 'pesan' => 'Halo {nama}',
            'jam_mulai' => '00:00', 'jam_selesai' => '23:59',
            'jeda_min' => $jedaMin, 'jeda_maks' => $jedaMaks,
            'status' => Kampanye::STATUS_BERJALAN, 'kuota_harian' => 0,
        ]);

        $ids = [];
        for ($i = 1; $i <= 8; $i++) {
            $ids[] = WaDevice::create([
                'nama' => "dandy-{$putaran}-{$i}", 'status' => WaDevice::STATUS_CONNECTED,
                'nomor' => '628'.str_pad((string) ($putaran * 100 + $i), 10, '0', STR_PAD_LEFT),
                'aktif' => true, 'kuota_harian' => 500,
            ])->id;
        }
        $kampanye->devices()->sync($ids);

        for ($i = 1; $i <= 50; $i++) {
            Sasaran::create([
                'kampanye_id' => $kampanye->id,
                'nama' => "Orang {$i}",
                'nomor' => '6289'.str_pad((string) ($kampanye->id * 10000 + $i), 9, '0', STR_PAD_LEFT),
                'status' => Sasaran::STATUS_MENUNGGU,
            ]);
        }

        return [$kampanye, $ids];
    }

    /** Berapa detik sesudah "tekan Jalankan" pesan pertama benar-benar berangkat. */
    public function test_probe_kapan_pesan_pertama_berangkat(): void
    {
        Queue::fake();
        $this->freezeTime();

        foreach ([[45, 120, 'bergiliran'], [45, 120, 'serentak'], [600, 3600, 'bergiliran']] as [$min, $maks, $mode]) {
            $tundaan = [];
            $devicePertama = [];

            for ($putaran = 1; $putaran <= 20; $putaran++) {
                $mulai = now()->copy();
                [$kampanye, $ids] = $this->buat($putaran + ($mode === 'serentak' ? 1000 : 0) + ($maks === 3600 ? 5000 : 0), $min, $maks, $mode);

                $pertama = null;
                $dipakai = [];

                // Simulasikan cron tiap menit selama 70 menit.
                for ($tik = 0; $tik < 70; $tik++) {
                    $this->artisan('kampanye:jalankan', ['--kampanye' => $kampanye->id])->assertSuccessful();

                    $s = Sasaran::where('kampanye_id', $kampanye->id)
                        ->whereNotNull('dijadwalkan_pada')
                        ->orderBy('dijadwalkan_pada')
                        ->first();

                    if ($s !== null) {
                        $pertama = (int) $mulai->diffInSeconds($s->dijadwalkan_pada, false);
                        $dipakai[] = $s->wa_device_id;
                        break;
                    }

                    $this->travel(1)->minutes();
                }

                $tundaan[] = $pertama ?? -1;
                $devicePertama[] = count(array_unique($dipakai));

                $kampanye->update(['status' => Kampanye::STATUS_SELESAI]);
                $this->travel(2)->minutes();
            }

            sort($tundaan);
            fwrite(STDERR, "\n[{$mode} jeda {$min}-{$maks}] tundaan pesan PERTAMA (detik), 20 percobaan:\n");
            fwrite(STDERR, implode(', ', $tundaan)."\n");
        }

        $this->assertTrue(true);
    }

    /** Apakah tik ke-2 memilih nomor yang SAMA (fasa menetap) atau mengundi lagi? */
    public function test_probe_nomor_tidak_lompat_saat_tik_pertama_kosong(): void
    {
        Queue::fake();
        $this->freezeTime();

        $lompat = 0;

        for ($putaran = 1; $putaran <= 20; $putaran++) {
            [$kampanye, $ids] = $this->buat($putaran, 45, 120, 'bergiliran');

            $this->artisan('kampanye:jalankan', ['--kampanye' => $kampanye->id])->assertSuccessful();

            $berfasa = WaDevice::whereIn('id', $ids)->whereNotNull('kirim_berikutnya_pada')->pluck('id')->all();

            $this->travel(1)->minutes();
            $this->artisan('kampanye:jalankan', ['--kampanye' => $kampanye->id])->assertSuccessful();

            $berfasa2 = WaDevice::whereIn('id', $ids)->whereNotNull('kirim_berikutnya_pada')->pluck('id')->all();

            if (count($berfasa2) > count($berfasa)) {
                $lompat++;
            }

            $kampanye->update(['status' => Kampanye::STATUS_SELESAI]);
            $this->travel(2)->minutes();
        }

        fwrite(STDERR, "\nNomor bertambah berfasa di tik ke-2 (indikasi undian ulang): {$lompat} dari 20\n");
        $this->assertTrue(true);
    }
}
