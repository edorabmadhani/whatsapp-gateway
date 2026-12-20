<?php

namespace Tests\Feature;

use App\Jobs\KirimSatuPesanJob;
use App\Models\Kampanye;
use App\Models\Percakapan;
use App\Models\Pesan;
use App\Models\Sasaran;
use App\Models\WaDevice;
use App\Services\Kirim\PemeriksaNomor;
use App\Services\Kirim\PemilihNomor;
use App\Services\Kirim\PenjagaKirim;
use App\Services\Mpwa\MpwaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * Pesan kampanye harus ikut masuk ke thread Inbox.
 *
 * Kalau tidak, percakapan dimulai dari balasan penerima tanpa konteks apa yang
 * sebenarnya dia balas — dan operator yang mengambil alih percakapan itu tidak
 * tahu isi tawaran yang sudah dikirim.
 */
class KirimMasukPercakapanTest extends TestCase
{
    use RefreshDatabase;

    private function siapkan(bool $berhasil = true): Sasaran
    {
        $device = WaDevice::create([
            'nama' => 'dandy-01',
            'status' => WaDevice::STATUS_CONNECTED,
            'aktif' => true,
            'kuota_harian' => 50,
        ]);

        $kampanye = Kampanye::create([
            'nama' => 'Promo',
            'pesan' => 'Halo {nama}, ada promo.',
            'jam_mulai' => '00:00',
            'jam_selesai' => '23:59',
            'jeda_min' => 5,
            'jeda_maks' => 10,
            'status' => Kampanye::STATUS_BERJALAN,
        ]);
        $kampanye->devices()->sync([$device->id]);

        $palsu = Mockery::mock(MpwaClient::class);
        $palsu->shouldReceive('kirimTeks')->andReturn([
            'ok' => $berhasil,
            'pesan' => $berhasil ? 'ok' : 'gerbang menolak',
            'mentah' => [],
        ]);

        // Saat kirim gagal, mesin kirim memeriksa dulu apakah salahnya di nomor
        // PENGIRIM atau di tujuan. Di sini nomor pengirimnya sengaja dibuat
        // terbukti sehat, supaya yang diuji tetap perilaku "gagal biasa".
        $palsu->shouldReceive('infoDevice')->andReturn([
            'ok' => true, 'status' => 'Connected', 'webhook' => null, 'mentah' => [],
        ]);
        $palsu->shouldReceive('cekNomor')->andReturn(true);

        $this->app->instance(MpwaClient::class, $palsu);

        return Sasaran::create([
            'kampanye_id' => $kampanye->id,
            'nama' => 'Budi',
            'nomor' => '628123456789',
            'status' => Sasaran::STATUS_MENUNGGU,
        ]);
    }

    public function test_pesan_kampanye_muncul_di_percakapan(): void
    {
        $sasaran = $this->siapkan();

        (new KirimSatuPesanJob($sasaran->id))->handle(
            app(MpwaClient::class),
            app(PemilihNomor::class),
            app(PenjagaKirim::class),
            app(PemeriksaNomor::class),
        );

        $percakapan = Percakapan::where('nomor', '628123456789')->first();

        $this->assertNotNull($percakapan, 'Percakapan harus dibuat saat pesan kampanye terkirim');

        $pesan = $percakapan->pesan()->first();
        $this->assertSame(Pesan::KELUAR, $pesan->arah);
        $this->assertSame('Halo Budi, ada promo.', $pesan->isi);
        $this->assertSame(Pesan::SUMBER_KAMPANYE, $pesan->sumber);
    }

    public function test_percakapan_tertaut_ke_kampanyenya(): void
    {
        $sasaran = $this->siapkan();

        (new KirimSatuPesanJob($sasaran->id))->handle(
            app(MpwaClient::class),
            app(PemilihNomor::class),
            app(PenjagaKirim::class),
            app(PemeriksaNomor::class),
        );

        $this->assertSame(
            $sasaran->kampanye_id,
            Percakapan::where('nomor', '628123456789')->first()->kampanye_id,
        );
    }

    public function test_pesan_kampanye_tidak_menaikkan_hitungan_belum_dibaca(): void
    {
        // Yang keluar dari kita bukan sesuatu yang perlu dibaca.
        $sasaran = $this->siapkan();

        (new KirimSatuPesanJob($sasaran->id))->handle(
            app(MpwaClient::class),
            app(PemilihNomor::class),
            app(PenjagaKirim::class),
            app(PemeriksaNomor::class),
        );

        $this->assertSame(0, Percakapan::where('nomor', '628123456789')->first()->belum_dibaca);
    }

    public function test_kirim_gagal_tidak_mencatat_apa_pun_ke_percakapan(): void
    {
        // Thread harus mencerminkan apa yang BENAR-BENAR terkirim.
        $sasaran = $this->siapkan(berhasil: false);

        (new KirimSatuPesanJob($sasaran->id))->handle(
            app(MpwaClient::class),
            app(PemilihNomor::class),
            app(PenjagaKirim::class),
            app(PemeriksaNomor::class),
        );

        $this->assertSame(0, Percakapan::count());
        $this->assertSame(0, Pesan::count());
    }
}
