<?php

namespace Tests\Feature;

use App\Http\Middleware\CekApiKey;
use App\Models\Pengaturan;
use App\Models\User;
use App\Models\WaDevice;
use App\Services\Mpwa\MpwaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * API harus tunduk pada rem laju per nomor, bukan cuma pada kuota harian.
 *
 * Kuota membatasi VOLUME sehari. `wa_devices.kirim_berikutnya_pada` membatasi
 * LAJU — dan itulah satu-satunya rem yang menahan pesan berangkat serempak.
 * Penjadwal kampanye menghormatinya di dua tempat (PemilihNomor menyaringnya,
 * JalankanKampanye memeriksanya); jalur API sempat tidak.
 *
 * Akibatnya ada dua, dan yang kedua lebih halus:
 *
 * 1. Nomor berkuota 200 bisa diperintah mengirim 200 pesan beruntun tanpa jeda.
 * 2. Karena API tidak memajukan kolom itu, penjadwal kampanye membaca nomornya
 *    "siap sekarang" tepat sesudah API mengirim, lalu menembakkan pesannya
 *    sendiri pada detik yang sama — dua jalur menumpuk jadi satu lonjakan.
 *
 * Pola itu bukan teori: komentar di JalankanKampanye mencatat 21 perangkat
 * tertaut dihapus WhatsApp dalam 38 detik pada 8 Agustus 2026, justru karena
 * keberangkatan serempak tanpa fasa.
 */
class ApiHormatiJedaKirimTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Route::has('api.kirim.teks')) {
            $this->markTestSkipped('routes/api.php belum terpasang di bootstrap/app.php.');
        }

        $this->app->instance(MpwaClient::class, Mockery::mock(
            MpwaClient::class,
            fn (MockInterface $m) => $m->shouldReceive('kirimTeks')
                ->andReturn(['ok' => true, 'pesan' => null, 'mentah' => []])
        ));
    }

    private function device(array $ubah = []): WaDevice
    {
        return WaDevice::create([
            'nama' => 'dandy-01',
            'nomor' => '628111111111',
            'status' => WaDevice::STATUS_CONNECTED,
            'aktif' => true,
            'kuota_harian' => 0, // tanpa batas harian: yang diuji laju
            ...$ubah,
        ]);
    }

    private function berkunci(): string
    {
        $kunci = CekApiKey::AWALAN.Str::random(48);

        User::factory()->pemilik()->create(['api_key' => CekApiKey::sidik($kunci)]);

        return $kunci;
    }

    private function kirim(string $kunci): TestResponse
    {
        return $this->withHeader('X-Api-Key', $kunci)
            ->postJson('/api/kirim/teks', [
                'pengirim' => 'dandy-01',
                'tujuan' => '628123456789',
                'pesan' => 'halo',
            ]);
    }

    public function test_kirim_sukses_memajukan_rem_laju_nomor(): void
    {
        $device = $this->device();

        $this->assertNull($device->kirim_berikutnya_pada);

        $this->kirim($this->berkunci())->assertSuccessful();

        $device->refresh();

        $this->assertNotNull($device->kirim_berikutnya_pada,
            'API wajib memajukan kirim_berikutnya_pada — tanpa itu penjadwal kampanye '
            .'membaca nomor ini siap dipakai pada detik yang sama.');
        $this->assertTrue($device->kirim_berikutnya_pada->isFuture());
    }

    public function test_nomor_yang_sedang_istirahat_ditolak_429_dengan_retry_after(): void
    {
        // Persis keadaan saat kampanye sedang memakai nomor ini.
        $this->device(['kirim_berikutnya_pada' => now()->addSeconds(45)]);

        $balasan = $this->kirim($this->berkunci());

        $balasan->assertStatus(429);
        $this->assertNotEmpty($balasan->headers->get('Retry-After'),
            'Pemanggil butuh tahu kapan boleh mencoba lagi.');
        $this->assertGreaterThan(0, (int) $balasan->headers->get('Retry-After'));
    }

    public function test_dua_kiriman_beruntun_tidak_bisa_menerobos(): void
    {
        $this->device();
        $kunci = $this->berkunci();

        $this->kirim($kunci)->assertSuccessful();

        // Yang kedua datang segera sesudahnya — inilah rentetan yang dicegah.
        $this->kirim($kunci)->assertStatus(429);
    }

    public function test_jeda_nol_mematikan_rem_dengan_sengaja(): void
    {
        // Pilihan yang sah untuk nomor khusus transaksional. Diuji supaya
        // setelannya benar-benar berpengaruh, bukan sekadar ada di layar.
        Pengaturan::simpanBanyak([Pengaturan::JEDA_API => 0]);

        $this->device();
        $kunci = $this->berkunci();

        $this->kirim($kunci)->assertSuccessful();
        $this->kirim($kunci)->assertSuccessful();

        $this->assertNull(WaDevice::first()->kirim_berikutnya_pada);
    }
}
