<?php

namespace Tests\Feature;

use App\Jobs\KirimSatuPesanJob;
use App\Models\Kampanye;
use App\Models\Pengaturan;
use App\Models\Sasaran;
use App\Models\User;
use App\Models\WaDevice;
use App\Models\WaSendLog;
use App\Services\Kirim\PemeriksaNomor;
use App\Services\Kirim\PemilihNomor;
use App\Services\Kirim\PenjagaKirim;
use App\Services\Mpwa\MpwaClient;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * MODE BERGILIRAN — satu nomor bertugas sampai jatahnya habis, baru ganti.
 *
 * KENAPA MODE INI ADA, dengan bukti angkanya.
 *
 * Perbaikan sebelumnya menyebar waktu kirim supaya tidak ada dua nomor menembak
 * di detik yang sama, dan itu BERHASIL — terukur di produksi 8 Agu 2026: 65
 * pesan pada 65 detik berbeda, maksimal 1 pesan per detik. Nomornya tetap
 * dihapus WhatsApp. Dua fakta lain mematahkan dugaan "polanya masih kebaca":
 * penghapusan juga terjadi di menit-menit yang TIDAK ADA kampanye jalan sama
 * sekali (17:44–17:53, 19:16–19:25), dan nomor yang baru mengirim SATU pesan
 * pun ikut kena.
 *
 * Jadi mode ini tidak dijual sebagai "anti logout" — bukti yang ada tidak
 * mendukung klaim itu. Yang benar-benar dibelinya adalah PEMBATASAN KERUGIAN:
 * pada satu saat hanya satu nomor yang terpapar, sisanya menganggur dan tetap
 * utuh kalau yang bertugas tumbang.
 */
class KirimBergiliranTest extends TestCase
{
    use RefreshDatabase;

    private Kampanye $kampanye;

    protected function setUp(): void
    {
        parent::setUp();

        $this->freezeTime();

        Pengaturan::simpanBanyak([Pengaturan::MODE_KIRIM => Pengaturan::MODE_BERGILIRAN]);

        $this->kampanye = $this->buatKampanye('Promo');
    }

    private function buatKampanye(string $nama): Kampanye
    {
        return Kampanye::create([
            'nama' => $nama, 'pesan' => 'Halo {nama}',
            'jam_mulai' => '00:00', 'jam_selesai' => '23:59',
            'jeda_min' => 5, 'jeda_maks' => 5,
            'status' => Kampanye::STATUS_BERJALAN, 'kuota_harian' => 0,
        ]);
    }

    /** @return list<WaDevice> */
    private function nomor(int $jumlah, int $kuota = 500, ?Kampanye $untuk = null): array
    {
        $devices = [];

        for ($i = 1; $i <= $jumlah; $i++) {
            $devices[] = WaDevice::create([
                'nama' => "dandy-{$i}", 'status' => WaDevice::STATUS_CONNECTED,
                'nomor' => '62811000'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'aktif' => true, 'kuota_harian' => $kuota,
            ]);
        }

        ($untuk ?? $this->kampanye)->devices()->sync(collect($devices)->pluck('id')->all());

        return $devices;
    }

    private function sasaran(int $jumlah, ?Kampanye $untuk = null): void
    {
        $k = $untuk ?? $this->kampanye;

        for ($i = 1; $i <= $jumlah; $i++) {
            Sasaran::create([
                'kampanye_id' => $k->id,
                'nama' => "Orang {$i}",
                'nomor' => '62899'.str_pad((string) ($k->id * 10000 + $i), 7, '0', STR_PAD_LEFT),
                'status' => Sasaran::STATUS_MENUNGGU,
            ]);
        }
    }

    private function catatKirim(WaDevice $d, int $jumlah, ?string $pada = null): void
    {
        for ($i = 0; $i < $jumlah; $i++) {
            WaSendLog::create([
                'wa_device_id' => $d->id, 'tujuan' => '62899'.$i,
                'status' => WaSendLog::STATUS_SENT, 'dikirim_at' => $pada ?? now(),
            ]);
        }

        $d->update(['terakhir_kirim_at' => $pada ?? now()]);
    }

    /** Gerbang palsu yang membenarkan (atau menyangkal) bahwa device benar tertaut. */
    private function gerbangBilangTertaut(bool $tertaut = true): void
    {
        $m = \Mockery::mock(MpwaClient::class)->shouldIgnoreMissing();
        $m->shouldReceive('infoDevice')->andReturn([
            'ok' => true, 'status' => $tertaut ? 'Connected' : 'Disconnect',
            'webhook' => null, 'kode' => 200, 'mentah' => [],
        ]);
        $this->app->instance(MpwaClient::class, $m);
    }

    /** @return Collection<int, int> id nomor => jumlah sasaran */
    private function pembagian(): Collection
    {
        return Sasaran::whereNotNull('wa_device_id')->get()->countBy('wa_device_id');
    }

    // ------------------------------------------------------- satu nomor saja

    public function test_hanya_satu_nomor_yang_mengirim_dalam_satu_tik(): void
    {
        Queue::fake();
        $this->nomor(8);
        $this->sasaran(200);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $pembagian = $this->pembagian();

        $this->assertCount(1, $pembagian,
            'Ada '.$pembagian->count().' nomor yang mengirim barengan — mode bergiliran berarti SATU.');
        $this->assertGreaterThan(1, $pembagian->first(),
            'Nomor yang bertugas harus mengerjakan banyak pesan, bukan cuma satu lalu berhenti.');
    }

    public function test_nomor_yang_sama_lanjut_di_tik_berikutnya(): void
    {
        // Kalau tiap tik memilih ulang tanpa memori, giliran akan lompat-lompat
        // dan justru MENAMBAH jumlah nomor yang terpapar — kebalikan tujuannya.
        Queue::fake();
        $this->nomor(8);
        $this->sasaran(200);

        $this->artisan('kampanye:jalankan')->assertSuccessful();
        $pertama = $this->pembagian()->keys()->first();

        $this->travel(1)->minutes();
        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $this->assertSame([$pertama], $this->pembagian()->keys()->all(),
            'Giliran berpindah padahal jatah nomor pertama belum habis.');
    }

    public function test_nomor_yang_sama_lanjut_walau_belum_satu_pun_terkirim(): void
    {
        // Jebakan halus: `terpakaiHariIni()` hanya menghitung yang SUDAH
        // terkirim. Kalau pesan masih mengantre di antrean dan belum jalan,
        // angkanya masih nol — dan pemilih akan mengira nomor itu belum
        // bertugas, lalu memanggil nomor lain. Pesan yang MENGANTRE karena itu
        // harus ikut dihitung.
        Queue::fake();
        $devices = $this->nomor(8);
        $this->sasaran(200);

        $this->artisan('kampanye:jalankan')->assertSuccessful();
        $pertama = $this->pembagian()->keys()->first();

        // Tidak ada satu pun log kirim — jobnya memang belum jalan.
        $this->assertSame(0, WaSendLog::count());

        $this->travel(1)->minutes();
        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $this->assertSame([$pertama], $this->pembagian()->keys()->all());
        $this->assertCount(8, $devices);
    }

    // --------------------------------------------------------- pergantian

    public function test_giliran_pindah_setelah_jatah_nomor_habis(): void
    {
        Queue::fake();
        $devices = $this->nomor(3, kuota: 4);
        $this->sasaran(200);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $pertama = $this->pembagian()->keys()->first();
        $this->assertSame(4, $this->pembagian()->first(), 'Nomor pertama harus mengerjakan penuh 4 (kuotanya).');

        $this->travel(1)->minutes();
        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $pembagian = $this->pembagian();

        $this->assertCount(2, $pembagian, 'Setelah jatah habis, nomor BERIKUTNYA harus mengambil alih.');
        $this->assertSame(4, $pembagian[$pertama], 'Nomor pertama tidak boleh menambah lagi.');
    }

    public function test_giliran_jatuh_ke_nomor_yang_paling_lama_tidak_dipakai(): void
    {
        Queue::fake();
        $devices = $this->nomor(3, kuota: 50);

        // Dua nomor pernah dipakai pada hari-hari sebelumnya; satu belum pernah.
        $this->catatKirim($devices[0], 1, now()->subDays(1)->toDateTimeString());
        $this->catatKirim($devices[1], 1, now()->subDays(3)->toDateTimeString());
        $devices[2]->update(['terakhir_kirim_at' => null]);

        $this->sasaran(50);
        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $this->assertSame([$devices[2]->id], $this->pembagian()->keys()->all(),
            'Giliran harus jatuh ke nomor yang paling lama tidak dipakai, bukan sembarang.');
    }

    public function test_nomor_terputus_tidak_menahan_giliran(): void
    {
        Queue::fake();
        $devices = $this->nomor(3, kuota: 50);
        $devices[0]->update(['terakhir_kirim_at' => null]);
        $devices[1]->update(['terakhir_kirim_at' => now()->subDay()]);
        $devices[2]->update(['terakhir_kirim_at' => now()->subHour()]);

        // Yang seharusnya kebagian giliran justru terputus.
        $devices[0]->update(['status' => WaDevice::STATUS_DISCONNECTED]);

        $this->sasaran(50);
        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $this->assertSame([$devices[1]->id], $this->pembagian()->keys()->all(),
            'Nomor terputus harus dilewati, bukan membuat kampanye mandek.');
    }

    // -------------------------------------------------------- jatah giliran

    public function test_jatah_giliran_membatasi_walau_kuota_masih_banyak(): void
    {
        Queue::fake();
        Pengaturan::simpanBanyak([Pengaturan::JATAH_GILIRAN => 3]);

        $this->nomor(3, kuota: 500);
        $this->sasaran(200);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $this->assertSame(3, $this->pembagian()->first(),
            'Jatah giliran 3 harus menghentikan nomor di angka 3, bukan sampai kuota 500.');
        $this->assertCount(1, $this->pembagian());
    }

    public function test_jatah_giliran_tidak_pernah_melebihi_kuota_harian(): void
    {
        // Jatah giliran adalah langit-langit TAMBAHAN, bukan izin melewati kuota
        // — kalau tidak, menyetel jatah besar diam-diam membatalkan pemanasan.
        Queue::fake();
        Pengaturan::simpanBanyak([Pengaturan::JATAH_GILIRAN => 100]);

        $this->nomor(3, kuota: 2);
        $this->sasaran(200);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $this->assertSame(2, $this->pembagian()->first());
    }

    public function test_nomor_tanpa_batas_tetap_menyerahkan_giliran(): void
    {
        // Kuota 0 = tanpa batas. Tanpa langit-langit khusus, giliran nomor itu
        // TIDAK PERNAH berakhir dan nomor berikutnya tak pernah kebagian —
        // mode bergiliran berubah jadi "satu nomor selamanya".
        Queue::fake();
        config(['whatsapp.bergiliran.jatah_bila_tanpa_batas' => 5]);

        $this->nomor(3, kuota: 0);
        $this->sasaran(200);

        $this->artisan('kampanye:jalankan')->assertSuccessful();
        $pertama = $this->pembagian()->keys()->first();
        $this->assertSame(5, $this->pembagian()->first());

        $this->travel(1)->minutes();
        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $this->assertCount(2, $this->pembagian(),
            'Nomor berkuota tanpa batas harus tetap menyerahkan giliran.');
        $this->assertSame(5, $this->pembagian()[$pertama]);
    }

    // ------------------------------------------------------- jaminan anti-double

    public function test_dua_kampanye_sekaligus_tetap_memakai_satu_nomor_yang_sama(): void
    {
        // Kuota memang milik NOMOR, bukan milik kampanye. Kalau dua kampanye
        // memilih nomor sendiri-sendiri, dua nomor mengirim barengan dan
        // jaminan "satu nomor pada satu saat" bocor tanpa ada yang sadar.
        Queue::fake();
        $devices = $this->nomor(6);
        $this->sasaran(100);

        $kedua = $this->buatKampanye('Promo 2');
        $kedua->devices()->sync(collect($devices)->pluck('id')->all());
        $this->sasaran(100, $kedua);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $this->assertCount(1, $this->pembagian(),
            'Dua kampanye berjalan bersama memakai dua nomor sekaligus.');
    }

    /**
     * TEMUAN AUDIT (tinggi) — kebocoran yang lolos dari uji di atas.
     *
     * Uji sebelumnya memakai kuota 500, jadi jatah nomor yang bertugas tidak
     * pernah menyentuh nol dalam satu tik — padahal NOL itulah satu-satunya
     * syarat bugnya. Kalau kampanye pertama MENGHABISKAN jatah nomor A,
     * kampanye kedua di tik yang SAMA melihat A sudah nol lalu mengangkat nomor
     * B, dan keduanya mengirim menyisip dalam menit yang sama (terukur pada
     * probe audit: A 16:06:57/07:02/07:07, B 16:06:58/07:03/07:08).
     *
     * Nomor berikutnya harus menunggu TIK BERIKUTNYA.
     */
    public function test_jatah_habis_di_tengah_tik_tidak_membuka_nomor_kedua(): void
    {
        Queue::fake();
        Pengaturan::simpanBanyak([Pengaturan::JATAH_GILIRAN => 3]);

        $devices = $this->nomor(6);
        $this->sasaran(100);

        $kedua = $this->buatKampanye('Promo 2');
        $kedua->devices()->sync(collect($devices)->pluck('id')->all());
        $this->sasaran(100, $kedua);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $pembagian = $this->pembagian();

        $this->assertCount(1, $pembagian,
            'Jatah nomor pertama habis di tengah tik lalu nomor kedua ikut diangkat — dua nomor mengirim menyisip.');
        $this->assertSame(3, $pembagian->first(), 'Jatah giliran tetap ditegakkan.');
    }

    public function test_nomor_kedua_baru_bertugas_pada_tik_berikutnya(): void
    {
        // Pengaman dua arah: menahan nomor kedua tidak boleh berubah jadi macet
        // permanen. Tik berikutnya harus benar-benar melanjutkan.
        Queue::fake();
        Pengaturan::simpanBanyak([Pengaturan::JATAH_GILIRAN => 3]);

        $this->nomor(6);
        $this->sasaran(100);

        $this->artisan('kampanye:jalankan')->assertSuccessful();
        $pertama = $this->pembagian()->keys()->first();

        $this->travel(1)->minutes();
        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $pembagian = $this->pembagian();

        $this->assertCount(2, $pembagian, 'Tik berikutnya harus mengangkat nomor berikutnya.');
        $this->assertSame(3, $pembagian[$pertama], 'Nomor pertama tidak boleh menambah setelah jatahnya habis.');
    }

    public function test_cadangan_tetap_di_dalam_giliran_bukan_menarik_nomor_baru(): void
    {
        // Saat nomor yang bertugas tersandung, `PemilihNomor` dipakai sebagai
        // cadangan. Aturan bakunya "paling sedikit dipakai" — di mode
        // bergiliran itu justru menarik nomor yang BELUM TERSENTUH, jadi tiap
        // kegagalan menambah satu nomor yang terpapar.
        $devices = $this->nomor(4, kuota: 50);
        $devices[1]->update(['giliran_mulai_pada' => now()->subMinute()]);
        $this->catatKirim($devices[1], 7);

        $terpilih = app(PemilihNomor::class)->pilih($this->kampanye);

        $this->assertSame($devices[1]->id, $terpilih?->id,
            'Cadangan menarik nomor baru, padahal ada nomor yang sedang bertugas.');
    }

    public function test_semua_pesan_yang_tersandung_jatuh_ke_nomor_yang_sama(): void
    {
        // Kalau urutannya tidak pasti, beberapa pesan yang gagal barengan bisa
        // tersebar ke nomor berbeda-beda sekaligus.
        $this->nomor(5, kuota: 50);

        $pilihan = collect(range(1, 10))->map(fn () => app(PemilihNomor::class)->pilih($this->kampanye)?->id);

        $this->assertCount(1, $pilihan->unique(),
            'Cadangan memilih nomor berbeda-beda untuk keadaan yang sama persis.');
    }

    public function test_satu_akun_whatsapp_tidak_boleh_ditautkan_dua_kali(): void
    {
        // Nama device di gerbang bebas, jadi akun yang sama bisa masuk dua kali
        // dengan nama berbeda. Akibatnya orang yang sama dikirimi dua kali dari
        // "dua" nomor yang sebenarnya satu — dan tautan baru mengusir yang lama,
        // yang muncul sebagai device_removed dan mudah disalahartikan.
        $devices = $this->nomor(2);
        $pengguna = User::factory()->pemilik()->create();

        $this->actingAs($pengguna)
            ->postJson("/nomor/{$devices[1]->id}/profil", ['nomor' => $devices[0]->nomor.':24@s.whatsapp.net'])
            ->assertStatus(409)
            ->assertJsonPath('ok', false);

        $this->assertSame('628110000002', $devices[1]->fresh()->nomor,
            'Identitas nomor kembar tidak boleh ikut tersimpan.');
    }

    /**
     * TEMUAN AUDIT (tinggi): menolak MENCATAT saja tidak cukup.
     *
     * Device yang bentrok tetap duduk di kolam pengirim dan tetap dipakai
     * kampanye — jadi akun yang sama tetap mengirim dari dua jalur, persis yang
     * mau dicegah. Penolakan 409 harus sekalian MENGELUARKANNYA dari kolam.
     */
    public function test_device_yang_bentrok_dikeluarkan_dari_kolam_pengirim(): void
    {
        $devices = $this->nomor(2);
        $pengguna = User::factory()->pemilik()->create();
        $this->gerbangBilangTertaut();

        $this->assertTrue($this->kampanye->nomorPengirim()->contains('id', $devices[1]->id));

        $this->actingAs($pengguna)
            ->postJson("/nomor/{$devices[1]->id}/profil", ['nomor' => $devices[0]->nomor.':24@s.whatsapp.net'])
            ->assertStatus(409);

        $this->assertFalse($devices[1]->fresh()->aktif,
            'Device yang bentrok masih aktif — akun yang sama tetap bisa mengirim dari dua jalur.');
        $this->assertFalse($this->kampanye->nomorPengirim()->contains('id', $devices[1]->id),
            'Device yang bentrok masih ada di kolam pengirim kampanye.');

        // Yang LAMA tidak boleh ikut mati — ia sedang bekerja.
        $this->assertTrue($devices[0]->fresh()->aktif);
    }

    /**
     * TEMUAN AUDIT (rendah, jadi berbahaya setelah perbaikan di atas): identitas
     * yang diklaim tidak pernah dibuktikan.
     *
     * Nomornya datang dari peramban apa adanya. Begitu penolakan kembar ikut
     * MENONAKTIFKAN device, klaim palsu berubah dari sekadar mengotori data
     * menjadi cara mematikan penautan orang lain: sebut nomor milik mereka, dan
     * device penautnya ikut mati.
     */
    public function test_klaim_palsu_tidak_bisa_mematikan_penautan_orang_lain(): void
    {
        $devices = $this->nomor(2);
        $pengguna = User::factory()->pemilik()->create();

        // Device yang mengklaim ternyata TIDAK tertaut di gerbang.
        $this->gerbangBilangTertaut(false);

        $this->actingAs($pengguna)
            ->postJson("/nomor/{$devices[1]->id}/profil", ['nomor' => $devices[0]->nomor.':24@s.whatsapp.net'])
            ->assertStatus(409);

        $this->assertTrue($devices[1]->fresh()->aktif,
            'Device yang klaimnya tidak terbukti tidak boleh ikut dinonaktifkan.');
        $this->assertTrue($devices[0]->fresh()->aktif,
            'Klaim palsu berhasil mematikan device milik penautan yang sah.');
        $this->assertSame('628110000001', $devices[0]->fresh()->nomor);
    }

    /**
     * TEMUAN AUDIT (sedang): kembar yang sudah MATI tidak boleh mengunci
     * penautan yang sah.
     *
     * Nomor yang pernah tertaut lalu ditinggalkan akan memblokir akun itu
     * SELAMANYA, dan pengguna tidak punya cara memperbaikinya dari antarmuka.
     */
    public function test_kembar_yang_sudah_mati_tidak_mengunci_penautan_ulang(): void
    {
        $devices = $this->nomor(2);
        $pengguna = User::factory()->pemilik()->create();

        // Device lama sudah ditinggalkan.
        $devices[0]->update(['status' => WaDevice::STATUS_DISCONNECTED, 'aktif' => false]);

        $this->actingAs($pengguna)
            ->postJson("/nomor/{$devices[1]->id}/profil", ['nomor' => $devices[0]->nomor.':24@s.whatsapp.net'])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame('628110000001', $devices[1]->fresh()->nomor);
        $this->assertNull($devices[0]->fresh()->nomor,
            'Identitas harus dilepas dari baris lama supaya pemiliknya tetap satu dan jelas.');
    }

    /**
     * TEMUAN AUDIT (sedang): balasan 409 tidak boleh menyebut nama device milik
     * pengguna lain — endpointnya jadi cara menebak isi kolam orang.
     */
    public function test_pesan_bentrok_tidak_menyebut_device_milik_orang_lain(): void
    {
        $penaut = User::factory()->penaut()->create();
        $lain = User::factory()->pemilik()->create();

        $milikOrangLain = WaDevice::create([
            'nama' => 'RAHASIA-MILIK-ORANG-LAIN', 'status' => WaDevice::STATUS_CONNECTED,
            'nomor' => '628110009999', 'aktif' => true, 'kuota_harian' => 50,
            'dibuat_oleh' => $lain->id,
        ]);

        $milikPenaut = WaDevice::create([
            'nama' => 'punya-penaut', 'status' => WaDevice::STATUS_CONNECTED,
            'nomor' => null, 'aktif' => true, 'kuota_harian' => 50,
            'dibuat_oleh' => $penaut->id,
        ]);

        $balasan = $this->actingAs($penaut)
            ->postJson("/nomor/{$milikPenaut->id}/profil", ['nomor' => $milikOrangLain->nomor.':24@s.whatsapp.net'])
            ->assertStatus(409);

        $this->assertStringNotContainsString('RAHASIA-MILIK-ORANG-LAIN', $balasan->getContent(),
            'Balasan membocorkan nama device milik pengguna lain.');
    }

    public function test_database_menolak_nomor_kembar_sebagai_jaring_terakhir(): void
    {
        // Penjagaan di controller berupa "cek dulu, baru tulis" — pola itu tidak
        // kebal balapan. Yang benar-benar menutup celah hanya database.
        $devices = $this->nomor(2);

        $this->expectException(QueryException::class);

        WaDevice::query()->whereKey($devices[1]->id)->update(['nomor' => $devices[0]->nomor]);
    }

    public function test_menyimpan_identitas_nomor_sendiri_tetap_boleh(): void
    {
        // Pengaman terhadap perbaikan di atas: penautan ulang nomor yang SAMA
        // tidak boleh ikut tertolak.
        $devices = $this->nomor(1);
        $pengguna = User::factory()->pemilik()->create();

        $this->actingAs($pengguna)
            ->postJson("/nomor/{$devices[0]->id}/profil", [
                'nomor' => $devices[0]->nomor.':24@s.whatsapp.net',
                'nama_profil' => 'Dandy',
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame('Dandy', $devices[0]->fresh()->nama_profil);
    }

    // ------------------------------------------------- temuan audit 8 Agu 2026

    /**
     * TEMUAN AUDIT (tinggi): jatah giliran sempat jadi plafon HARIAN.
     *
     * Versi pertama menghitung jatah dari `terpakaiHariIni()`. Akibatnya tiap
     * nomor hanya bisa kebagian SATU giliran per hari: dengan jatah 3 dan 2
     * nomor, kampanye berhenti sendiri setelah 6 pesan dan menunggu ganti hari
     * — tanpa pesan kesalahan apa pun. Diam-diam, dan itu yang paling berbahaya.
     */
    public function test_nomor_boleh_kebagian_giliran_kedua_di_hari_yang_sama(): void
    {
        Queue::fake();
        Pengaturan::simpanBanyak([Pengaturan::JATAH_GILIRAN => 3]);

        $devices = $this->nomor(2, kuota: 500);
        $this->sasaran(200);

        // Putaran pertama: dua nomor masing-masing menyelesaikan gilirannya.
        for ($putaran = 0; $putaran < 2; $putaran++) {
            $this->artisan('kampanye:jalankan')->assertSuccessful();
            $this->selesaikanYangDijadwalkan();
            $this->travel(1)->minutes();
        }

        $sebelum = Sasaran::where('status', Sasaran::STATUS_TERKIRIM)->count();
        $this->assertSame(6, $sebelum, 'Dua giliran x jatah 3 seharusnya menghasilkan 6 pesan.');

        // Giliran KETIGA — di hari yang sama.
        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $this->assertGreaterThan(0, Sasaran::whereNotNull('dijadwalkan_pada')->where('status', Sasaran::STATUS_MENUNGGU)->count(),
            'Setelah semua nomor sekali bertugas, kampanye berhenti sendiri sampai ganti hari.');
    }

    /**
     * TEMUAN AUDIT (tinggi): dua kampanye dengan kolam nomor BERBEDA
     * masing-masing mengangkat nomornya sendiri, jadi dua nomor mengirim
     * berbarengan. Jaminan "satu nomor pada satu saat" bocor justru pada
     * keadaan yang paling gampang terjadi.
     */
    public function test_dua_kampanye_dengan_kolam_terpisah_tetap_satu_nomor(): void
    {
        Queue::fake();

        $a = WaDevice::create(['nama' => 'kolam-a', 'status' => WaDevice::STATUS_CONNECTED,
            'nomor' => '628110001111', 'aktif' => true, 'kuota_harian' => 500]);
        $b = WaDevice::create(['nama' => 'kolam-b', 'status' => WaDevice::STATUS_CONNECTED,
            'nomor' => '628110002222', 'aktif' => true, 'kuota_harian' => 500]);

        $this->kampanye->devices()->sync([$a->id]);
        $this->sasaran(50);

        $kedua = $this->buatKampanye('Promo 2');
        $kedua->devices()->sync([$b->id]);   // kolam TERPISAH, tidak beririsan
        $this->sasaran(50, $kedua);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $this->assertCount(1, $this->pembagian(),
            'Dua kampanye berkolam terpisah menghidupkan dua nomor sekaligus.');
    }

    /**
     * TEMUAN AUDIT (tinggi): jalur cadangan menghidupkan lagi nomor yang
     * gilirannya sudah lewat.
     *
     * `PemilihNomor` menyaring nomor yang `kirim_berikutnya_pada`-nya belum
     * tiba — dan nomor yang SEDANG bertugas hampir selalu begitu karena
     * jadwalnya memang sedang dipacu. Jadi cadangan tidak pernah bisa memilih
     * nomor yang bertugas; yang ia ambil justru nomor LAIN. Tiap kegagalan
     * menambah satu nomor yang terpapar.
     */
    public function test_kegagalan_mengoper_giliran_bukan_menambah_nomor_aktif(): void
    {
        $devices = $this->nomor(4, kuota: 50);

        // Nomor yang bertugas ternyata sudah terputus saat gilirannya tiba.
        $devices[0]->update([
            'status' => WaDevice::STATUS_DISCONNECTED,
            'giliran_mulai_pada' => now()->subMinutes(2),
        ]);

        $sasaran = Sasaran::create([
            'kampanye_id' => $this->kampanye->id,
            'nama' => 'Budi', 'nomor' => '628123456789',
            'status' => Sasaran::STATUS_MENUNGGU,
            'wa_device_id' => $devices[0]->id,
            'dijadwalkan_pada' => now(),
        ]);

        $palsu = \Mockery::mock(MpwaClient::class);
        $palsu->shouldReceive('kirimTeks')->once()->andReturn(['ok' => true, 'pesan' => 'ok', 'mentah' => []]);
        $this->app->instance(MpwaClient::class, $palsu);

        (new KirimSatuPesanJob($sasaran->id))->handle(
            app(MpwaClient::class),
            app(PemilihNomor::class),
            app(PenjagaKirim::class),
            app(PemeriksaNomor::class),
        );

        // Giliran nomor yang mati DITUTUP — kalau tidak, tik berikutnya masih
        // mengira dia yang bertugas dan rotasinya macet di nomor mati.
        $this->assertNull($devices[0]->fresh()->giliran_mulai_pada,
            'Giliran nomor yang mati tidak ditutup.');

        // Penggantinya mengambil alih SEBAGAI nomor bertugas — bukan sekadar
        // nomor kedua yang ikut aktif di samping yang lama.
        $terbuka = WaDevice::whereNotNull('giliran_mulai_pada')->get();

        $this->assertCount(1, $terbuka,
            'Ada '.$terbuka->count().' nomor bergiliran terbuka sekaligus — mode bergiliran berarti SATU.');
        $this->assertNotSame($devices[0]->id, $terbuka->first()->id);
    }

    public function test_pengganti_yang_dipilih_sama_untuk_beberapa_pesan_sekaligus(): void
    {
        // Beberapa pesan bisa tersandung hampir bersamaan. Kalau pilihannya
        // tidak pasti, tiap pesan menghidupkan nomor yang berbeda-beda.
        $devices = $this->nomor(5, kuota: 50);
        $devices[0]->update(['giliran_mulai_pada' => null]);

        $pilihan = collect(range(1, 8))->map(fn () => app(PemilihNomor::class)->pilih($this->kampanye)?->id);

        $this->assertCount(1, $pilihan->unique(),
            'Cadangan menghidupkan nomor berbeda-beda untuk keadaan yang sama persis.');
        $this->assertCount(1, WaDevice::whereNotNull('giliran_mulai_pada')->get());
    }

    /** Tandai yang barusan dijadwalkan sebagai benar-benar terkirim. */
    private function selesaikanYangDijadwalkan(): void
    {
        foreach (Sasaran::where('status', Sasaran::STATUS_MENUNGGU)->whereNotNull('dijadwalkan_pada')->get() as $s) {
            $s->update(['status' => Sasaran::STATUS_TERKIRIM, 'dikirim_pada' => now()]);

            WaSendLog::create([
                'wa_device_id' => $s->wa_device_id, 'tujuan' => $s->nomor,
                'status' => WaSendLog::STATUS_SENT, 'dikirim_at' => now(),
            ]);

            WaDevice::whereKey($s->wa_device_id)->update(['terakhir_kirim_at' => now()]);
        }
    }

    /**
     * TEMUAN AUDIT (sedang): klaim atomik dijalankan SEBELUM status kampanye
     * diperiksa, dan tidak pernah dilepas kalau kampanyenya ternyata dijeda.
     *
     * Selama `dijadwalkan_pada` terisi, sasaran dihitung "sedang mengantre" —
     * memakan jatah nomornya dan tertahan sampai tenggang 10 menit lewat,
     * padahal tidak ada apa pun yang terkirim. Kampanye yang dijeda lalu
     * dilanjutkan persis jatuh ke sini.
     */
    public function test_kampanye_dijeda_tidak_membakar_jatah_nomor(): void
    {
        $devices = $this->nomor(3, kuota: 50);

        $sasaran = Sasaran::create([
            'kampanye_id' => $this->kampanye->id,
            'nama' => 'Budi', 'nomor' => '628123456789',
            'status' => Sasaran::STATUS_MENUNGGU,
            'wa_device_id' => $devices[0]->id,
            'dijadwalkan_pada' => now(),
        ]);

        $this->kampanye->update(['status' => Kampanye::STATUS_JEDA]);

        $palsu = \Mockery::mock(MpwaClient::class);
        $palsu->shouldNotReceive('kirimTeks');
        $this->app->instance(MpwaClient::class, $palsu);

        (new KirimSatuPesanJob($sasaran->id))->handle(
            app(MpwaClient::class),
            app(PemilihNomor::class),
            app(PenjagaKirim::class),
            app(PemeriksaNomor::class),
        );

        $sasaran->refresh();

        $this->assertSame(Sasaran::STATUS_MENUNGGU, $sasaran->status);
        $this->assertNull($sasaran->dijadwalkan_pada,
            'Klaim tidak dilepas: sasaran ini terus dihitung mengantre dan memakan jatah nomor tanpa mengirim apa pun.');
    }

    /**
     * TEMUAN AUDIT (sedang): perkiraan kapasitas mengabaikan jam kirim.
     *
     * Angka nyata dari produksi: 6 nomor x kuota 100 dilaporkan 600 pesan/hari,
     * padahal jam kirimnya 16:25–17:00 (35 menit) dengan jeda ~25 detik. Di mode
     * bergiliran yang benar-benar muat cuma ~84. Pengguna memakai angka ini
     * untuk memperkirakan lama kampanye, jadi meleset 7x bukan hal sepele.
     */
    public function test_kapasitas_harian_dibatasi_jam_kirim(): void
    {
        $this->kampanye->update([
            'jam_mulai' => '16:25', 'jam_selesai' => '17:00',
            'jeda_min' => 20, 'jeda_maks' => 30,
        ]);
        $this->nomor(6, kuota: 100);

        $kapasitas = $this->kampanye->fresh()->kapasitasHarian();

        $this->assertLessThan(200, $kapasitas,
            "Kapasitas dilaporkan {$kapasitas}, padahal 35 menit dengan jeda 25 detik cuma muat ~84.");
        $this->assertGreaterThan(0, $kapasitas);
    }

    public function test_mode_serentak_muat_lebih_banyak_dalam_jendela_yang_sama(): void
    {
        // Pengaman dua arah: pembatas jendela tidak boleh menghukum mode
        // serentak yang memang menjalankan banyak nomor sekaligus.
        $this->kampanye->update([
            'jam_mulai' => '16:25', 'jam_selesai' => '17:00',
            'jeda_min' => 20, 'jeda_maks' => 30,
        ]);
        $this->nomor(6, kuota: 100);

        $bergiliran = $this->kampanye->fresh()->kapasitasHarian();

        Pengaturan::simpanBanyak([Pengaturan::MODE_KIRIM => Pengaturan::MODE_SERENTAK]);
        $serentak = $this->kampanye->fresh()->kapasitasHarian();

        $this->assertGreaterThan($bergiliran, $serentak);
    }

    // ------------------------------------------------------------- mode lain

    public function test_mode_serentak_masih_memakai_semua_nomor(): void
    {
        // Pengaman dua arah: menambahkan mode bergiliran tidak boleh diam-diam
        // mematikan mode lama.
        Queue::fake();
        Pengaturan::simpanBanyak([Pengaturan::MODE_KIRIM => Pengaturan::MODE_SERENTAK]);

        $this->nomor(6);
        $this->sasaran(200);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $this->assertCount(6, $this->pembagian(),
            'Mode serentak harus tetap memakai seluruh nomor.');
    }

    public function test_nilai_mode_asing_diperlakukan_sebagai_bergiliran(): void
    {
        // Yang lebih hati-hati menang kalau nilainya rusak atau ketinggalan
        // zaman — bukan diam-diam jatuh ke mode yang memakai seluruh armada.
        Pengaturan::simpanBanyak([Pengaturan::MODE_KIRIM => 'entah-apa']);

        $this->assertTrue(Pengaturan::bergiliran());
    }
}
