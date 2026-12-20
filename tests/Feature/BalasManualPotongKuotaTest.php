<?php

namespace Tests\Feature;

use App\Models\Percakapan;
use App\Models\User;
use App\Models\WaDevice;
use App\Models\WaSendLog;
use App\Services\Mpwa\MpwaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Balasan manual dari Inbox harus memotong kuota nomor.
 *
 * `wa_send_logs` adalah SATU-SATUNYA sumber kebenaran kuota harian dan
 * pemanasan — `WaDevice::terpakaiHariIni()` menghitung dari sana, bukan dari
 * kolom penghitung. Aturan itu dikunci di dokumen keputusan bagian 5.
 *
 * Sebelum diperbaiki, membalas dari Inbox mengirim pesan sungguhan lewat nomor
 * yang sama dengan kampanye TANPA mencatat satu baris pun. Seluruh pengaman
 * anti-ban jadi buta terhadapnya: nomor yang sudah membalas 30 chat manual
 * tetap dianggap belum mengirim apa-apa, lalu kampanye menambahkan jatah
 * penuhnya di atas itu.
 */
class BalasManualPotongKuotaTest extends TestCase
{
    use RefreshDatabase;

    private function siapkan(): array
    {
        $device = WaDevice::create([
            'nama' => 'dandy-01',
            'nomor' => '628111111111',
            'status' => WaDevice::STATUS_CONNECTED,
            'aktif' => true,
            'kuota_harian' => 50,
        ]);

        $percakapan = Percakapan::create([
            'wa_device_id' => $device->id,
            'nomor' => '628123456789',
            'nama' => 'Kontak Uji',
            'belum_dibaca' => 0,
            'pesan_terakhir_pada' => now(),
        ]);

        return [$device, $percakapan];
    }

    private function gerbang(bool $berhasil): void
    {
        $this->app->instance(MpwaClient::class, Mockery::mock(
            MpwaClient::class,
            function (MockInterface $m) use ($berhasil) {
                $m->shouldReceive('kirimTeks')->andReturn([
                    'ok' => $berhasil,
                    'pesan' => $berhasil ? null : 'gerbang menolak',
                    'mentah' => [],
                ]);
            }
        ));
    }

    public function test_balasan_manual_tercatat_di_wa_send_logs(): void
    {
        [$device, $percakapan] = $this->siapkan();
        $this->gerbang(berhasil: true);

        $this->assertSame(0, $device->terpakaiHariIni(now()));

        $this->actingAs(User::factory()->pemilik()->create())
            ->post("/inbox/{$percakapan->id}/balas", ['isi' => 'halo'])
            ->assertRedirect();

        $log = WaSendLog::where('wa_device_id', $device->id)->sole();
        $this->assertSame(1, WaSendLog::where('wa_device_id', $device->id)->count());

        // Isi dan asal ikut tercatat. Tanpa `asal`, tidak ada cara memisahkan
        // kiriman manual dari kiriman kampanye saat mendiagnosis kegagalan —
        // dan sesudah cutover tidak ada lagi message_histories milik MPWA yang
        // menyimpan pembedaan itu.
        $this->assertSame('halo', $log->isi);
        $this->assertSame(WaSendLog::ASAL_INBOX, $log->asal);
        $this->assertSame(1, $device->fresh()->terpakaiHariIni(now()),
            'balasan manual WAJIB terhitung oleh pengaman anti-ban');
    }

    public function test_kirim_gagal_tidak_memotong_kuota(): void
    {
        // Pagar terhadap arah sebaliknya: yang dicatat hanya yang benar-benar
        // terkirim. Mencatat kegagalan akan memakan jatah harian nomor tanpa
        // satu pun pesan sampai ke siapa pun.
        [$device, $percakapan] = $this->siapkan();
        $this->gerbang(berhasil: false);

        $this->actingAs(User::factory()->pemilik()->create())
            ->post("/inbox/{$percakapan->id}/balas", ['isi' => 'halo'])
            ->assertRedirect();

        $this->assertSame(0, WaSendLog::where('wa_device_id', $device->id)->count());
    }
}
