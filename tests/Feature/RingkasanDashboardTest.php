<?php

namespace Tests\Feature;

use App\Http\Controllers\DashboardController;
use App\Models\Kampanye;
use App\Models\Percakapan;
use App\Models\Sasaran;
use App\Models\User;
use App\Models\WaDevice;
use App\Models\WaSendLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Angka di dashboard harus benar, bukan sekadar tampil.
 *
 * Dashboard yang salah hitung lebih berbahaya daripada dashboard kosong: orang
 * mengambil keputusan dari angka itu ("nomor masih longgar, tambah kampanye")
 * dan baru sadar keliru setelah nomornya kena batas.
 *
 * Yang diuji di sini adalah HITUNGANNYA, bukan tata letaknya — sesuai
 * .claude/rules/testing.md: uji perilaku, jangan uji rincian implementasi.
 */
class RingkasanDashboardTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Rute `/dashboard` tinggal di routes/web.php — berkas yang dipegang agen
     * lain, jadi tidak boleh disentuh dari sini. Selama ia masih berupa closure
     * yang me-render halaman kosong, tes ini memasang controllernya sendiri
     * dengan rantai middleware yang SAMA supaya angka yang diuji benar-benar
     * angka yang akan dilihat pengguna.
     *
     * Begitu wiring aslinya terpasang, penjaga ini otomatis tidak berbuat apa-
     * apa dan tes berjalan lewat rute yang sesungguhnya.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // RUTENYA DITUNTUT ADA, TIDAK LAGI DIDAFTARKAN SENDIRI.
        //
        // Versi sebelumnya memasang rute dashboard sendiri kalau routes/web.php
        // belum menunjuk DashboardController — dan rute buatan tes itu menimpa
        // yang asli, sehingga seluruh kelas ini lulus lewat rute palsu. Akibatnya
        // CI hijau sementara pengguna yang membuka /dashboard mendapat halaman
        // KOSONG tanpa satu pun galat: seluruh props undefined, jadi setiap
        // penjaga `armada && ...` bernilai falsy dan tidak ada kartu digambar.
        $rute = Route::getRoutes()->getByName('dashboard');

        $this->assertNotNull($rute, 'Rute dashboard belum terdaftar.');
        $this->assertStringStartsWith(DashboardController::class, (string) $rute->getActionName(),
            'Rute dashboard masih closure — DashboardController belum dipasang di routes/web.php.');
    }

    /**
     * `status_gerbang` TIDAK ada di `$fillable` WaDevice — dan memang tidak
     * boleh ada, karena kolom itu milik gerbang. Diisi paksa di sini supaya tes
     * bisa memasang keadaan yang di produksi ditulis proses Node.
     */
    private function nomor(
        string $nama,
        string $status,
        ?string $klaimGerbang = null,
        bool $aktif = true,
        int $kuota = 0,
        ?Carbon $terakhirTerhubung = null,
    ): WaDevice {
        $device = WaDevice::create([
            'nama' => $nama,
            'status' => $status,
            'aktif' => $aktif,
            'kuota_harian' => $kuota,
            'terakhir_terhubung_at' => $terakhirTerhubung,
        ]);

        $device->forceFill(['status_gerbang' => $klaimGerbang])->save();

        return $device;
    }

    private function catatKirim(WaDevice $device, string $status, Carbon $pada): WaSendLog
    {
        return WaSendLog::create([
            'wa_device_id' => $device->id,
            'tujuan' => '628123456789',
            'status' => $status,
            'dikirim_at' => $pada,
        ]);
    }

    private function props(?User $pengguna = null, string $url = '/dashboard'): array
    {
        $response = $this->actingAs($pengguna ?? User::factory()->pemilik()->create())->get($url);

        $response->assertOk();

        return $response->viewData('page')['props'];
    }

    public function test_rekap_armada_memisahkan_tersambung_terputus_dan_diblokir(): void
    {
        $this->nomor('aktif-tersambung', WaDevice::STATUS_CONNECTED, 'Connected');
        $this->nomor('mati-tapi-tersambung', WaDevice::STATUS_CONNECTED, 'Connected', aktif: false);
        $this->nomor('terputus', WaDevice::STATUS_DISCONNECTED, 'Disconnect');
        $this->nomor('diblokir', WaDevice::STATUS_BANNED, 'Disconnect');
        $this->nomor('belum-ditautkan', WaDevice::STATUS_PENDING);

        $armada = $this->props()['armada'];

        $this->assertSame(5, $armada['total']);
        $this->assertSame(2, $armada['status'][WaDevice::STATUS_CONNECTED]);
        $this->assertSame(1, $armada['status'][WaDevice::STATUS_DISCONNECTED]);
        $this->assertSame(1, $armada['status'][WaDevice::STATUS_BANNED]);
        $this->assertSame(1, $armada['status'][WaDevice::STATUS_PENDING]);

        // Nomor tersambung yang dimatikan tidak akan pernah dipilih pengirim,
        // jadi tidak boleh dihitung sebagai kapasitas.
        $this->assertSame(4, $armada['aktif']);
        $this->assertSame(1, $armada['siap_kirim']);
    }

    public function test_klaim_gerbang_tidak_disamakan_dengan_vonis_aplikasi(): void
    {
        // Gerbang bilang hidup, aplikasi bilang mati — dan sebaliknya. Inilah
        // keadaan yang muncul saat `nomor:selaraskan` berhenti jalan.
        $this->nomor('gerbang-bilang-hidup', WaDevice::STATUS_DISCONNECTED, 'Connected');
        $this->nomor('gerbang-bilang-mati', WaDevice::STATUS_CONNECTED, 'Disconnect');
        $this->nomor('sepakat', WaDevice::STATUS_CONNECTED, 'Connected');

        // Gerbang belum pernah melapor. Ini BUKAN "terputus", dan menghitungnya
        // sebagai perbedaan pendapat akan menyalakan alarm untuk seluruh armada
        // tiap kali kolomnya masih kosong.
        $this->nomor('belum-dilapor', WaDevice::STATUS_CONNECTED);

        $armada = $this->props()['armada'];

        $this->assertSame(2, $armada['beda_pendapat']);
        $this->assertSame(1, $armada['klaim_gerbang']['belum_lapor']);
        $this->assertSame(2, $armada['klaim_gerbang']['terhubung']);
        $this->assertSame(1, $armada['klaim_gerbang']['terputus']);
    }

    public function test_klaim_gerbang_dibaca_tanpa_peduli_huruf_besar_kecil(): void
    {
        // MySQL memakai kolasi case-insensitive, SQLite tidak. Kalau
        // perbandingannya dilakukan di SQL, tes dan produksi memberi jawaban
        // berbeda untuk baris yang sama persis.
        $this->nomor('huruf-kecil', WaDevice::STATUS_CONNECTED, 'connected');
        $this->nomor('huruf-besar', WaDevice::STATUS_CONNECTED, 'CONNECTED');

        $armada = $this->props()['armada'];

        $this->assertSame(2, $armada['klaim_gerbang']['terhubung']);
        $this->assertSame(0, $armada['beda_pendapat']);
    }

    public function test_nomor_yang_baru_tumbang_diurutkan_dari_yang_paling_baru(): void
    {
        $this->nomor('lama-mati', WaDevice::STATUS_DISCONNECTED, 'Disconnect',
            terakhirTerhubung: now()->subDays(3));
        $this->nomor('baru-mati', WaDevice::STATUS_DISCONNECTED, 'Disconnect',
            terakhirTerhubung: now()->subMinutes(10));
        $this->nomor('sehat', WaDevice::STATUS_CONNECTED, 'Connected');
        $this->nomor('belum-pernah', WaDevice::STATUS_PENDING);

        $tumbang = $this->props()['armada']['baru_tumbang'];

        $this->assertSame(['baru-mati', 'lama-mati'], array_column($tumbang, 'nama'));
    }

    public function test_pemakaian_kuota_hanya_menghitung_kirim_sukses_hari_ini(): void
    {
        $device = $this->nomor('pengirim', WaDevice::STATUS_CONNECTED, 'Connected', kuota: 10);

        $this->catatKirim($device, WaSendLog::STATUS_SENT, now());
        $this->catatKirim($device, WaSendLog::STATUS_SENT, now()->subHour());
        $this->catatKirim($device, WaSendLog::STATUS_SENT, now()->subHours(2));
        $this->catatKirim($device, WaSendLog::STATUS_SENT, now()->subHours(3));

        // Yang gagal tidak memotong kuota, dan kiriman kemarin bukan urusan
        // jatah hari ini.
        $this->catatKirim($device, WaSendLog::STATUS_FAILED, now());
        $this->catatKirim($device, WaSendLog::STATUS_SENT, now()->subDay());

        $kuota = $this->props()['kuota'];
        $baris = $kuota['nomor'][0];

        $this->assertSame(4, $baris['terpakai']);
        $this->assertSame(6, $baris['sisa']);
        $this->assertSame(40, $baris['persen']);
        $this->assertSame(4, $kuota['terpakai_hari_ini']);

        // Pagar terhadap kedua hitungan berpisah jalan: dashboard memakai satu
        // query beragregat demi menghindari N+1, sedangkan mesin kirim memakai
        // WaDevice::terpakaiHariIni(). Keduanya WAJIB sepakat — kalau tidak,
        // layar bilang masih longgar sementara pengirim sudah menolak.
        $this->assertSame($device->terpakaiHariIni(), $baris['terpakai']);
    }

    public function test_kuota_nol_dilaporkan_tanpa_batas_bukan_nol_sisa(): void
    {
        $device = $this->nomor('bebas', WaDevice::STATUS_CONNECTED, 'Connected', kuota: 0);
        $this->catatKirim($device, WaSendLog::STATUS_SENT, now());

        $baris = $this->props()['kuota']['nomor'][0];

        $this->assertSame(1, $baris['terpakai']);
        $this->assertNull($baris['sisa']);
        $this->assertNull($baris['persen']);
        $this->assertTrue($this->props()['kuota']['ada_tanpa_batas']);
    }

    public function test_nomor_yang_mepet_dan_yang_habis_dihitung_terpisah(): void
    {
        $mepet = $this->nomor('mepet', WaDevice::STATUS_CONNECTED, 'Connected', kuota: 5);
        foreach (range(1, 4) as $ignored) {
            $this->catatKirim($mepet, WaSendLog::STATUS_SENT, now());
        }

        $habis = $this->nomor('habis', WaDevice::STATUS_CONNECTED, 'Connected', kuota: 2);
        foreach (range(1, 2) as $ignored) {
            $this->catatKirim($habis, WaSendLog::STATUS_SENT, now());
        }

        $longgar = $this->nomor('longgar', WaDevice::STATUS_CONNECTED, 'Connected', kuota: 100);
        $this->catatKirim($longgar, WaSendLog::STATUS_SENT, now());

        $kuota = $this->props()['kuota'];

        $this->assertSame(1, $kuota['mepet']);
        $this->assertSame(1, $kuota['habis']);
        $this->assertSame(7, $kuota['terpakai_hari_ini']);
        $this->assertSame(107, $kuota['kapasitas_hari_ini']);

        // Yang paling tertekan tampil paling atas — itu inti daftarnya.
        $this->assertSame('habis', $kuota['nomor'][0]['nama']);
        $this->assertSame('mepet', $kuota['nomor'][1]['nama']);
    }

    public function test_grafik_kiriman_memisahkan_berhasil_dan_gagal_per_hari(): void
    {
        $device = $this->nomor('pengirim', WaDevice::STATUS_CONNECTED, 'Connected');

        $this->catatKirim($device, WaSendLog::STATUS_SENT, now());
        $this->catatKirim($device, WaSendLog::STATUS_SENT, now());
        $this->catatKirim($device, WaSendLog::STATUS_SENT, now());
        $this->catatKirim($device, WaSendLog::STATUS_FAILED, now());

        $this->catatKirim($device, WaSendLog::STATUS_SENT, now()->subDays(2));
        $this->catatKirim($device, WaSendLog::STATUS_INVALID_NUMBER, now()->subDays(2));

        // Di luar rentang 7 hari — tidak boleh ikut terhitung.
        $this->catatKirim($device, WaSendLog::STATUS_SENT, now()->subDays(10));

        $kirim = $this->props(url: '/dashboard?hari=7')['kirim'];

        // Hari tanpa kiriman tetap digambar, kalau tidak sumbu waktunya
        // memampat dan jeda terlihat seperti pengiriman yang lancar.
        $this->assertCount(7, $kirim['hari']);
        $this->assertSame(4, $kirim['total_berhasil']);
        $this->assertSame(2, $kirim['total_gagal']);

        $hariIni = $kirim['hari'][6];
        $this->assertSame(now()->toDateString(), $hariIni['tanggal']);
        $this->assertSame(3, $hariIni['berhasil']);
        $this->assertSame(1, $hariIni['gagal']);

        $duaHariLalu = $kirim['hari'][4];
        $this->assertSame(1, $duaHariLalu['berhasil']);
        $this->assertSame(1, $duaHariLalu['gagal']);

        // Sebab kegagalan dipisah supaya "gagal" tidak jadi satu kotak gelap
        // yang tak bisa ditindaklanjuti.
        // Urutan kuncinya mengikuti urutan baris dari database dan tidak
        // dijanjikan apa pun, jadi yang diuji isinya — bukan susunannya.
        $this->assertEqualsCanonicalizing(
            [WaSendLog::STATUS_FAILED => 1, WaSendLog::STATUS_INVALID_NUMBER => 1],
            $kirim['rincian_gagal'],
        );
    }

    public function test_rentang_hari_hanya_menerima_pilihan_yang_disediakan(): void
    {
        // Angka bebas dari query string berarti siapa pun bisa menyuruh halaman
        // ini menyusun ratusan ribu baris tanggal lewat satu tautan.
        $this->assertCount(14, $this->props(url: '/dashboard?hari=99999')['kirim']['hari']);
        $this->assertCount(14, $this->props(url: '/dashboard?hari=nol')['kirim']['hari']);
        $this->assertCount(30, $this->props(url: '/dashboard?hari=30')['kirim']['hari']);
    }

    public function test_kampanye_berjalan_beserta_progresnya(): void
    {
        $berjalan = Kampanye::create([
            'nama' => 'Promo Agustus',
            'pesan' => 'Halo',
            'status' => Kampanye::STATUS_BERJALAN,
        ]);

        foreach (['terkirim', 'terkirim', 'gagal', 'menunggu', 'menunggu'] as $i => $status) {
            Sasaran::create([
                'kampanye_id' => $berjalan->id,
                'nomor' => '62812000000'.$i,
                'status' => $status,
            ]);
        }

        $dijeda = Kampanye::create([
            'nama' => 'Promo Juli',
            'pesan' => 'Halo',
            'status' => Kampanye::STATUS_JEDA,
            'alasan_jeda' => 'Gagal 5 kali beruntun.',
        ]);

        // Yang sudah selesai bukan lagi urusan hari ini.
        Kampanye::create([
            'nama' => 'Promo Juni',
            'pesan' => 'Halo',
            'status' => Kampanye::STATUS_SELESAI,
        ]);

        $kampanye = $this->props()['kampanye'];

        $this->assertSame(1, $kampanye['berjalan']);
        $this->assertSame(1, $kampanye['jeda']);
        $this->assertCount(2, $kampanye['daftar']);

        // Yang benar-benar jalan didahulukan.
        $baris = $kampanye['daftar'][0];
        $this->assertSame($berjalan->id, $baris['id']);
        $this->assertSame(5, $baris['total']);
        $this->assertSame(2, $baris['terkirim']);
        $this->assertSame(1, $baris['gagal']);
        $this->assertSame(2, $baris['menunggu']);

        // Alasan jeda ikut, karena kampanye bisa dijeda sendiri oleh circuit
        // breaker dan tanpa itu ia tampak berhenti tanpa sebab.
        $this->assertSame('Gagal 5 kali beruntun.', $kampanye['daftar'][1]['alasan_jeda']);
    }

    public function test_percakapan_belum_dibaca_dihitung_per_pesan_dan_per_percakapan(): void
    {
        $device = $this->nomor('penerima', WaDevice::STATUS_CONNECTED, 'Connected');

        Percakapan::create([
            'wa_device_id' => $device->id,
            'nomor' => '628111',
            'belum_dibaca' => 2,
            'pesan_terakhir_pada' => now()->subMinutes(5),
        ]);
        Percakapan::create([
            'wa_device_id' => $device->id,
            'nomor' => '628222',
            'belum_dibaca' => 5,
            'pesan_terakhir_pada' => now(),
        ]);
        Percakapan::create([
            'wa_device_id' => $device->id,
            'nomor' => '628333',
            'belum_dibaca' => 0,
            'pesan_terakhir_pada' => now(),
        ]);

        $inbox = $this->props()['inbox'];

        $this->assertSame(7, $inbox['pesan']);
        $this->assertSame(2, $inbox['percakapan']);
        $this->assertCount(2, $inbox['terbaru']);
        $this->assertSame('628222', $inbox['terbaru'][0]['nomor']);
    }

    public function test_peran_agen_tidak_menerima_data_armada_sama_sekali(): void
    {
        $this->nomor('rahasia', WaDevice::STATUS_CONNECTED, 'Connected');

        // Agen hanya boleh membaca dan membalas inbox. Datanya TIDAK DIKIRIM,
        // bukan sekadar tidak digambar — halaman yang disembunyikan CSS tetap
        // ada isinya di props.
        $props = $this->props(User::factory()->agen()->create());

        $this->assertNull($props['armada']);
        $this->assertNull($props['kuota']);
        $this->assertNull($props['kirim']);
        $this->assertNull($props['kampanye']);
        $this->assertNotNull($props['inbox']);
    }

    public function test_operator_tetap_melihat_armada_yang_dipakainya_mengirim(): void
    {
        // Operator tidak memegang Aksi::NOMOR_SEMUA, jadi kalau dashboard
        // menyaring dengan scopeTerlihatOleh ia akan melihat armada kosong
        // selamanya — padahal dialah yang paling dirugikan saat nomor tumbang.
        $this->nomor('pengirim', WaDevice::STATUS_CONNECTED, 'Connected');

        $props = $this->props(User::factory()->operator()->create());

        $this->assertSame(1, $props['armada']['siap_kirim']);
        $this->assertNotNull($props['kirim']);
    }

    public function test_jumlah_query_tidak_ikut_bertambah_saat_armada_membesar(): void
    {
        // Ini pagar terhadap N+1, dan alasannya bukan estetika: armada
        // produksi berisi puluhan nomor, dan satu COUNT per nomor (bentuk
        // paling alami dari `terpakaiHariIni()` di dalam perulangan) membuat
        // dashboard makin lambat justru bagi pengguna yang paling
        // membutuhkannya.
        $this->buatArmada(2);
        $awal = $this->hitungQueryDashboard();

        $this->buatArmada(10, mulai: 3);
        $sesudah = $this->hitungQueryDashboard();

        $this->assertSame($awal, $sesudah,
            "Jumlah query berubah dari {$awal} jadi {$sesudah} setelah nomor bertambah — ada N+1.");
    }

    private function buatArmada(int $jumlah, int $mulai = 1): void
    {
        foreach (range($mulai, $mulai + $jumlah - 1) as $i) {
            $device = $this->nomor("nomor-{$i}", WaDevice::STATUS_CONNECTED, 'Connected', kuota: 50);
            $this->catatKirim($device, WaSendLog::STATUS_SENT, now());

            Percakapan::create([
                'wa_device_id' => $device->id,
                'nomor' => '6281200'.$i,
                'belum_dibaca' => 1,
                'pesan_terakhir_pada' => now(),
            ]);
        }
    }

    private function hitungQueryDashboard(): int
    {
        $pengguna = User::factory()->pemilik()->create();

        // Sekali jalan dulu tanpa dihitung: `Pengaturan::semua()` di-cache
        // selamanya, jadi permintaan PERTAMA selalu satu query lebih banyak
        // daripada berikutnya. Tanpa pemanasan ini, tes akan naik-turun karena
        // cache — bukan karena N+1 yang mau dijaga.
        $this->actingAs($pengguna)->get('/dashboard')->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($pengguna)->get('/dashboard')->assertOk();

        $jumlah = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $jumlah;
    }

    public function test_props_dashboard_tidak_membocorkan_kolom_gerbang(): void
    {
        // `wa_devices.webhook` memuat rahasia yang jadi satu-satunya penjaga
        // endpoint pesan masuk, dan halaman ini boleh dibuka Operator. Sama
        // seperti PropsKampanyeTest, batasnya dijaga tes supaya tidak pulih
        // diam-diam lewat `get()` polos di kemudian hari.
        $device = $this->nomor('pengirim', WaDevice::STATUS_DISCONNECTED, 'Disconnect');
        $device->forceFill(['webhook' => 'https://contoh.test/hook?rahasia=jangan-bocor'])->save();

        $response = $this->actingAs(User::factory()->operator()->create())->get('/dashboard');

        $response->assertOk();
        $response->assertDontSee('jangan-bocor');
    }
}
