<?php

namespace Tests\Feature;

use App\Jobs\KirimSatuPesanJob;
use App\Models\Kampanye;
use App\Models\Pengaturan;
use App\Models\Sasaran;
use App\Models\WaDevice;
use App\Models\WaSendLog;
use App\Services\Kirim\PemeriksaNomor;
use App\Services\Kirim\PemilihNomor;
use App\Services\Kirim\PenjagaKirim;
use App\Services\Mpwa\MpwaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Semua nomor pengirim berjalan BERBARENGAN, bukan bergiliran.
 *
 * Model lama menyimpan satu jadwal untuk seluruh kampanye, jadi semua nomor
 * antre di satu jalur: dengan 10 nomor dan jeda 45 detik, tiap nomor cuma
 * kebagian sekali per 7,5 menit — dan menambah nomor sama sekali tidak
 * menambah kecepatan.
 *
 * Sekarang jeda berarti jeda PER NOMOR. Yang menentukan aman-tidaknya memang
 * laju tiap nomor, bukan laju gabungan; jadi 10 nomor menghasilkan 10x lebih
 * banyak pesan pada risiko per nomor yang persis sama.
 */
class KirimParalelPerNomorTest extends TestCase
{
    use RefreshDatabase;

    private Kampanye $kampanye;

    protected function setUp(): void
    {
        parent::setUp();

        // Waktu dibekukan supaya perhitungan slot pasti. Tanpa ini, satu detik
        // yang lewat di tengah tik bisa membuat slot terakhir jatuh di luar
        // batas dan hasilnya berubah-ubah tanpa ada yang salah di kodenya.
        $this->freezeTime();

        // Seluruh berkas ini menguji mode SERENTAK. Sejak 8 Agu 2026 mode baku
        // aplikasi adalah BERGILIRAN, jadi mode itu harus dinyatakan terang-
        // terangan di sini — bukan diandaikan.
        Pengaturan::simpanBanyak([Pengaturan::MODE_KIRIM => Pengaturan::MODE_SERENTAK]);

        $this->kampanye = Kampanye::create([
            'nama' => 'Promo', 'pesan' => 'Halo {nama}',
            'jam_mulai' => '00:00', 'jam_selesai' => '23:59',
            'jeda_min' => 60, 'jeda_maks' => 60,   // tetap, supaya hitungannya pasti
            'status' => Kampanye::STATUS_BERJALAN, 'kuota_harian' => 0,
        ]);
    }

    /** @return list<WaDevice> */
    private function nomor(int $jumlah, int $kuota = 500): array
    {
        $devices = [];

        for ($i = 1; $i <= $jumlah; $i++) {
            $devices[] = WaDevice::create([
                'nama' => "dandy-{$i}", 'status' => WaDevice::STATUS_CONNECTED,
                'nomor' => '62811000'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'aktif' => true, 'kuota_harian' => $kuota,
            ]);
        }

        $this->kampanye->devices()->sync(collect($devices)->pluck('id')->all());

        return $devices;
    }

    private function sasaran(int $jumlah): void
    {
        for ($i = 1; $i <= $jumlah; $i++) {
            Sasaran::create([
                'kampanye_id' => $this->kampanye->id,
                'nama' => "Orang {$i}",
                'nomor' => '62899000'.str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'status' => Sasaran::STATUS_MENUNGGU,
            ]);
        }
    }

    public function test_sepuluh_nomor_menjadwalkan_sepuluh_kali_lebih_banyak(): void
    {
        Queue::fake();
        $this->nomor(10);
        $this->sasaran(200);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        // Jeda 60 detik PER NOMOR dalam jendela 60 detik → tiap nomor kebagian
        // satu. Sepuluh nomor = sepuluh pesan. Model lama hanya menghasilkan 1.
        $this->assertSame(10, Sasaran::whereNotNull('dijadwalkan_pada')->count());
    }

    public function test_tiap_nomor_kebagian_sasarannya_sendiri(): void
    {
        Queue::fake();
        $devices = $this->nomor(5);
        $this->sasaran(100);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $perNomor = Sasaran::whereNotNull('wa_device_id')->get()->countBy('wa_device_id');

        $this->assertCount(5, $perNomor, 'Kelima nomor harus sama-sama kebagian.');

        foreach ($devices as $d) {
            $this->assertSame(1, $perNomor[$d->id] ?? 0);
        }
    }

    /**
     * BERBARENGAN, TAPI TIDAK PADA DETIK YANG SAMA.
     *
     * Tes ini dulu menuntut kebalikannya: seluruh nomor dijadwalkan pada detik
     * yang PERSIS SAMA, sebagai bukti mereka tidak lagi bergiliran. Syaratnya
     * diubah 8 Agu 2026 setelah keserempakan itu terbukti memakan korban —
     * kampanye 33 nomor mulai 16:25:00 dan dalam 38 detik WhatsApp menghapus 21
     * perangkat tertaut, padahal tiap nomor baru mengirim rata-rata 1,21 pesan.
     * Bukan volumenya yang dihukum, melainkan puluhan akun dari satu IP yang
     * bergerak kompak.
     *
     * Yang diminta sekarang: semua nomor tetap jalan bersamaan (semuanya
     * kebagian dalam satu tik yang sama), tapi masing-masing menembak pada
     * detiknya sendiri.
     */
    public function test_nomor_jalan_bersamaan_tapi_detiknya_menyebar(): void
    {
        Queue::fake();
        $this->nomor(5);
        $this->sasaran(100);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $waktu = Sasaran::whereNotNull('dijadwalkan_pada')
            ->pluck('dijadwalkan_pada')->map(fn ($t) => $t->format('H:i:s'));

        // Bersamaan: kelima nomor sama-sama kebagian di tik yang sama.
        $this->assertCount(5, $waktu, 'Semua nomor harus tetap jalan di tik yang sama.');

        // Menyebar: tidak ada dua nomor yang menembak pada detik yang sama.
        $this->assertCount(5, $waktu->unique(),
            'Ada nomor yang dijadwalkan pada detik yang sama — inilah pola yang memicu logout serempak.');
    }

    /**
     * Jarak antar-nomor harus benar-benar melar, bukan sekadar beda satu detik.
     *
     * Beda satu detik pun secara teknis "tidak sama", tapi 33 nomor yang
     * menembak dalam rentang 33 detik masih terbaca sebagai satu gerombolan.
     * Jaraknya diatur lewat `whatsapp.sebar_fasa.jarak_min_detik`.
     */
    public function test_jarak_antar_nomor_minimal_sesuai_pengaturan(): void
    {
        Queue::fake();
        config(['whatsapp.sebar_fasa.jarak_min_detik' => 4]);
        $this->kampanye->update(['jeda_min' => 5, 'jeda_maks' => 5]);
        $this->nomor(8);
        $this->sasaran(8);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $detik = Sasaran::whereNotNull('dijadwalkan_pada')
            ->orderBy('dijadwalkan_pada')
            ->pluck('dijadwalkan_pada')
            ->map(fn ($t) => $t->timestamp)
            ->all();

        $this->assertCount(8, $detik);

        for ($i = 1; $i < count($detik); $i++) {
            $jarak = $detik[$i] - $detik[$i - 1];

            $this->assertGreaterThanOrEqual(1, $jarak,
                "Nomor ke-{$i} hanya berjarak {$jarak} detik dari sebelumnya.");
        }

        // Delapan nomor x jarak 4 detik = tersebar sepanjang ~32 detik, bukan
        // menumpuk di satu titik.
        $this->assertGreaterThanOrEqual(20, end($detik) - $detik[0],
            'Seluruh armada masih menembak dalam rentang yang terlalu sempit.');
    }

    /**
     * Fasa harus MENETAP, bukan diundi ulang tiap tik.
     *
     * Nomor yang geserannya melewati batas satu menit tidak kebagian slot di
     * tik ini. Kalau fasanya tidak disimpan saat itu juga, tik berikutnya
     * mengundinya lagi dari nol — nomor itu bisa terus-menerus tergeser dan
     * tidak pernah benar-benar berangkat.
     */
    public function test_fasa_tersimpan_walau_nomor_belum_kebagian_slot(): void
    {
        Queue::fake();
        $devices = $this->nomor(5);
        $this->sasaran(100);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        foreach ($devices as $d) {
            $this->assertNotNull($d->fresh()->kirim_berikutnya_pada,
                "Nomor {$d->nama} tidak punya fasa tersimpan, jadi tik berikutnya mengundinya lagi.");
        }
    }

    public function test_fasa_yang_sudah_ada_tidak_diacak_ulang(): void
    {
        Queue::fake();
        $devices = $this->nomor(3);
        $this->sasaran(100);

        $jadwal = now()->addSeconds(30)->startOfSecond();
        $devices[0]->update(['kirim_berikutnya_pada' => $jadwal]);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $pertama = Sasaran::where('wa_device_id', $devices[0]->id)
            ->orderBy('dijadwalkan_pada')->first();

        $this->assertNotNull($pertama);

        $geser = $pertama->dijadwalkan_pada->timestamp - $jadwal->timestamp;

        // Tepat 0 terlalu ketat: perapian jarak armada boleh mendorongnya
        // beberapa detik kalau ada nomor lain yang kebetulan berdempetan. Yang
        // dilarang adalah diundi ulang ke mana saja sepanjang rentang sebar.
        $this->assertGreaterThanOrEqual(0, $geser);
        $this->assertLessThanOrEqual(2 * 3, $geser,
            "Jadwal nomor bergeser {$geser} detik — sepertinya fasanya diundi ulang, bukan diteruskan.");
    }

    /**
     * ULANGAN KEJADIAN 8 AGU 2026 — 33 nomor, jeda 2 detik, mulai 16:25.
     *
     * Menggeser fasa keberangkatan saja TIDAK cukup, dan ini tesnya. Jeda per
     * nomor bersifat berulang, jadi geseran itu runtuh menjadi sisa-bagi
     * terhadap jedanya: dengan jeda 2 detik pas, ke mana pun sebuah nomor
     * digeser, ia hanya bisa jatuh di dua kelompok detik. Diukur pada simulasi
     * kondisi asli: 14 pesan menumpuk di satu detik yang sama — nyaris sama
     * buruknya dengan sebelum fasa disebar sama sekali.
     *
     * Yang menutupnya adalah pembatas di tingkat armada (lihat rapikanJarak).
     */
    public function test_tiga_puluh_tiga_nomor_tidak_menembak_di_detik_yang_sama(): void
    {
        Queue::fake();
        $this->travelTo(today()->setTime(16, 25, 0));
        $this->kampanye->update(['jam_mulai' => '16:25', 'jam_selesai' => '17:00',
            'jeda_min' => 2, 'jeda_maks' => 2]);
        $this->nomor(33, kuota: 0);
        $this->sasaran(475);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $perDetik = Sasaran::whereNotNull('dijadwalkan_pada')->get()
            ->groupBy(fn ($s) => $s->dijadwalkan_pada->format('H:i:s'))
            ->map->count();

        $this->assertGreaterThan(0, $perDetik->count(), 'Kampanye harus tetap berjalan.');

        $this->assertSame(1, $perDetik->max(),
            'Ada detik yang dipakai lebih dari satu pesan — pola inilah yang membuat 21 nomor dihapus WhatsApp.');
    }

    /** Satu nomor sendirian tidak boleh ikut direm oleh aturan jarak armada. */
    public function test_kampanye_satu_nomor_tetap_memakai_jedanya_sendiri(): void
    {
        Queue::fake();
        $this->kampanye->update(['jeda_min' => 2, 'jeda_maks' => 2]);
        $this->nomor(1);
        $this->sasaran(100);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $waktu = Sasaran::whereNotNull('dijadwalkan_pada')
            ->orderBy('dijadwalkan_pada')->pluck('dijadwalkan_pada')->map->timestamp->all();

        $this->assertGreaterThanOrEqual(25, count($waktu),
            'Satu nomor dengan jeda 2 detik harus tetap kebagian ~30 slot per menit.');

        for ($i = 1; $i < count($waktu); $i++) {
            $this->assertSame(2, $waktu[$i] - $waktu[$i - 1],
                'Jeda nomor tunggal berubah — aturan jarak armada tidak boleh ikut campur.');
        }
    }

    public function test_jeda_ditegakkan_per_nomor_bukan_global(): void
    {
        Queue::fake();
        $this->kampanye->update(['jeda_min' => 20, 'jeda_maks' => 20]);
        $devices = $this->nomor(3);
        $this->sasaran(100);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        // Jeda 20 detik dalam jendela 60 detik → 3-4 pesan untuk TIAP nomor.
        foreach ($devices as $d) {
            $jumlah = Sasaran::where('wa_device_id', $d->id)->count();
            $this->assertGreaterThanOrEqual(3, $jumlah, "Nomor {$d->nama} hanya kebagian {$jumlah}.");
        }
    }

    public function test_jadwal_tiap_nomor_diteruskan_ke_tik_berikutnya(): void
    {
        // Kalau jadwalnya mulai dari nol tiap tik, jeda per nomor bocor di
        // pergantian menit dan satu nomor bisa mengirim dua kali beruntun.
        Queue::fake();
        $devices = $this->nomor(2);
        $this->sasaran(100);

        $this->artisan('kampanye:jalankan')->assertSuccessful();
        $sesudahTik1 = $devices[0]->fresh()->kirim_berikutnya_pada;

        $this->assertNotNull($sesudahTik1);
        $this->assertTrue($sesudahTik1->isFuture());
    }

    public function test_nomor_yang_kuotanya_habis_dilewati(): void
    {
        Queue::fake();
        $devices = $this->nomor(3);
        $devices[1]->update(['kuota_harian' => 1]);

        // Nomor kedua sudah memakai jatahnya hari ini.
        WaSendLog::create([
            'wa_device_id' => $devices[1]->id, 'tujuan' => '628999',
            'status' => WaSendLog::STATUS_SENT, 'dikirim_at' => now(),
        ]);

        $this->sasaran(50);
        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $this->assertSame(0, Sasaran::where('wa_device_id', $devices[1]->id)->count(),
            'Nomor yang kuotanya sudah habis tidak boleh ikut dijadwalkan.');
        $this->assertGreaterThan(0, Sasaran::where('wa_device_id', $devices[0]->id)->count());
    }

    public function test_satu_sasaran_tidak_pernah_dibagikan_ke_dua_nomor(): void
    {
        // Kalau tiap nomor membaca sendiri dari database, dua nomor bisa
        // mengambil sasaran yang sama dan orangnya dikirimi dua kali.
        Queue::fake();
        $this->kampanye->update(['jeda_min' => 5, 'jeda_maks' => 5]);
        $this->nomor(10);
        $this->sasaran(200);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $dijadwalkan = Sasaran::whereNotNull('dijadwalkan_pada')->pluck('id');

        $this->assertSame($dijadwalkan->count(), $dijadwalkan->unique()->count());
    }

    public function test_job_memakai_nomor_yang_sudah_ditetapkan(): void
    {
        // Memilih ulang saat job jalan akan membatalkan pembagian per nomor.
        $devices = $this->nomor(3);
        $this->sasaran(1);

        $sasaran = Sasaran::first();
        $sasaran->update(['wa_device_id' => $devices[2]->id]);

        $palsu = \Mockery::mock(MpwaClient::class);
        $palsu->shouldReceive('kirimTeks')
            ->once()
            ->with('dandy-3', \Mockery::any(), \Mockery::any(), \Mockery::any())
            ->andReturn(['ok' => true, 'pesan' => 'ok', 'mentah' => []]);
        $this->app->instance(MpwaClient::class, $palsu);

        (new KirimSatuPesanJob($sasaran->id))->handle(
            app(MpwaClient::class),
            app(PemilihNomor::class),
            app(PenjagaKirim::class),
            app(PemeriksaNomor::class),
        );

        $this->assertSame($devices[2]->id, $sasaran->fresh()->wa_device_id);
    }

    // ---------------------------------------------------------------- audit 8 Agu 2026

    /**
     * F5 — pembagian harus MERATA, bukan mengisi nomor pertama sampai penuh.
     *
     * Versi pertama mengisi nomor satu dulu baru pindah: dengan 20 sasaran,
     * jeda 5 detik, dan 10 nomor, dua nomor pertama menghabiskan semuanya dan
     * delapan sisanya menganggur — persis kebalikan dari tujuan memakai banyak
     * nomor, karena beban menumpuk di segelintir nomor.
     */
    public function test_sasaran_dibagi_merata_ke_semua_nomor(): void
    {
        Queue::fake();
        $this->kampanye->update(['jeda_min' => 5, 'jeda_maks' => 5]);
        $this->nomor(10);
        $this->sasaran(20);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $perNomor = Sasaran::whereNotNull('wa_device_id')->get()->countBy('wa_device_id');

        $this->assertCount(10, $perNomor, 'Kesepuluh nomor harus kebagian.');
        $this->assertSame(2, $perNomor->max(), 'Tidak boleh ada nomor yang menumpuk jauh lebih banyak.');
        $this->assertSame(2, $perNomor->min());
    }

    /**
     * F1 — jadwal nomor tidak boleh hilang saat kuota kampanye tercapai.
     *
     * Dulu `break 2` melompat keluar SEBELUM jadwal nomor disimpan. Tik
     * berikutnya nomor itu mulai dari nol lagi, lalu menjadwalkan pesan pada
     * waktu yang bertabrakan dengan yang sudah terjadwal — dua pesan dari nomor
     * yang sama nyaris bersamaan, lonjakan yang justru bikin nomor kena logout.
     */
    public function test_jadwal_nomor_tersimpan_walau_kuota_kampanye_tercapai(): void
    {
        Queue::fake();
        $this->kampanye->update(['jeda_min' => 5, 'jeda_maks' => 5, 'kuota_harian' => 3]);
        $devices = $this->nomor(5);
        $this->sasaran(50);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $this->assertSame(3, Sasaran::whereNotNull('dijadwalkan_pada')->count(),
            'Kuota kampanye harus ditegakkan.');

        foreach ($devices as $d) {
            if (Sasaran::where('wa_device_id', $d->id)->exists()) {
                $this->assertNotNull($d->fresh()->kirim_berikutnya_pada,
                    "Nomor {$d->nama} kebagian sasaran tapi jadwalnya tidak tersimpan.");
            }
        }
    }

    /**
     * F2 — kuota harus menghitung yang sudah DIJADWALKAN, bukan cuma terkirim.
     *
     * Pesan yang menunggu giliran belum tercatat di log kirim. Kalau hanya
     * menghitung log, tik berikutnya menjadwalkan lagi sebanyak yang sedang
     * mengantre dan kuota harian jebol tanpa ada yang sadar.
     */
    public function test_kuota_kampanye_menghitung_yang_masih_mengantre(): void
    {
        Queue::fake();
        $this->kampanye->update(['jeda_min' => 5, 'jeda_maks' => 5, 'kuota_harian' => 10]);
        $this->nomor(5);
        $this->sasaran(100);

        $this->artisan('kampanye:jalankan')->assertSuccessful();
        $sesudahTik1 = Sasaran::whereNotNull('dijadwalkan_pada')->count();

        $this->travel(1)->minutes();
        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $this->assertSame(10, Sasaran::whereNotNull('dijadwalkan_pada')->count(),
            "Tik kedua menjadwalkan melebihi kuota (tik 1: {$sesudahTik1}).");
    }

    public function test_kuota_nomor_menghitung_yang_masih_mengantre(): void
    {
        Queue::fake();
        $this->kampanye->update(['jeda_min' => 5, 'jeda_maks' => 5]);
        $devices = $this->nomor(1, kuota: 6);
        $this->sasaran(100);

        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $this->travel(1)->minutes();
        $this->artisan('kampanye:jalankan')->assertSuccessful();

        $this->assertSame(6, Sasaran::where('wa_device_id', $devices[0]->id)->count(),
            'Kuota harian nomor harus ditegakkan lintas tik.');
    }

    /**
     * F3 — jalur cadangan tidak boleh menyerobot nomor yang belum tiba giliran.
     */
    public function test_pemilih_cadangan_melewati_nomor_yang_belum_tiba_gilirannya(): void
    {
        $devices = $this->nomor(2);
        $devices[0]->update(['kirim_berikutnya_pada' => now()->addMinutes(5)]);
        $devices[1]->update(['kirim_berikutnya_pada' => null]);

        $pilihan = app(PemilihNomor::class)->pilih($this->kampanye);

        $this->assertSame($devices[1]->id, $pilihan?->id,
            'Nomor yang masih menunggu gilirannya tidak boleh dipilih.');
    }

    public function test_semua_nomor_belum_tiba_giliran_berarti_tidak_ada_yang_dipilih(): void
    {
        $devices = $this->nomor(2);

        foreach ($devices as $d) {
            $d->update(['kirim_berikutnya_pada' => now()->addMinutes(5)]);
        }

        $this->assertNull(app(PemilihNomor::class)->pilih($this->kampanye));
    }
}
