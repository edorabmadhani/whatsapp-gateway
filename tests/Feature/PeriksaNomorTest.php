<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WaDevice;
use App\Services\Mpwa\MpwaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Tombol "Periksa" harus MEMBUKTIKAN sesi masih hidup, bukan mengulang klaim
 * gerbang.
 *
 * Ini bukan kehati-hatian teoretis: pernah kejadian `/info-devices` dan
 * `/generate-qr` sama-sama melaporkan "Connected" padahal kredensialnya sudah
 * lenyap dari disk dan SETIAP kiriman ditolak "Check your connection". Tombol
 * yang cuma membaca status akan meyakinkan pengguna bahwa semuanya baik-baik
 * saja tepat di saat tidak — dan kampanye gagal diam-diam sampai ada yang
 * curiga.
 */
class PeriksaNomorTest extends TestCase
{
    use RefreshDatabase;

    private function nomor(string $status = WaDevice::STATUS_CONNECTED, ?string $nomor = '628123456789'): WaDevice
    {
        return WaDevice::create([
            'nama' => 'dandy-01',
            'status' => $status,
            'nomor' => $nomor,
            'aktif' => true,
            'kuota_harian' => 50,
        ]);
    }

    private function gerbang(callable $atur): void
    {
        $palsu = Mockery::mock(MpwaClient::class, $atur);
        $this->app->instance(MpwaClient::class, $palsu);
    }

    private function periksa(WaDevice $d): array
    {
        return $this->actingAs(User::factory()->pemilik()->create())
            ->postJson("/nomor/{$d->id}/periksa")
            ->assertOk()
            ->json();
    }

    public function test_sesi_yang_menjawab_dinyatakan_aktif(): void
    {
        $d = $this->nomor();

        $this->gerbang(function (MockInterface $m) {
            $m->shouldReceive('infoDevice')->andReturn(['ok' => true, 'status' => 'Connected', 'webhook' => null, 'mentah' => []]);
            $m->shouldReceive('cekNomorRinci')->once()->andReturn(['ada' => true, 'kode' => 200]);
        });

        $this->assertSame('aktif', $this->periksa($d)['hasil']);
        $this->assertSame(WaDevice::STATUS_CONNECTED, $d->fresh()->status);
        $this->assertNotNull($d->fresh()->terakhir_terhubung_at);
    }

    /**
     * Inti seluruh berkas ini: gerbang mengaku hidup, tapi sesinya bisu.
     */
    public function test_klaim_tersambung_yang_tidak_terbukti_dinyatakan_meragukan(): void
    {
        $d = $this->nomor();

        $this->gerbang(function (MockInterface $m) {
            $m->shouldReceive('infoDevice')->andReturn(['ok' => true, 'status' => 'Connected', 'webhook' => null, 'mentah' => []]);
            // null = gerbang tidak bisa memastikan; sesinya tidak menjawab.
            $m->shouldReceive('cekNomorRinci')->once()->andReturn(['ada' => null, 'kode' => 200]);
        });

        $hasil = $this->periksa($d);

        $this->assertSame('meragukan', $hasil['hasil']);
        $this->assertStringContainsString('tidak menjawab', $hasil['pesan']);
    }

    public function test_vonis_meragukan_tidak_mengubah_status_lokal(): void
    {
        // Kegagalan sesaat tidak boleh membuang nomor sehat dari kolam kampanye.
        // Yang berwenang menurunkan status adalah percobaan kirim sungguhan
        // (KirimSatuPesanJob), bukan satu pemeriksaan yang meleset.
        $d = $this->nomor();

        $this->gerbang(function (MockInterface $m) {
            $m->shouldReceive('infoDevice')->andReturn(['ok' => true, 'status' => 'Connected', 'webhook' => null, 'mentah' => []]);
            $m->shouldReceive('cekNomorRinci')->andReturn(['ada' => null, 'kode' => 200]);
        });

        $this->periksa($d);

        $this->assertSame(WaDevice::STATUS_CONNECTED, $d->fresh()->status);
    }

    public function test_gerbang_yang_mengaku_terputus_dipercaya(): void
    {
        // Pengakuan "saya tidak tersambung" layak dipercaya — yang tidak layak
        // dipercaya justru klaim sebaliknya.
        $d = $this->nomor();

        $this->gerbang(function (MockInterface $m) {
            $m->shouldReceive('infoDevice')->andReturn(['ok' => true, 'status' => 'Disconnect', 'webhook' => null, 'mentah' => []]);
            $m->shouldNotReceive('cekNomorRinci'); // tak perlu diuji, sudah mengaku
        });

        $this->assertSame('terputus', $this->periksa($d)['hasil']);
        $this->assertSame(WaDevice::STATUS_DISCONNECTED, $d->fresh()->status);
    }

    public function test_nomor_yang_belum_pernah_ditautkan_tetap_pending(): void
    {
        // "Belum pernah hidup" berbeda artinya dari "sudah mati" bagi pengguna.
        $d = $this->nomor(status: WaDevice::STATUS_PENDING, nomor: null);

        $this->gerbang(function (MockInterface $m) {
            $m->shouldReceive('infoDevice')->andReturn(['ok' => true, 'status' => 'Disconnect', 'webhook' => null, 'mentah' => []]);
        });

        $this->periksa($d);

        $this->assertSame(WaDevice::STATUS_PENDING, $d->fresh()->status);
    }

    public function test_tanpa_identitas_nomor_tidak_bisa_diuji(): void
    {
        // Tanpa nomornya sendiri tidak ada sasaran uji yang aman — dan mengaku
        // "tidak bisa diuji" jauh lebih baik daripada menebak "aktif".
        $d = $this->nomor(nomor: null);

        $this->gerbang(function (MockInterface $m) {
            $m->shouldReceive('infoDevice')->andReturn(['ok' => true, 'status' => 'Connected', 'webhook' => null, 'mentah' => []]);
            $m->shouldNotReceive('cekNomorRinci');
        });

        $this->assertSame('tidak_diuji', $this->periksa($d)['hasil']);
    }

    public function test_pengujian_tidak_mengirim_pesan_ke_siapa_pun(): void
    {
        // Pemeriksaan harus benar-benar tanpa efek samping: satu pesan nyasar
        // ke pelanggan setiap kali tombol ditekan akan jauh lebih merugikan
        // daripada status yang keliru.
        $d = $this->nomor();

        $this->gerbang(function (MockInterface $m) {
            $m->shouldReceive('infoDevice')->andReturn(['ok' => true, 'status' => 'Connected', 'webhook' => null, 'mentah' => []]);
            $m->shouldReceive('cekNomorRinci')->andReturn(['ada' => true, 'kode' => 200]);
            $m->shouldNotReceive('kirimTeks');
            $m->shouldNotReceive('logoutDevice');
            $m->shouldNotReceive('hapusDevice');
        });

        $this->periksa($d);
    }

    public function test_penaut_boleh_memeriksa_nomornya_sendiri(): void
    {
        // Memeriksa itu membaca, bukan membongkar — Penaut berhak tahu apakah
        // nomor yang ia tautkan masih hidup.
        $penaut = User::factory()->penaut()->create();
        $d = $this->nomor();
        $d->update(['dibuat_oleh' => $penaut->id]);

        $this->gerbang(function (MockInterface $m) {
            $m->shouldReceive('infoDevice')->andReturn(['ok' => true, 'status' => 'Connected', 'webhook' => null, 'mentah' => []]);
            $m->shouldReceive('cekNomorRinci')->andReturn(['ada' => true, 'kode' => 200]);
        });

        $this->actingAs($penaut)->postJson("/nomor/{$d->id}/periksa")->assertOk();
    }

    public function test_penaut_tidak_bisa_memeriksa_nomor_orang_lain(): void
    {
        $penaut = User::factory()->penaut()->create();
        $lain = User::factory()->penaut()->create();
        $d = $this->nomor();
        $d->update(['dibuat_oleh' => $lain->id]);

        $this->actingAs($penaut)->postJson("/nomor/{$d->id}/periksa")->assertNotFound();
    }

    /**
     * Gerbang membatasi 60 permintaan/menit untuk SEMUA endpoint. Pada laju
     * kirim tinggi (jeda 2 detik = 30 kiriman/menit), penolakan 429 lumrah
     * terjadi — dan kalau itu dibaca sebagai "terputus", satu lonjakan laju
     * bisa menepikan BELASAN nomor yang sebenarnya sehat sekaligus.
     */
    public function test_penolakan_karena_laju_tidak_dianggap_terputus(): void
    {
        $d = $this->nomor();

        $this->gerbang(function (MockInterface $m) {
            $m->shouldReceive('infoDevice')->andReturn([
                'ok' => false, 'status' => null, 'webhook' => null, 'kode' => 429, 'mentah' => [],
            ]);
            $m->shouldNotReceive('cekNomorRinci');
        });

        $this->assertSame('tidak_diuji', $this->periksa($d)['hasil']);
        $this->assertSame(WaDevice::STATUS_CONNECTED, $d->fresh()->status,
            'Nomor sehat tidak boleh ditepikan hanya karena gerbang sedang kewalahan.');
    }

    public function test_gerbang_error_server_juga_tidak_dianggap_terputus(): void
    {
        $d = $this->nomor();

        $this->gerbang(function (MockInterface $m) {
            $m->shouldReceive('infoDevice')->andReturn([
                'ok' => false, 'status' => null, 'webhook' => null, 'kode' => 502, 'mentah' => [],
            ]);
        });

        $this->assertSame('tidak_diuji', $this->periksa($d)['hasil']);
        $this->assertSame(WaDevice::STATUS_CONNECTED, $d->fresh()->status);
    }

    /**
     * Lubang yang KETAHUAN DI PRODUKSI 7 Agu 2026 pada jeda 2 detik.
     *
     * Pengaman 429 semula hanya dipasang di `infoDevice`. Padahal saat gerbang
     * kewalahan, `infoDevice` bisa lolos (200, "Connected") sementara
     * `check-number` yang ditolak — hasilnya `null`, dibaca sebagai "sesi bisu"
     * alias MERAGUKAN, dan mesin kirim menepikan nomor yang sebenarnya sehat.
     * Dua nomor benar-benar tertepikan karenanya.
     */
    public function test_pengecekan_yang_ditolak_laju_tidak_dianggap_sesi_bisu(): void
    {
        $d = $this->nomor();

        $this->gerbang(function (MockInterface $m) {
            $m->shouldReceive('infoDevice')->andReturn([
                'ok' => true, 'status' => 'Connected', 'webhook' => null, 'kode' => 200, 'mentah' => [],
            ]);
            $m->shouldReceive('cekNomorRinci')->andReturn(['ada' => null, 'kode' => 429]);
        });

        $hasil = $this->periksa($d);

        $this->assertSame('tidak_diuji', $hasil['hasil'],
            'Penolakan karena laju bukan bukti sesi bisu.');
        $this->assertSame(WaDevice::STATUS_CONNECTED, $d->fresh()->status);
    }

    public function test_rahasia_gerbang_salah_tidak_menghapus_seluruh_kolam(): void
    {
        // Penjagaan X-Gerbang-Secret di gerbang menolak permintaan tanpa header
        // yang benar dengan HTTP 401. Rahasia yang salah ketik di salah satu
        // sisi karena itu membuat SETIAP nomor gagal diperiksa sekaligus.
        //
        // Tanpa 401 di daftar kode "gerbang menolak menjawab", penolakan itu
        // terbaca sebagai pengakuan "tidak tersambung" dan SELURUH armada
        // ditandai terputus — satu salah ketik konfigurasi menghapus kolam
        // pengirim dan menghentikan semua kampanye.
        $d = $this->nomor();

        $this->gerbang(function (MockInterface $m) {
            $m->shouldReceive('infoDevice')->andReturn([
                'ok' => false, 'status' => null, 'webhook' => null, 'kode' => 401, 'mentah' => [],
            ]);
            $m->shouldNotReceive('cekNomorRinci');
        });

        $this->assertSame('tidak_diuji', $this->periksa($d)['hasil']);
        $this->assertSame(WaDevice::STATUS_CONNECTED, $d->fresh()->status,
            'Salah konfigurasi rahasia tidak boleh menghapus kolam pengirim.');
    }

    public function test_gerbang_menolak_403_juga_tidak_dianggap_terputus(): void
    {
        $d = $this->nomor();

        $this->gerbang(function (MockInterface $m) {
            $m->shouldReceive('infoDevice')->andReturn([
                'ok' => false, 'status' => null, 'webhook' => null, 'kode' => 403, 'mentah' => [],
            ]);
            $m->shouldNotReceive('cekNomorRinci');
        });

        $this->assertSame('tidak_diuji', $this->periksa($d)['hasil']);
        $this->assertSame(WaDevice::STATUS_CONNECTED, $d->fresh()->status);
    }

    public function test_pengirim_bermasalah_dinyatakan_meragukan_bukan_aktif(): void
    {
        // `pengirim_bermasalah` menandai sesi yang bahkan tidak bisa disambung.
        // Sebelum semantik cekNomor diperbaiki, keadaan ini tiba sebagai
        // `ada = false` dan LOLOS ke vonis AKTIF — sesi rusak disertifikasi
        // sehat, lalu mesin kirim terus memilihnya.
        $d = $this->nomor();

        $this->gerbang(function (MockInterface $m) {
            $m->shouldReceive('infoDevice')->andReturn([
                'ok' => true, 'status' => 'Connected', 'webhook' => null, 'kode' => 200, 'mentah' => [],
            ]);
            $m->shouldReceive('cekNomorRinci')->andReturn([
                'ada' => null, 'kode' => 200, 'pengirim_bermasalah' => true,
            ]);
        });

        $hasil = $this->periksa($d);

        $this->assertSame('meragukan', $hasil['hasil'],
            'Sesi yang tidak bisa disambung TIDAK boleh disertifikasi aktif.');

        // Pesannya WAJIB menyebut sesinya tidak bisa DISAMBUNG, bukan "tidak
        // menjawab". Dua keadaan itu menuntun ke diagnosis yang berbeda, dan
        // tanpa asersi ini tes di atas lolos bahkan bila cabangnya dihapus —
        // sebab `ada === null` sudah menghasilkan MERAGUKAN dengan sendirinya.
        $this->assertStringContainsString('tidak bisa disambung', $hasil['pesan'] ?? '',
            'pesan diagnosis harus membedakan pengirim bermasalah dari sesi bisu');
    }
}
