<?php

namespace Tests\Feature;

use App\Jobs\KirimSatuPesanJob;
use App\Models\DaftarKontak;
use App\Models\Kampanye;
use App\Models\Kontak;
use App\Models\Sasaran;
use App\Models\WaDevice;
use App\Models\WaSendLog;
use App\Services\Kirim\PemeriksaNomor;
use App\Services\Kirim\PemilihNomor;
use App\Services\Kirim\PenjagaKirim;
use App\Services\Mpwa\MpwaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Kampanye harus BERPINDAH nomor saat satu nomor pengirim mati di tengah jalan.
 *
 * BUG YANG DITUTUP BERKAS INI (dilaporkan 7 Agu 2026). Dulu mesin kirim menebak
 * dari teks balasan gerbang: nomor dianggap mati hanya kalau pesannya memuat
 * "check your connection", "not connected", atau "disconnect". Tebakan itu
 * meleset — gerbang hanya mengucapkan kalimat itu ketika ada exception. Sesi
 * yang mati diam-diam menempuh jalur normal dan cuma membalas:
 *
 *     handleResponse(0) → {"status": false, "msg": "Failed to send message!"}
 *
 * yang tidak cocok pola mana pun. Akibat berantainya: nomor mati tetap tertulis
 * "Tersambung", PemilihNomor terus memilihnya, setiap pesan gagal, dan setelah
 * 8 kegagalan beruntun circuit breaker MENJEDA SELURUH KAMPANYE — padahal masih
 * ada belasan nomor sehat yang siap dipakai.
 */
class PindahNomorSaatTerputusTest extends TestCase
{
    use RefreshDatabase;

    /** Pesan persis yang dikirim gerbang saat sesi mati tanpa exception. */
    private const BALASAN_GERBANG_SAAT_SESI_MATI = 'Failed to send message!';

    private Kampanye $kampanye;

    private WaDevice $mati;

    private WaDevice $sehat;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mati = WaDevice::create([
            'nama' => 'nomor-mati', 'status' => WaDevice::STATUS_CONNECTED,
            'nomor' => '628111111111', 'aktif' => true, 'kuota_harian' => 50,
        ]);

        $this->sehat = WaDevice::create([
            'nama' => 'nomor-sehat', 'status' => WaDevice::STATUS_CONNECTED,
            'nomor' => '628222222222', 'aktif' => true, 'kuota_harian' => 50,
        ]);

        $this->kampanye = Kampanye::create([
            'nama' => 'Promo', 'pesan' => 'Halo {nama}',
            'jam_mulai' => '00:00', 'jam_selesai' => '23:59',
            'jeda_min' => 5, 'jeda_maks' => 10,
            'status' => Kampanye::STATUS_BERJALAN,
        ]);
    }

    /**
     * Gerbang yang berperilaku persis seperti di lapangan: kiriman gagal dengan
     * pesan polos, dan `nomor-mati` tidak lagi diakui tersambung.
     */
    private function gerbangDenganSatuNomorMati(): void
    {
        $palsu = Mockery::mock(MpwaClient::class, function (MockInterface $m) {
            $m->shouldReceive('kirimTeks')->andReturn([
                'ok' => false,
                'pesan' => self::BALASAN_GERBANG_SAAT_SESI_MATI,
                'mentah' => [],
            ]);

            $m->shouldReceive('infoDevice')->with('nomor-mati')->andReturn([
                'ok' => true, 'status' => 'Disconnect', 'webhook' => null, 'mentah' => [],
            ]);

            $m->shouldReceive('infoDevice')->andReturn([
                'ok' => true, 'status' => 'Connected', 'webhook' => null, 'mentah' => [],
            ]);

            $m->shouldReceive('cekNomorRinci')->andReturn(['ada' => true, 'kode' => 200]);
            $m->shouldReceive('cekNomor')->andReturn(true);
        });

        $this->app->instance(MpwaClient::class, $palsu);
    }

    private function jalankan(Sasaran $sasaran): void
    {
        (new KirimSatuPesanJob($sasaran->id))->handle(
            app(MpwaClient::class),
            app(PemilihNomor::class),
            app(PenjagaKirim::class),
            app(PemeriksaNomor::class),
        );
    }

    private function sasaran(): Sasaran
    {
        return Sasaran::create([
            'kampanye_id' => $this->kampanye->id,
            'nama' => 'Budi', 'nomor' => '628123456789',
            'status' => Sasaran::STATUS_MENUNGGU,
        ]);
    }

    public function test_nomor_yang_mati_ditandai_terputus_walau_pesan_errornya_polos(): void
    {
        // Inti bug lama: pesan "Failed to send message!" tidak memuat satu pun
        // kata kunci yang dulu dicari, jadi nomornya tak pernah ditepikan.
        $this->kampanye->devices()->sync([$this->mati->id]);
        $this->gerbangDenganSatuNomorMati();

        $this->jalankan($this->sasaran());

        $this->assertSame(WaDevice::STATUS_DISCONNECTED, $this->mati->fresh()->status,
            'Nomor yang sesinya sudah mati harus ditepikan, apa pun bunyi pesan errornya.');
    }

    public function test_sasaran_tidak_kehilangan_jatah_percobaan_karena_nomor_pengirim_mati(): void
    {
        // Yang bermasalah nomor pengirimnya, bukan orang ini. Kalau jatahnya
        // ikut terbakar, tiga nomor mati beruntun sudah cukup membuat penerima
        // yang tak bersalah ditandai GAGAL permanen.
        $this->kampanye->devices()->sync([$this->mati->id]);
        $this->gerbangDenganSatuNomorMati();

        $sasaran = $this->sasaran();
        $this->jalankan($sasaran);

        $sasaran->refresh();

        $this->assertSame(0, $sasaran->percobaan);
        $this->assertSame(Sasaran::STATUS_MENUNGGU, $sasaran->status,
            'Sasaran harus tetap menunggu supaya tik berikutnya mengirimnya lewat nomor lain.');
    }

    public function test_nomor_mati_tidak_menaikkan_circuit_breaker(): void
    {
        // Kalau dinaikkan, satu nomor yang mati bisa menjeda kampanye yang
        // masih punya belasan nomor sehat — persis kebalikan dari yang mau
        // dicapai.
        $this->kampanye->devices()->sync([$this->mati->id]);
        $this->gerbangDenganSatuNomorMati();

        $this->jalankan($this->sasaran());

        $this->assertSame(0, $this->kampanye->fresh()->gagal_beruntun);
        $this->assertSame(Kampanye::STATUS_BERJALAN, $this->kampanye->fresh()->status);
    }

    /**
     * Bukti ujung-ke-ujung: percobaan pertama lewat nomor mati, percobaan kedua
     * OTOMATIS memakai nomor sehat dan berhasil.
     */
    public function test_percobaan_berikutnya_otomatis_memakai_nomor_lain(): void
    {
        $this->kampanye->devices()->sync([$this->mati->id, $this->sehat->id]);

        // Nomor mati dipastikan terpilih lebih dulu: keduanya belum pernah
        // mengirim, jadi urutannya ditentukan `terakhir_kirim_at` yang lebih tua.
        $this->mati->update(['terakhir_kirim_at' => now()->subHour()]);
        $this->sehat->update(['terakhir_kirim_at' => now()]);

        $palsu = Mockery::mock(MpwaClient::class, function (MockInterface $m) {
            // Kiriman lewat nomor mati gagal; lewat nomor sehat berhasil.
            $m->shouldReceive('kirimTeks')->with('nomor-mati', Mockery::any(), Mockery::any(), Mockery::any())
                ->andReturn(['ok' => false, 'pesan' => self::BALASAN_GERBANG_SAAT_SESI_MATI, 'mentah' => []]);
            $m->shouldReceive('kirimTeks')->with('nomor-sehat', Mockery::any(), Mockery::any(), Mockery::any())
                ->andReturn(['ok' => true, 'pesan' => 'ok', 'mentah' => []]);

            $m->shouldReceive('infoDevice')->with('nomor-mati')->andReturn([
                'ok' => true, 'status' => 'Disconnect', 'webhook' => null, 'mentah' => [],
            ]);
            $m->shouldReceive('infoDevice')->andReturn([
                'ok' => true, 'status' => 'Connected', 'webhook' => null, 'mentah' => [],
            ]);
            $m->shouldReceive('cekNomorRinci')->andReturn(['ada' => true, 'kode' => 200]);
            $m->shouldReceive('cekNomor')->andReturn(true);
        });
        $this->app->instance(MpwaClient::class, $palsu);

        $sasaran = $this->sasaran();

        $this->jalankan($sasaran);                                  // kena nomor mati
        $this->assertSame(Sasaran::STATUS_MENUNGGU, $sasaran->fresh()->status);

        $this->jalankan($sasaran->fresh());                         // tik berikutnya

        $sasaran->refresh();
        $this->assertSame(Sasaran::STATUS_TERKIRIM, $sasaran->status);
        $this->assertSame($this->sehat->id, $sasaran->wa_device_id,
            'Pesan harus berpindah ke nomor yang sehat, bukan mengulang ke nomor mati.');
    }

    public function test_kegagalan_karena_nomor_pengirim_tetap_tercatat_di_log(): void
    {
        // Tidak menghitungnya sebagai kegagalan sasaran bukan berarti
        // menyembunyikannya — kalau tidak tercatat, tidak ada jejak kenapa
        // sebuah nomor tiba-tiba ditepikan.
        $this->kampanye->devices()->sync([$this->mati->id]);
        $this->gerbangDenganSatuNomorMati();

        $this->jalankan($this->sasaran());

        $log = WaSendLog::where('wa_device_id', $this->mati->id)->first();

        $this->assertNotNull($log);
        $this->assertSame(WaSendLog::STATUS_FAILED, $log->status);
        $this->assertStringContainsString('nomor pengirim bermasalah', $log->pesan_error);
    }

    public function test_gagal_yang_bukan_salah_nomor_pengirim_tetap_dihitung_seperti_biasa(): void
    {
        // Pengaman terhadap perbaikan ini sendiri: kalau nomor pengirimnya
        // terbukti sehat, kegagalan memang milik sasaran itu dan harus tetap
        // membakar jatah percobaan serta menaikkan circuit breaker.
        $this->kampanye->devices()->sync([$this->sehat->id]);

        $palsu = Mockery::mock(MpwaClient::class, function (MockInterface $m) {
            $m->shouldReceive('kirimTeks')->andReturn([
                'ok' => false, 'pesan' => 'Nomor tujuan tidak terdaftar di WhatsApp', 'mentah' => [],
            ]);
            $m->shouldReceive('infoDevice')->andReturn([
                'ok' => true, 'status' => 'Connected', 'webhook' => null, 'mentah' => [],
            ]);
            $m->shouldReceive('cekNomorRinci')->andReturn(['ada' => true, 'kode' => 200]);
            $m->shouldReceive('cekNomor')->andReturn(true);
        });
        $this->app->instance(MpwaClient::class, $palsu);

        $sasaran = $this->sasaran();
        $this->jalankan($sasaran);

        $this->assertSame(1, $sasaran->fresh()->percobaan);
        $this->assertSame(1, $this->kampanye->fresh()->gagal_beruntun);
        $this->assertSame(WaDevice::STATUS_CONNECTED, $this->sehat->fresh()->status,
            'Nomor yang sehat tidak boleh ikut ditepikan karena satu tujuan bermasalah.');
    }

    public function test_sesi_bisu_yang_diklaim_tersambung_juga_ditepikan(): void
    {
        // Kasus paling jahat: gerbang tetap bilang "Connected" padahal sesinya
        // sudah mati. Kirim gagal DAN uji gagal — dua sinyal yang saling bebas,
        // cukup untuk menepikan nomor itu.
        $this->kampanye->devices()->sync([$this->mati->id]);

        $palsu = Mockery::mock(MpwaClient::class, function (MockInterface $m) {
            $m->shouldReceive('kirimTeks')->andReturn([
                'ok' => false, 'pesan' => self::BALASAN_GERBANG_SAAT_SESI_MATI, 'mentah' => [],
            ]);
            $m->shouldReceive('infoDevice')->andReturn([
                'ok' => true, 'status' => 'Connected', 'webhook' => null, 'mentah' => [],
            ]);
            $m->shouldReceive('cekNomorRinci')->andReturn(['ada' => null, 'kode' => 200]); // sesinya bisu
        });
        $this->app->instance(MpwaClient::class, $palsu);

        $sasaran = $this->sasaran();
        $this->jalankan($sasaran);

        $this->assertSame(WaDevice::STATUS_DISCONNECTED, $this->mati->fresh()->status);
        $this->assertSame(0, $sasaran->fresh()->percobaan);
    }

    /**
     * Diminta user 7 Agu 2026: "kalau nomor HP-nya gak valid waktu broadcast,
     * otomatis di-skip".
     *
     * Penting bukan cuma soal kenyamanan: mengulang kiriman ke nomor yang
     * memang tidak ada menaikkan rasio gagal nomor PENGIRIM, dan rasio itulah
     * yang membuat nomor dibatasi WhatsApp.
     */
    public function test_sasaran_yang_tidak_terdaftar_di_whatsapp_langsung_dilewati(): void
    {
        $this->kampanye->devices()->sync([$this->sehat->id]);

        $palsu = Mockery::mock(MpwaClient::class, function (MockInterface $m) {
            $m->shouldReceive('kirimTeks')->andReturn([
                'ok' => false, 'pesan' => self::BALASAN_GERBANG_SAAT_SESI_MATI, 'mentah' => [],
            ]);
            // Nomor pengirim sehat...
            $m->shouldReceive('infoDevice')->andReturn([
                'ok' => true, 'status' => 'Connected', 'webhook' => null, 'mentah' => [],
            ]);
            // ...tapi nomor TUJUAN memang tidak ada di WhatsApp.
            $m->shouldReceive('cekNomorRinci')->with('nomor-sehat', '628222222222')->andReturn(['ada' => true, 'kode' => 200]);
            $m->shouldReceive('cekNomor')->with('nomor-sehat', '628123456789')->andReturn(false);
        });
        $this->app->instance(MpwaClient::class, $palsu);

        $sasaran = $this->sasaran();
        $this->jalankan($sasaran);

        $sasaran->refresh();

        $this->assertSame(Sasaran::STATUS_DILEWATI, $sasaran->status);
        $this->assertStringContainsString('tidak terdaftar', (string) $sasaran->alasan);
        $this->assertSame(0, $sasaran->percobaan, 'Nomor yang memang tidak ada tak perlu dicoba tiga kali.');
        $this->assertSame(0, $this->kampanye->fresh()->gagal_beruntun,
            'Sasaran yang tidak ada bukan pertanda sistem rusak — jangan menjeda kampanye karenanya.');
    }

    /**
     * KETAHUAN DI PRODUKSI 8 Agu 2026 — bug MERUSAK DATA yang sama, lolos dari
     * penjaga pertama.
     *
     * Penjaga sebelumnya hanya menuntut nomor pengirim LULUS uji hidup. Ternyata
     * itu belum cukup: sesi bisa lulus uji dan tetap menjawab "tidak terdaftar"
     * untuk nomor orang lain — terutama pada detik-detik menjelang ia sendiri
     * dihapus WhatsApp (terukur: nomor dihapus 1–2 detik setelah mengirim).
     *
     * Angkanya tidak ambigu: dari 193 sasaran yang dibuang sebagai "tidak
     * terdaftar", 193 — seluruhnya — sudah bertanda `valid` di daftar kontak.
     */
    public function test_kontak_yang_sudah_tervalidasi_valid_tidak_dibuang(): void
    {
        $this->kampanye->devices()->sync([$this->sehat->id]);

        $daftar = DaftarKontak::create([
            'nama' => 'DB', 'berkas_nama_asli' => 'DB.xlsx',
            'berkas_path' => 'kontak/db.xlsx', 'berkas_ukuran' => 100,
            'status_validasi' => DaftarKontak::VALIDASI_SELESAI,
        ]);

        Kontak::create([
            'daftar_kontak_id' => $daftar->id,
            'nomor' => '628123456789', 'nomor_asli' => '628123456789',
            'status' => Kontak::STATUS_VALID, 'dicek_at' => now(),
        ]);

        // Pengirim LULUS uji hidup, tapi menjawab "tidak ada" untuk tujuannya.
        $palsu = Mockery::mock(MpwaClient::class, function (MockInterface $m) {
            $m->shouldReceive('kirimTeks')->andReturn([
                'ok' => false, 'pesan' => self::BALASAN_GERBANG_SAAT_SESI_MATI, 'mentah' => [],
            ]);
            $m->shouldReceive('infoDevice')->andReturn([
                'ok' => true, 'status' => 'Connected', 'webhook' => null, 'kode' => 200, 'mentah' => [],
            ]);
            $m->shouldReceive('cekNomorRinci')->with('nomor-sehat', '628222222222')->andReturn(['ada' => true, 'kode' => 200]);
            $m->shouldReceive('cekNomor')->with('nomor-sehat', '628123456789')->andReturn(false);
        });
        $this->app->instance(MpwaClient::class, $palsu);

        $sasaran = $this->sasaran();
        $this->jalankan($sasaran);

        $sasaran->refresh();

        $this->assertNotSame(Sasaran::STATUS_DILEWATI, $sasaran->status,
            'Kontak yang sudah terbukti valid dibuang permanen oleh jawaban sesi yang barusan gagal mengirim.');
        $this->assertSame(Sasaran::STATUS_MENUNGGU, $sasaran->status);
        $this->assertSame(1, $sasaran->percobaan, 'Percobaannya tetap dihitung supaya tidak berputar selamanya.');
    }

    public function test_kontak_valid_akhirnya_ditandai_gagal_bukan_dilewati(): void
    {
        // Kalau memang terus gagal, akhirnya jujur: "kami tidak berhasil
        // mengirim" — bukan menuduh orangnya tidak punya WhatsApp.
        $this->kampanye->devices()->sync([$this->sehat->id]);

        $daftar = DaftarKontak::create([
            'nama' => 'DB', 'berkas_nama_asli' => 'DB.xlsx',
            'berkas_path' => 'kontak/db.xlsx', 'berkas_ukuran' => 100,
            'status_validasi' => DaftarKontak::VALIDASI_SELESAI,
        ]);

        Kontak::create([
            'daftar_kontak_id' => $daftar->id,
            'nomor' => '628123456789', 'nomor_asli' => '628123456789',
            'status' => Kontak::STATUS_VALID, 'dicek_at' => now(),
        ]);

        $palsu = Mockery::mock(MpwaClient::class, function (MockInterface $m) {
            $m->shouldReceive('kirimTeks')->andReturn([
                'ok' => false, 'pesan' => self::BALASAN_GERBANG_SAAT_SESI_MATI, 'mentah' => [],
            ]);
            $m->shouldReceive('infoDevice')->andReturn([
                'ok' => true, 'status' => 'Connected', 'webhook' => null, 'kode' => 200, 'mentah' => [],
            ]);
            $m->shouldReceive('cekNomorRinci')->andReturn(['ada' => true, 'kode' => 200]);
            $m->shouldReceive('cekNomor')->andReturn(false);
        });
        $this->app->instance(MpwaClient::class, $palsu);

        $sasaran = $this->sasaran();

        for ($i = 0; $i < 3; $i++) {
            $sasaran->update(['status' => Sasaran::STATUS_MENUNGGU]);
            $this->jalankan($sasaran);
        }

        $this->assertSame(Sasaran::STATUS_GAGAL, $sasaran->fresh()->status);
    }

    /**
     * KETAHUAN DI PRODUKSI 7 Agu 2026 — bug yang MERUSAK DATA.
     *
     * Pada jeda 2 detik, gerbang mulai menolak karena laju. Vonis nomor
     * pengirim jadi `tidak_diuji` (bukan bermasalah), sehingga alur lanjut ke
     * pengecekan nomor TUJUAN. Padahal pengecekan itu menempuh sesi pengirim
     * yang sama — hasilnya "tidak terdaftar" untuk nomor yang sebenarnya ada.
     * Vonis itu PERMANEN, dan 30 kontak yang sudah tervalidasi valid ikut
     * dibuang sebelum ketahuan.
     */
    public function test_tujuan_tidak_divonis_hilang_saat_pengirim_tidak_bisa_diuji(): void
    {
        $this->kampanye->devices()->sync([$this->sehat->id]);

        $palsu = Mockery::mock(MpwaClient::class, function (MockInterface $m) {
            $m->shouldReceive('kirimTeks')->andReturn([
                'ok' => false, 'pesan' => 'Too Many Attempts.', 'mentah' => [],
            ]);
            // Gerbang menolak karena laju → vonis pengirim `tidak_diuji`.
            $m->shouldReceive('infoDevice')->andReturn([
                'ok' => false, 'status' => null, 'webhook' => null, 'kode' => 429, 'mentah' => [],
            ]);
            // Kalau ini sampai dipanggil, jawabannya tidak bisa dipercaya.
            $m->shouldNotReceive('cekNomor');
        });
        $this->app->instance(MpwaClient::class, $palsu);

        $sasaran = $this->sasaran();
        $this->jalankan($sasaran);

        $sasaran->refresh();

        $this->assertNotSame(Sasaran::STATUS_DILEWATI, $sasaran->status,
            'Sasaran tidak boleh dibuang permanen berdasarkan pengecekan yang tak bisa dipercaya.');
        $this->assertSame(WaDevice::STATUS_CONNECTED, $this->sehat->fresh()->status,
            'Nomor pengirim juga tidak boleh ditepikan hanya karena gerbang kewalahan.');
    }

    // ------------------------------------------- audit lanjutan 8 Agu 2026

    /**
     * BUG (tinggi): rate-limit gerbang membakar sasaran SEHAT jadi GAGAL permanen.
     *
     * Vonis TIDAK_DIUJI (gerbang menolak menjawab, 429/5xx) dulu lolos ke
     * tanganiGagal(): jatah percobaan sasaran terbakar (3x → GAGAL permanen) dan
     * gagal_beruntun naik (8x → kampanye dijeda). Padahal yang terjadi cuma
     * gerbang kewalahan sesaat — kegagalan sisi PENGIRIM tak boleh dibebankan ke
     * data SASARAN.
     */
    public function test_rate_limit_tidak_membakar_jatah_percobaan_sasaran(): void
    {
        $this->kampanye->devices()->sync([$this->sehat->id]);

        $palsu = Mockery::mock(MpwaClient::class, function (MockInterface $m) {
            $m->shouldReceive('kirimTeks')->andReturn(['ok' => false, 'pesan' => 'Too Many Attempts.', 'mentah' => []]);
            $m->shouldReceive('infoDevice')->andReturn(
                ['ok' => false, 'status' => null, 'webhook' => null, 'kode' => 429, 'mentah' => []]
            );
            $m->shouldNotReceive('cekNomor');
        });
        $this->app->instance(MpwaClient::class, $palsu);

        $sasaran = $this->sasaran();
        $sasaran->update(['dijadwalkan_pada' => now(), 'wa_device_id' => $this->sehat->id]);

        $this->jalankan($sasaran);
        $sasaran->refresh();

        $this->assertSame(Sasaran::STATUS_MENUNGGU, $sasaran->status);
        $this->assertSame(0, $sasaran->percobaan, 'Rate limit tidak boleh membakar jatah percobaan.');
        $this->assertSame(0, $this->kampanye->fresh()->gagal_beruntun, 'Rate limit tidak boleh menaikkan circuit breaker.');
        $this->assertNull($sasaran->dijadwalkan_pada, 'Sasaran harus dilepas agar tik berikutnya mengambilnya.');
    }

    public function test_rate_limit_memundurkan_jadwal_nomor_agar_laju_turun(): void
    {
        $this->kampanye->devices()->sync([$this->sehat->id]);
        $this->sehat->update(['kirim_berikutnya_pada' => null]);

        $palsu = Mockery::mock(MpwaClient::class, function (MockInterface $m) {
            $m->shouldReceive('kirimTeks')->andReturn(['ok' => false, 'pesan' => 'Too Many Attempts.', 'mentah' => []]);
            $m->shouldReceive('infoDevice')->andReturn(
                ['ok' => false, 'status' => null, 'webhook' => null, 'kode' => 429, 'mentah' => []]
            );
        });
        $this->app->instance(MpwaClient::class, $palsu);

        $s = $this->sasaran();
        $s->update(['wa_device_id' => $this->sehat->id]);
        $this->jalankan($s);

        $this->assertNotNull($this->sehat->fresh()->kirim_berikutnya_pada,
            'Saat kena rate limit, laju nomor harus diturunkan.');
    }

    /**
     * BUG: dua pekerja antrean bisa mengirim sasaran yang SAMA (klaim tak atomik).
     */
    public function test_sasaran_tidak_terkirim_ganda_oleh_dua_pekerja(): void
    {
        $this->kampanye->devices()->sync([$this->sehat->id]);

        $palsu = Mockery::mock(MpwaClient::class, function (MockInterface $m) {
            // Kalau klaim atomik bekerja, kirimTeks hanya boleh terjadi SEKALI.
            $m->shouldReceive('kirimTeks')->once()->andReturn(['ok' => true, 'pesan' => 'ok', 'mentah' => []]);
        });
        $this->app->instance(MpwaClient::class, $palsu);

        $sasaran = $this->sasaran();

        // Dua job untuk sasaran yang sama — persis akibat re-dispatch masa tenggang.
        $this->jalankan($sasaran);
        $this->jalankan($sasaran->fresh());

        $this->assertSame(Sasaran::STATUS_TERKIRIM, $sasaran->fresh()->status);
    }

    /**
     * BUG: tanpa nomor yang bisa dipakai, sasaran tertahan sampai masa tenggang
     * 10 menit lewat — padahal tidak ada yang perlu ditunggu.
     */
    public function test_sasaran_dilepas_saat_tidak_ada_nomor_yang_bisa_dipakai(): void
    {
        // Nomor satu-satunya sedang tidak tersambung → pemilih tak dapat apa pun.
        $this->sehat->update(['status' => WaDevice::STATUS_DISCONNECTED]);
        $this->kampanye->devices()->sync([$this->sehat->id]);

        $sasaran = $this->sasaran();
        $sasaran->update(['dijadwalkan_pada' => now(), 'wa_device_id' => $this->sehat->id]);

        $this->jalankan($sasaran);
        $sasaran->refresh();

        $this->assertNull($sasaran->dijadwalkan_pada, 'Sasaran harus dilepas, bukan tertahan 10 menit.');
        $this->assertNull($sasaran->wa_device_id);
        $this->assertSame(Sasaran::STATUS_MENUNGGU, $sasaran->status);
    }
}
