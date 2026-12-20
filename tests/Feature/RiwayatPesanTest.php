<?php

namespace Tests\Feature;

use App\Http\Controllers\RiwayatController;
use App\Models\User;
use App\Models\WaDevice;
use App\Models\WaSendLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Halaman Riwayat Pesan: satu-satunya tempat untuk melihat APA yang sudah
 * dikirim, dari nomor mana, dan kenapa gagal.
 *
 * Yang dijaga berkas ini bukan tampilannya, melainkan empat janji yang kalau
 * meleset membuat halaman ini berbohong tanpa terlihat berbohong:
 *
 *   1. saringan tanggal benar-benar mempersempit, termasuk di hari terakhir;
 *   2. paginasi tidak mengulang maupun melewatkan baris;
 *   3. pencarian isi menemukan yang dicari, bukan seluruh tabel;
 *   4. CSV berisi baris yang sama persis dengan yang tampil di layar.
 */
class RiwayatPesanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Halaman baru belum ada di manifest Vite sampai `npm run build` jalan.
        // Tes tidak boleh menunggu build: yang diuji di sini isi controller,
        // bukan berkas hasil bundel.
        $this->withoutVite();

        $this->pastikanRute();
    }

    /**
     * Rute /riwayat tinggal di routes/web.php — berkas bersama yang dirakit
     * terpisah dari halaman ini. Selama wiring itu belum mendarat, rutenya
     * didaftarkan di sini supaya isi controller tetap bisa diuji sekarang.
     *
     * Begitu wiring terpasang, cabang ini tidak pernah jalan lagi dan yang
     * diuji adalah rute sungguhan — termasuk penjaga `akses:riwayat`-nya.
     * `test_rute_riwayat_sudah_terpasang_di_routes_web` yang mengawasi
     * perpindahan itu.
     */
    private function pastikanRute(): void
    {
        if (Route::has('riwayat.index')) {
            return;
        }

        Route::middleware(['web', 'auth'])->prefix('riwayat')->name('riwayat.')->group(function () {
            Route::get('/', [RiwayatController::class, 'index'])->name('index');
            Route::get('ekspor', [RiwayatController::class, 'ekspor'])->name('ekspor');
        });
    }

    private int $urutanNomor = 0;

    private int $urutanTujuan = 0;

    private ?WaDevice $nomorBawaan = null;

    private function nomor(string $nama = 'dandy-01'): WaDevice
    {
        // `wa_devices.nama` dan `.nomor` dua-duanya unik. Penomoran berurutan,
        // bukan acak: nama acak sesekali bentrok dan membuat tes gagal dengan
        // pelanggaran unique yang tidak ada hubungannya dengan yang diuji.
        $this->urutanNomor++;

        return WaDevice::create([
            'nama' => $nama,
            'nomor' => sprintf('62811%07d', $this->urutanNomor),
            'status' => WaDevice::STATUS_CONNECTED,
            'aktif' => true,
            'kuota_harian' => 50,
        ]);
    }

    /**
     * @param  array<string, mixed>  $atribut
     */
    private function kiriman(array $atribut = []): WaSendLog
    {
        // Satu nomor pengirim dipakai bersama kecuali tes memang menyebut
        // nomornya sendiri — 120 kiriman tidak berarti 120 nomor WhatsApp.
        $this->nomorBawaan ??= $this->nomor('dandy-bawaan');

        return WaSendLog::create(array_merge([
            'wa_device_id' => $this->nomorBawaan->id,
            'tujuan' => sprintf('628%09d', ++$this->urutanTujuan),
            'isi' => 'Halo, ini pesan uji.',
            'tipe' => WaSendLog::TIPE_TEKS,
            'asal' => WaSendLog::ASAL_KAMPANYE,
            'status' => WaSendLog::STATUS_SENT,
            'dikirim_at' => now(),
        ], $atribut));
    }

    /**
     * Props halaman apa adanya — supaya tes memeriksa data yang benar-benar
     * dikirim ke peramban, bukan hasil kueri yang dijalankan ulang oleh tes.
     *
     * @return array<string, mixed>
     */
    private function props(string $url): array
    {
        $props = [];

        $this->actingAs(User::factory()->pemilik()->create())
            ->get($url)
            ->assertOk()
            ->assertInertia(function (AssertableInertia $halaman) use (&$props) {
                $halaman->component('riwayat/index');
                $props = $halaman->toArray()['props'];
            });

        return $props;
    }

    /**
     * @return list<list<string|null>>
     */
    private function csv(string $isi): array
    {
        // fgetcsv, bukan explode("\n"): isi pesan WhatsApp berisi baris baru,
        // dan memotong per baris akan memecah satu kiriman menjadi beberapa
        // "baris CSV" yang seolah-olah membuktikan ekspornya bocor.
        $berkas = fopen('php://memory', 'r+');
        fwrite($berkas, ltrim($isi, "\xEF\xBB\xBF"));
        rewind($berkas);

        $baris = [];
        while (($satu = fgetcsv($berkas, escape: '')) !== false) {
            $baris[] = $satu;
        }
        fclose($berkas);

        return $baris;
    }

    public function test_saringan_tanggal_benar_benar_mempersempit(): void
    {
        $this->kiriman(['tujuan' => '628000000001', 'dikirim_at' => '2026-08-01 10:00:00']);
        $this->kiriman(['tujuan' => '628000000002', 'dikirim_at' => '2026-08-05 00:00:01']);
        // Jam paling akhir di hari terakhir rentang. Inilah baris yang hilang
        // kalau batas atasnya dibandingkan dengan tanggal telanjang: '<=
        // 2026-08-05' berarti '<= 2026-08-05 00:00:00'.
        $this->kiriman(['tujuan' => '628000000003', 'dikirim_at' => '2026-08-05 23:59:59']);
        $this->kiriman(['tujuan' => '628000000004', 'dikirim_at' => '2026-08-09 10:00:00']);

        $props = $this->props('/riwayat?dari=2026-08-05&sampai=2026-08-05');

        $tujuan = array_column($props['riwayat']['data'], 'tujuan');
        sort($tujuan);

        $this->assertSame(['628000000002', '628000000003'], $tujuan,
            'Rentang satu hari harus memuat seluruh jam di hari itu, dan tidak satu pun di luar hari itu.');
        $this->assertSame(2, $props['riwayat']['total']);
    }

    public function test_batas_bawah_rentang_tidak_ikut_membuang_hari_sebelumnya_saja(): void
    {
        $this->kiriman(['tujuan' => '628000000001', 'dikirim_at' => '2026-08-04 23:59:59']);
        $this->kiriman(['tujuan' => '628000000002', 'dikirim_at' => '2026-08-05 00:00:00']);

        $props = $this->props('/riwayat?dari=2026-08-05');

        $this->assertSame(['628000000002'], array_column($props['riwayat']['data'], 'tujuan'),
            'Batas bawah harus mulai dari 00:00:00 tanggal itu, bukan dari jam saat halaman dibuka.');
    }

    /**
     * Kampanye menulis puluhan baris dengan `dikirim_at` berdetik sama. Kalau
     * urutannya cuma `dikirim_at DESC`, urutan antar-baris seri tidak
     * ditentukan — dan LIMIT/OFFSET di atas urutan yang tidak pasti membuat
     * baris yang sama muncul di dua halaman sementara baris lain tidak muncul
     * sama sekali.
     */
    public function test_paginasi_tidak_mengulang_maupun_melewatkan_baris(): void
    {
        $detikSama = '2026-08-09 08:00:00';

        for ($i = 1; $i <= 120; $i++) {
            $this->kiriman([
                'tujuan' => sprintf('6280000%05d', $i),
                'dikirim_at' => $detikSama,
            ]);
        }

        $terkumpul = [];
        $jumlahPerHalaman = [];

        foreach ([1, 2, 3] as $halaman) {
            $props = $this->props("/riwayat?page={$halaman}");
            $baris = $props['riwayat']['data'];

            $jumlahPerHalaman[] = count($baris);
            $terkumpul = array_merge($terkumpul, array_column($baris, 'id'));
        }

        $this->assertSame([50, 50, 20], $jumlahPerHalaman,
            'Satu halaman harus 50 baris — bukan seluruh tabel sekaligus.');
        $this->assertCount(120, $terkumpul);
        $this->assertCount(120, array_unique($terkumpul),
            'Ada baris yang muncul di lebih dari satu halaman: urutannya belum punya pemecah seri yang unik.');

        // Bukti bahwa urutannya benar-benar TOTAL, bukan kebetulan rapi karena
        // mesin database ini kebetulan memindai tabel searah. Dengan seluruh
        // `dikirim_at` sama persis, satu-satunya cara id bisa menurun rapi
        // melintasi tiga halaman adalah kalau id ikut jadi kunci urut.
        $menurun = $terkumpul;
        rsort($menurun);

        $this->assertSame($menurun, $terkumpul,
            'Urutan antar-halaman tidak menurun rapi — LIMIT/OFFSET di atas urutan yang tidak pasti '
            .'akan mengulang sebagian baris dan melewatkan sisanya begitu ganti mesin database.');
    }

    public function test_pencarian_menemukan_isi_pesan(): void
    {
        $this->kiriman(['tujuan' => '628000000001', 'isi' => 'Promo akhir pekan, gratis ongkir.']);
        $this->kiriman(['tujuan' => '628000000002', 'isi' => 'Terima kasih sudah berbelanja.']);

        $props = $this->props('/riwayat?cari='.urlencode('gratis ongkir'));

        $this->assertSame(['628000000001'], array_column($props['riwayat']['data'], 'tujuan'));
        $this->assertSame(1, $props['riwayat']['total']);
    }

    public function test_pencarian_juga_menemukan_nomor_tujuan(): void
    {
        $this->kiriman(['tujuan' => '628123456789']);
        $this->kiriman(['tujuan' => '628999888777']);

        $props = $this->props('/riwayat?cari=8123456');

        $this->assertSame(['628123456789'], array_column($props['riwayat']['data'], 'tujuan'));
    }

    /**
     * Tanda persen di kata yang dicari adalah joker LIKE. Tanpa dilucuti,
     * mencari "50%" mengembalikan SELURUH tabel — dan itu terlihat seperti
     * pencarian yang rusak, bukan seperti salah ketik pengguna.
     */
    public function test_joker_like_yang_diketik_pengguna_diperlakukan_sebagai_huruf(): void
    {
        $this->kiriman(['tujuan' => '628000000001', 'isi' => 'Diskon 50% khusus hari ini.']);
        $this->kiriman(['tujuan' => '628000000002', 'isi' => 'Halo, apa kabar?']);

        $props = $this->props('/riwayat?cari='.urlencode('50%'));

        $this->assertSame(['628000000001'], array_column($props['riwayat']['data'], 'tujuan'),
            'Pencarian "50%" tidak boleh cocok dengan semua baris.');
    }

    /**
     * Kegagalan punya tiga rasa di wa_send_logs. Kalau "gagal" di antarmuka
     * diterjemahkan menjadi `status = failed`, nomor yang diblokir WhatsApp —
     * justru yang paling perlu dilihat — hilang tepat di saringan yang dipakai
     * orang untuk mencarinya.
     */
    public function test_saringan_gagal_mencakup_nomor_tidak_valid_dan_diblokir(): void
    {
        $this->kiriman(['tujuan' => '628000000001', 'status' => WaSendLog::STATUS_SENT]);
        $this->kiriman(['tujuan' => '628000000002', 'status' => WaSendLog::STATUS_FAILED]);
        $this->kiriman(['tujuan' => '628000000003', 'status' => WaSendLog::STATUS_INVALID_NUMBER]);
        $this->kiriman(['tujuan' => '628000000004', 'status' => WaSendLog::STATUS_BANNED]);

        $props = $this->props('/riwayat?status=gagal');

        $tujuan = array_column($props['riwayat']['data'], 'tujuan');
        sort($tujuan);

        $this->assertSame(['628000000002', '628000000003', '628000000004'], $tujuan);

        // Kartu ringkasan dihitung tanpa saringan status, supaya keduanya tetap
        // menunjukkan komposisi rentang yang sedang dilihat.
        $this->assertSame(1, $props['ringkasan']['berhasil']);
        $this->assertSame(3, $props['ringkasan']['gagal']);
    }

    public function test_saringan_nomor_pengirim_dan_asal_bekerja_bersamaan(): void
    {
        $satu = $this->nomor('dandy-satu');
        $dua = $this->nomor('dandy-dua');

        $this->kiriman(['wa_device_id' => $satu->id, 'asal' => WaSendLog::ASAL_KAMPANYE, 'tujuan' => '628000000001']);
        $this->kiriman(['wa_device_id' => $satu->id, 'asal' => WaSendLog::ASAL_INBOX, 'tujuan' => '628000000002']);
        $this->kiriman(['wa_device_id' => $dua->id, 'asal' => WaSendLog::ASAL_INBOX, 'tujuan' => '628000000003']);

        $props = $this->props("/riwayat?device={$satu->id}&asal=inbox");

        $this->assertSame(['628000000002'], array_column($props['riwayat']['data'], 'tujuan'));
    }

    /**
     * Saringan yang tidak dikenal harus dibuang, bukan meledak. Halaman daftar
     * yang melempar ValidationException akan memantulkan pengguna ke halaman
     * sebelumnya — dan kalau halaman sebelumnya adalah URL rusak itu sendiri,
     * pantulannya tidak berhenti.
     */
    public function test_saringan_ngawur_diabaikan_bukan_meledak(): void
    {
        $this->kiriman(['tujuan' => '628000000001']);

        $props = $this->props('/riwayat?dari=bukan-tanggal&status=entah&asal=%27+OR+1%3D1+--&device=abc');

        $this->assertSame(1, $props['riwayat']['total']);
        $this->assertSame(['dari' => '', 'sampai' => '', 'device' => '', 'asal' => '', 'status' => '', 'cari' => ''],
            $props['filter'], 'Nilai yang tidak dikenal tidak boleh dikembalikan ke formulir.');
    }

    public function test_ekspor_berisi_baris_yang_sama_dengan_yang_tampil(): void
    {
        $this->kiriman(['tujuan' => '628000000001', 'isi' => 'Promo A', 'dikirim_at' => '2026-08-05 09:00:00']);
        $this->kiriman(['tujuan' => '628000000002', 'isi' => 'Promo B', 'dikirim_at' => '2026-08-05 10:00:00']);
        $this->kiriman(['tujuan' => '628000000003', 'isi' => 'Promo C', 'dikirim_at' => '2026-08-05 11:00:00']);
        // Di luar rentang — harus absen dari layar DAN dari berkas.
        $this->kiriman(['tujuan' => '628000000009', 'isi' => 'Promo lama', 'dikirim_at' => '2026-08-01 09:00:00']);

        $saringan = 'dari=2026-08-05&sampai=2026-08-05';

        $tampil = array_column($this->props("/riwayat?{$saringan}")['riwayat']['data'], 'tujuan');
        sort($tampil);

        $balasan = $this->actingAs(User::factory()->pemilik()->create())
            ->get("/riwayat/ekspor?{$saringan}")
            ->assertOk();

        $baris = $this->csv($balasan->streamedContent());
        $judul = array_shift($baris);

        $this->assertSame('Waktu', $judul[0]);
        $this->assertCount(count($tampil), $baris, 'Jumlah baris CSV berbeda dengan yang tampil di layar.');

        $diBerkas = array_column($baris, 2); // kolom Tujuan
        sort($diBerkas);

        $this->assertSame($tampil, $diBerkas);
        $this->assertStringNotContainsString('Promo lama', $balasan->streamedContent(),
            'Ekspor mengambil baris di luar saringan yang sedang dipakai.');
    }

    public function test_ekspor_mengikuti_pencarian_yang_sedang_aktif(): void
    {
        $this->kiriman(['tujuan' => '628000000001', 'isi' => 'Kode voucher ABC123']);
        $this->kiriman(['tujuan' => '628000000002', 'isi' => 'Halo, apa kabar?']);

        $balasan = $this->actingAs(User::factory()->pemilik()->create())
            ->get('/riwayat/ekspor?cari=ABC123')
            ->assertOk();

        $baris = $this->csv($balasan->streamedContent());
        array_shift($baris);

        $this->assertCount(1, $baris);
        $this->assertSame('628000000001', $baris[0][2]);
    }

    /**
     * Isi pesan datang dari cetakan yang ditulis pengguna dan nama kontak dari
     * berkas unggahan. Sel yang diawali `=` dijalankan Excel sebagai rumus
     * begitu berkasnya dibuka — di komputer siapa pun yang dikirimi laporan.
     */
    public function test_ekspor_melumpuhkan_sel_yang_terbaca_sebagai_rumus(): void
    {
        $this->kiriman(['tujuan' => '628000000001', 'isi' => '=HYPERLINK("http://jahat.test","klik")']);

        $balasan = $this->actingAs(User::factory()->pemilik()->create())
            ->get('/riwayat/ekspor')
            ->assertOk();

        $baris = $this->csv($balasan->streamedContent());
        array_shift($baris);

        $this->assertSame("'=HYPERLINK(\"http://jahat.test\",\"klik\")", $baris[0][6],
            'Sel berawalan = harus dilucuti sebelum masuk berkas.');
    }

    public function test_ekspor_memakai_bom_utf8_supaya_excel_tidak_merusak_teks(): void
    {
        $this->kiriman(['isi' => 'Terima kasih 🙏 sudah berbelanja']);

        $isi = $this->actingAs(User::factory()->pemilik()->create())
            ->get('/riwayat/ekspor')
            ->assertOk()
            ->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $isi);
        $this->assertStringContainsString('🙏', $isi);
    }

    public function test_halaman_kosong_tetap_terbuka_tanpa_satu_pun_kiriman(): void
    {
        $props = $this->props('/riwayat');

        $this->assertSame(0, $props['riwayat']['total']);
        $this->assertSame([], $props['riwayat']['data']);
    }

    /**
     * PENJAGA WIRING. Halaman ini dirakit terpisah dari rutenya, jadi selama
     * routes/web.php belum memuat grup riwayat, tes ini melewat dengan pesan
     * yang menyebut apa yang kurang — bukan gagal karena pekerjaan orang lain.
     *
     * Begitu wiring mendarat, ia berubah menjadi penjaga sungguhan: rute yang
     * ada tapi lupa dipasangi `akses:riwayat` akan membuatnya merah.
     */
    public function test_rute_riwayat_terpasang_beserta_penjaganya(): void
    {
        if (! Route::has('riwayat.index')) {
            $this->markTestSkipped(
                'Rute riwayat belum dipasang di routes/web.php — lihat instruksi wiring. '
                .'Sampai itu terpasang, halaman Riwayat hanya hidup di dalam tes: '
                .'menu sidebar tidak menampilkannya dan /riwayat menjawab 404.'
            );
        }

        $this->assertTrue(Route::has('riwayat.ekspor'),
            'Rute riwayat.index ada tapi riwayat.ekspor tidak — tombol Unduh CSV akan menjawab 404.');

        $this->assertContains('akses:riwayat',
            Route::getRoutes()->getByName('riwayat.index')->gatherMiddleware(),
            'Grup rute riwayat harus dijaga akses:riwayat, bukan sekadar auth.');

        $this->assertContains('akses:riwayat',
            Route::getRoutes()->getByName('riwayat.ekspor')->gatherMiddleware(),
            'Ekspor memuat isi pesan dan nomor orang — penjaganya tidak boleh lebih longgar dari halamannya.');
    }
}
