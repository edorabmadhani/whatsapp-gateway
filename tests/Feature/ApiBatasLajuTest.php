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
 * Batas laju API dihitung per PEMILIK KUNCI, bukan per IP.
 *
 * Bedanya bukan soal rapi-rapian. Aplikasi ini memakai `trustProxies(at: '*')`
 * supaya OAuth Google bekerja di belakang Cloudflare — konsekuensinya
 * `$request->ip()` diambil dari header `X-Forwarded-For` yang DIKIRIM PEMANGGIL
 * SENDIRI. Kalau embernya dikunci ke IP, satu pemegang kunci cukup mengacak satu
 * header untuk mengirim tanpa batas sama sekali.
 *
 * Arah sebaliknya sama buruknya: sepuluh pelanggan di balik satu NAT berbagi
 * satu jatah, dan kalau throttle berjalan SEBELUM pemeriksaan kunci, penyerang
 * tanpa kunci pun bisa menghabiskan jatah itu dengan permintaan sampah sampai
 * klien yang sah menerima 429.
 *
 * Urutan middlewarenya sendiri ditegakkan di bootstrap/app.php lewat
 * `$middleware->priority([...])`: tanpa itu Laravel menaruh ThrottleRequests
 * lebih dulu (ia ada di daftar prioritas bawaan, CekApiKey tidak), sehingga
 * `$request->user()` masih null saat limiter menghitung embernya dan `by()`
 * diam-diam jatuh ke IP.
 */
class ApiBatasLajuTest extends TestCase
{
    use RefreshDatabase;

    /** Batas endpoint kirim, sesuai AppServiceProvider::daftarkanBatasLaju(). */
    private const BATAS_KIRIM = 30;

    protected function setUp(): void
    {
        parent::setUp();

        if (! Route::has('api.kirim.teks')) {
            $this->markTestSkipped('routes/api.php belum terpasang di bootstrap/app.php.');
        }

        WaDevice::create([
            'nama' => 'dandy-01',
            'nomor' => '628111111111',
            'status' => WaDevice::STATUS_CONNECTED,
            'aktif' => true,
            'kuota_harian' => 0, // tanpa batas harian: yang diuji laju, bukan kuota
        ]);

        // Rem jeda per nomor dimatikan: yang diuji di kelas ini adalah BATAS
        // LAJU pemegang kunci, bukan jeda antar-kirim satu nomor. Dengan jeda
        // bawaan menyala, kiriman kedua kena 429 dari rem yang berbeda dan tes
        // ini akan lulus atau gagal karena alasan yang salah. Remnya sendiri
        // diuji di ApiHormatiJedaKirimTest.
        Pengaturan::simpanBanyak([Pengaturan::JEDA_API => 0]);

        $this->app->instance(MpwaClient::class, Mockery::mock(
            MpwaClient::class,
            fn (MockInterface $m) => $m->shouldReceive('kirimTeks')
                ->andReturn(['ok' => true, 'pesan' => null, 'mentah' => []])
        ));
    }

    private function berkunci(): string
    {
        $kunci = CekApiKey::AWALAN.Str::random(48);

        User::factory()->pemilik()->create(['api_key' => CekApiKey::sidik($kunci)]);

        return $kunci;
    }

    private function kirim(string $kunci, string $ipPalsu): TestResponse
    {
        return $this->withHeaders([
            'X-Api-Key' => $kunci,
            'X-Forwarded-For' => $ipPalsu,
        ])->postJson('/api/kirim/teks', [
            'pengirim' => 'dandy-01',
            'tujuan' => '628123456789',
            'pesan' => 'halo',
        ]);
    }

    public function test_mengganti_ip_tidak_mereset_jatah_pemilik_kunci(): void
    {
        $kunci = $this->berkunci();

        // Setiap permintaan datang dari "IP" yang berbeda. Kalau embernya per IP,
        // seluruhnya lolos dan tes ini tidak pernah melihat satu pun 429.
        for ($i = 1; $i <= self::BATAS_KIRIM; $i++) {
            $this->kirim($kunci, "9.9.9.{$i}")->assertSuccessful();
        }

        $this->kirim($kunci, '9.9.9.200')->assertStatus(429);
    }

    public function test_pemegang_kunci_lain_tidak_ikut_kena_dari_ip_yang_sama(): void
    {
        // Arah sebaliknya: dua pelanggan di balik satu IP (NAT/egress bersama)
        // tidak boleh saling menghabiskan jatah.
        $habis = $this->berkunci();
        $segar = $this->berkunci();

        for ($i = 0; $i < self::BATAS_KIRIM; $i++) {
            $this->kirim($habis, '203.0.113.7')->assertSuccessful();
        }

        $this->kirim($habis, '203.0.113.7')->assertStatus(429);
        $this->kirim($segar, '203.0.113.7')->assertSuccessful();
    }

    public function test_permintaan_tanpa_kunci_tidak_menghabiskan_jatah_siapa_pun(): void
    {
        // Penjagaannya harus berjalan LEBIH DULU: permintaan tanpa kunci ditolak
        // 401 dan tidak boleh menyentuh ember milik siapa pun.
        for ($i = 0; $i < self::BATAS_KIRIM + 5; $i++) {
            $this->withHeaders(['X-Forwarded-For' => '198.51.100.4'])
                ->postJson('/api/kirim/teks', [
                    'pengirim' => 'dandy-01',
                    'tujuan' => '628123456789',
                    'pesan' => 'halo',
                ])->assertStatus(401);
        }

        $this->kirim($this->berkunci(), '198.51.100.4')->assertSuccessful();
    }
}
