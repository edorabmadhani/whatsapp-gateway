<?php

namespace Tests\Feature;

use App\Jobs\ValidasiKontakJob;
use App\Models\DaftarKontak;
use App\Models\Kontak;
use App\Models\User;
use App\Models\WaDevice;
use App\Services\Kirim\PemeriksaNomor;
use App\Services\Mpwa\MpwaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Validasi kontak tidak boleh menyerah karena gangguan sesaat.
 *
 * DILAPORKAN 7 Agu 2026: dari 475 nomor hanya ~226 yang tercek, lalu berhenti
 * sendiri tanpa progres. Penyebabnya bukan nomornya — gerbang MPWA membatasi
 * 60 permintaan/menit untuk SELURUH endpoint, sedangkan job ini menembak 25
 * pengecekan beruntun tiap 5 detik (~90–150/menit). Jatahnya jebol, semua
 * balasan jadi error, satu putaran dianggap "tanpa kemajuan", dan seluruh
 * pekerjaan dihentikan padahal baru separuh jalan.
 */
class ValidasiKontakTahanGangguanTest extends TestCase
{
    use RefreshDatabase;

    private DaftarKontak $daftar;

    protected function setUp(): void
    {
        parent::setUp();

        WaDevice::create([
            'nama' => 'pengecek', 'status' => WaDevice::STATUS_CONNECTED,
            'nomor' => '628111000111',   // identitas wajib: PemeriksaNomor butuh sasaran uji
            'aktif' => true, 'kuota_harian' => 50,
        ]);

        $this->daftar = DaftarKontak::create([
            'nama' => 'DB', 'berkas_nama_asli' => 'DB.xlsx',
            'berkas_path' => 'kontak/db.xlsx', 'berkas_ukuran' => 100,
            'status_validasi' => DaftarKontak::VALIDASI_BERJALAN,
        ]);

        for ($i = 1; $i <= 40; $i++) {
            $nomor = '62812345'.str_pad((string) $i, 4, '0', STR_PAD_LEFT);

            Kontak::create([
                'daftar_kontak_id' => $this->daftar->id,
                'nomor' => $nomor,
                'nomor_asli' => $nomor,
                'status' => Kontak::STATUS_BARU,
            ]);
        }
    }

    /** Gerbang palsu; secara baku nomor pengecek TERBUKTI hidup. */
    private function gerbang(callable $atur, bool $pengecekHidup = true): void
    {
        $m = Mockery::mock(MpwaClient::class);

        if ($pengecekHidup) {
            $m->shouldReceive('infoDevice')->andReturn(
                ['ok' => true, 'status' => 'Connected', 'webhook' => null, 'kode' => 200, 'mentah' => []]
            );
            $m->shouldReceive('cekNomorRinci')->andReturn(['ada' => true, 'kode' => 200]);
        }

        $atur($m);
        $this->app->instance(MpwaClient::class, $m);
    }

    public function test_satu_putaran_gagal_tidak_menghentikan_seluruh_validasi(): void
    {
        Queue::fake();

        // Gerbang menolak semuanya — persis yang terjadi saat jatah laju jebol.
        $this->gerbang(fn (MockInterface $m) => $m->shouldReceive('cekNomor')->andReturn(null));

        (new ValidasiKontakJob($this->daftar->id))->handle(app(MpwaClient::class), app(PemeriksaNomor::class));

        Queue::assertPushed(ValidasiKontakJob::class);

        $this->assertSame(DaftarKontak::VALIDASI_BERJALAN, $this->daftar->fresh()->status_validasi,
            'Gangguan sesaat tidak boleh menghentikan validasi yang baru separuh jalan.');
    }

    public function test_menyerah_hanya_setelah_beberapa_putaran_beruntun_gagal(): void
    {
        Queue::fake();
        config(['whatsapp.validasi.maks_putaran_kosong' => 3]);

        $this->gerbang(fn (MockInterface $m) => $m->shouldReceive('cekNomor')->andReturn(null));

        // Putaran ketiga beruntun: barulah menyerah.
        (new ValidasiKontakJob($this->daftar->id, 2))->handle(app(MpwaClient::class), app(PemeriksaNomor::class));

        Queue::assertNotPushed(ValidasiKontakJob::class);
        $this->assertSame(DaftarKontak::VALIDASI_BELUM, $this->daftar->fresh()->status_validasi);
    }

    public function test_hitungan_gagal_direset_begitu_ada_kemajuan(): void
    {
        // Kalau tidak direset, gangguan yang tersebar sepanjang pekerjaan akan
        // menumpuk dan menghentikannya walau sebenarnya terus maju.
        Queue::fake();

        $this->gerbang(fn (MockInterface $m) => $m->shouldReceive('cekNomor')->andReturn(true));

        (new ValidasiKontakJob($this->daftar->id, 4))->handle(app(MpwaClient::class), app(PemeriksaNomor::class));

        Queue::assertPushed(ValidasiKontakJob::class, fn ($job) => (new \ReflectionClass($job))
            ->getProperty('putaranKosong')->getValue($job) === 0);
    }

    public function test_laju_pengecekan_di_bawah_jatah_gerbang(): void
    {
        // Gerbang: 60 permintaan/menit untuk SEMUA endpoint. Pengecekan harus
        // menyisakan jatah untuk pengiriman kampanye yang sedang berjalan.
        $batch = (int) config('whatsapp.validasi.ukuran_batch');
        $jeda = (int) config('whatsapp.validasi.jeda_detik');

        $perMenit = $batch * (60 / $jeda);

        $this->assertLessThanOrEqual(30, $perMenit,
            "Laju {$perMenit}/menit terlalu dekat dengan plafon gerbang 60/menit.");
    }

    public function test_pakai_tanpa_dicek_membuat_nomor_siap_kirim(): void
    {
        $this->actingAs(User::factory()->pemilik()->create())
            ->post("/kontak/{$this->daftar->id}/tanpa-cek")
            ->assertSessionHas('success');

        $this->assertSame(40, $this->daftar->kontak()->siapKirim()->count());
        $this->assertSame(0, $this->daftar->kontak()->where('status', Kontak::STATUS_BARU)->count());
    }

    public function test_tanpa_dicek_tidak_menyentuh_nomor_yang_terbukti_tidak_aktif(): void
    {
        // "Belum tahu" berbeda dari "sudah tahu dan jawabannya tidak".
        $mati = $this->daftar->kontak()->first();
        $mati->update(['status' => Kontak::STATUS_TIDAK_VALID]);

        $this->actingAs(User::factory()->pemilik()->create())
            ->post("/kontak/{$this->daftar->id}/tanpa-cek");

        $this->assertSame(Kontak::STATUS_TIDAK_VALID, $mati->fresh()->status);
        $this->assertSame(39, $this->daftar->kontak()->siapKirim()->count());
    }

    public function test_tanpa_cek_bukan_disamakan_dengan_valid(): void
    {
        // Kalau keduanya digabung, tidak ada lagi cara membedakan daftar yang
        // benar-benar diperiksa dari yang dikirim apa adanya.
        $this->actingAs(User::factory()->pemilik()->create())
            ->post("/kontak/{$this->daftar->id}/tanpa-cek");

        $this->assertSame(0, $this->daftar->kontak()->where('status', Kontak::STATUS_VALID)->count());
        $this->assertSame(40, $this->daftar->kontak()->where('status', Kontak::STATUS_TANPA_CEK)->count());
    }

    /**
     * BUG (audit 8 Agu 2026, keparahan tinggi): kontak sah divonis TIDAK_VALID
     * PERMANEN tanpa membuktikan sesi pengecek hidup.
     *
     * `$device` dipilih hanya dari status database — dan status itu terbukti
     * bisa berbohong. Kalau sesi pengecek sebenarnya mati, `cekNomor` menjawab
     * `false` untuk nomor yang SEBENARNYA ADA, lalu kontak itu terbuang dari
     * semua kampanye tanpa bisa dicoba lagi. Kelas kesalahan yang sama sudah
     * ditutup di jalur kirim; di jalur validasi sempat tertinggal.
     */
    public function test_tidak_memvonis_apa_pun_saat_pengecek_tak_terbukti_hidup(): void
    {
        Queue::fake();

        // Gerbang bilang device Disconnect (pengecek tak terbukti), dan
        // check-number menjawab "tidak ada" untuk SEMUA nomor.
        $this->gerbang(function (MockInterface $m) {
            $m->shouldReceive('infoDevice')->andReturn(
                ['ok' => true, 'status' => 'Disconnect', 'webhook' => null, 'kode' => 200, 'mentah' => []]
            );
            $m->shouldReceive('cekNomor')->andReturn(false);
        }, pengecekHidup: false);

        (new ValidasiKontakJob($this->daftar->id))->handle(app(MpwaClient::class), app(PemeriksaNomor::class));

        $this->assertSame(0, $this->daftar->kontak()->where('status', Kontak::STATUS_TIDAK_VALID)->count(),
            'Tidak boleh ada kontak divonis tidak valid saat pengecek tak terbukti hidup.');
        $this->assertSame(40, $this->daftar->kontak()->where('status', Kontak::STATUS_BARU)->count());
        Queue::assertPushed(ValidasiKontakJob::class);
    }

    public function test_tetap_memvonis_normal_saat_pengecek_terbukti_hidup(): void
    {
        // Pengaman terhadap perbaikan ini sendiri: jangan sampai validasi jadi
        // lumpuh total.
        Queue::fake();

        $this->gerbang(function (MockInterface $m) {
            $m->shouldReceive('cekNomor')->andReturn(false);
        });

        (new ValidasiKontakJob($this->daftar->id))->handle(app(MpwaClient::class), app(PemeriksaNomor::class));

        $this->assertGreaterThan(0, $this->daftar->kontak()->where('status', Kontak::STATUS_TIDAK_VALID)->count());
    }
}
