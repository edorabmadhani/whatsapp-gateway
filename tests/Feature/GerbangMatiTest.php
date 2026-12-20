<?php

namespace Tests\Feature;

use App\Models\WaDevice;
use App\Services\Kirim\PemeriksaNomor;
use App\Services\Kirim\VonisNomor;
use App\Services\Mpwa\MpwaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Gerbang mati tidak boleh menjatuhkan keputusan permanen atas nomor orang.
 *
 * Gerbang di-restart, jaringannya putus sesaat, atau prosesnya mati — semuanya
 * kejadian WAJAR. Sebelum perbaikan, `ConnectionException` merambat keluar dari
 * MpwaClient dan tiap pemanggil rusak dengan caranya sendiri: job kirim gagal
 * dengan sasaran tertahan, putaran validasi berhenti di tengah, tombol Periksa
 * membalas 500, dan perintah `nomor:selaraskan` gagal diam-diam tiap menit.
 *
 * Yang paling berbahaya bukan kegagalannya, melainkan bahwa tak satu pun dari
 * itu menyampaikan "belum bisa dipastikan" ke lapisan yang berwenang membuang
 * kontak atau menurunkan status nomor.
 */
class GerbangMatiTest extends TestCase
{
    use RefreshDatabase;

    private function klien(): MpwaClient
    {
        return new MpwaClient('https://gerbang.mati', 'kunci-uji', 2);
    }

    private function matikanGerbang(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));
    }

    public function test_tidak_ada_metode_yang_melempar_saat_gerbang_mati(): void
    {
        $this->matikanGerbang();
        $k = $this->klien();

        // Kalau salah satu melempar, tes ini gagal dengan sendirinya.
        $this->assertNull($k->cekNomor('uji', '628123456789'));
        $this->assertFalse($k->logoutDevice('uji'));
        $this->assertFalse($k->hapusDevice('uji'));
        $this->assertSame([], $k->semuaDevice());
        $this->assertFalse($k->infoDevice('uji')['ok']);
        $this->assertFalse($k->generateQr('uji')['ok']);
        $this->assertFalse($k->kirimTeks('uji', '628123456789', 'halo')['ok']);
    }

    public function test_kegagalan_koneksi_dilaporkan_sebagai_503_bukan_sesi_bisu(): void
    {
        // 503 penting: ia sudah ada di daftar "gerbang menolak menjawab" milik
        // PemeriksaNomor, jadi seluruh logika yang ada menanganinya dengan benar
        // tanpa diubah. Kalau kodenya 0 atau 200, ia akan terbaca sebagai sesi
        // yang menjawab tapi bisu — vonis yang sama sekali berbeda.
        $this->matikanGerbang();

        $hasil = $this->klien()->cekNomorRinci('uji', '628123456789');

        $this->assertNull($hasil['ada']);
        $this->assertSame(503, $hasil['kode']);
        $this->assertSame(503, $this->klien()->infoDevice('uji')['kode']);
    }

    public function test_gerbang_mati_tidak_menurunkan_status_nomor(): void
    {
        $device = WaDevice::create([
            'nama' => 'dandy-01',
            'nomor' => '628111111111',
            'status' => WaDevice::STATUS_CONNECTED,
            'aktif' => true,
            'kuota_harian' => 50,
        ]);

        $this->matikanGerbang();
        $this->app->instance(MpwaClient::class, $this->klien());

        $hasil = app(PemeriksaNomor::class)->periksa($device);

        $this->assertSame(VonisNomor::TIDAK_DIUJI, $hasil->vonis,
            'gerbang mati BUKAN bukti nomornya mati');
        $this->assertSame(WaDevice::STATUS_CONNECTED, $device->fresh()->status,
            'nomor sehat tidak boleh ditepikan karena gerbangnya sedang mati');
    }
}
