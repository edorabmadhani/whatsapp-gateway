<?php

namespace Tests\Feature;

use App\Jobs\ValidasiKontakJob;
use App\Models\DaftarKontak;
use App\Models\Kontak;
use App\Models\WaDevice;
use App\Services\Mpwa\MpwaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Sesi pengecek yang rusak tidak boleh membuang kontak.
 *
 * Ini uji ujung-ke-ujung untuk perbaikan semantik `cekNomor`: alih-alih
 * memalsukan MpwaClient (yang justru MELEWATI bagian yang diperbaiki), tes ini
 * memalsukan BALASAN HTTP gerbang, sehingga seluruh rantai penerjemahan ikut
 * diuji — persis jalur yang dilalui produksi.
 *
 * Sebelum perbaikan, `active: false` dari gerbang (yang artinya sesi PENGIRIM
 * bermasalah) diterjemahkan jadi vonis tentang nomor TUJUAN, lalu
 * `ValidasiKontakJob` menandai kontaknya TIDAK_VALID dengan catatan "Nomor
 * tidak terdaftar di WhatsApp" — permanen, dari sebab yang sementara.
 */
class PengirimRusakTidakMembuangKontakTest extends TestCase
{
    use RefreshDatabase;

    private int $daftarId;

    private function siapkan(): Kontak
    {
        WaDevice::create([
            'nama' => 'pengecek',
            'nomor' => '628111111111',
            'status' => WaDevice::STATUS_CONNECTED,
            'aktif' => true,
            'kuota_harian' => 50,
        ]);

        $daftar = DaftarKontak::create([
            'nama' => 'Daftar uji',
            'berkas_nama_asli' => 'uji.xlsx',
            'berkas_path' => 'kontak/uji.xlsx',
            'berkas_ukuran' => 100,
        ]);

        $this->daftarId = $daftar->id;

        return Kontak::create([
            'daftar_kontak_id' => $daftar->id,
            'nomor' => '628123456789',
            'nomor_asli' => '628123456789',
            'status' => Kontak::STATUS_BARU,
        ]);
    }

    public function test_gerbang_menjawab_active_false_tidak_menandai_kontak_tidak_valid(): void
    {
        $kontak = $this->siapkan();

        // active:false = sesi pengirim bermasalah, BUKAN nomor tujuan tidak ada.
        Http::fake([
            // Gerbang MENGAKU tersambung, supaya PemeriksaNomor lolos ke
            // pembuktian lewat check-number — di situlah perbaikannya diuji.
            '*/info-devices*' => Http::response(['status' => true, 'info' => [['status' => 'Connected']]], 200),
            '*/check-number' => Http::response(['status' => true, 'msg' => false], 200),
        ]);

        ValidasiKontakJob::dispatchSync($this->daftarId);

        $kontak->refresh();

        $this->assertNotSame(
            Kontak::STATUS_TIDAK_VALID,
            $kontak->status,
            'kontak TIDAK boleh dibuang hanya karena sesi pengecek bermasalah'
        );
        $this->assertNull($kontak->catatan, 'tidak boleh menuduh nomornya tidak terdaftar');

        // Kontaknya bahkan TIDAK DISENTUH sama sekali — hasil yang lebih baik
        // daripada sekadar "tidak ditandai tidak valid".
        //
        // Rantainya: `active:false` kini diterjemahkan jadi `ada = null`, jadi
        // PemeriksaNomor memvonis MERAGUKAN alih-alih meloloskan sesi rusak
        // sebagai AKTIF. ValidasiKontakJob menuntut pengecek terbukti AKTIF
        // sebelum memvonis apa pun, jadi ia MENUNDA seluruh putaran.
        //
        // Percobaan yang tetap 0 itu penting: jatah percobaan kontak tidak
        // terbakar oleh gangguan yang sumbernya ada di sisi pengecek.
        $this->assertSame(Kontak::STATUS_BARU, $kontak->status, 'kontak belum divonis apa pun');
        $this->assertSame(0, $kontak->percobaan, 'jatah percobaan tidak boleh terbakar oleh masalah sisi pengecek');
    }

    public function test_nomor_terdaftar_tetap_ditandai_valid(): void
    {
        $kontak = $this->siapkan();

        Http::fake([
            '*/info-devices*' => Http::response(['status' => true, 'info' => [['status' => 'Connected']]], 200),
            '*/check-number' => Http::response(['status' => true, 'msg' => true], 200),
        ]);

        ValidasiKontakJob::dispatchSync($this->daftarId);

        $this->assertSame(Kontak::STATUS_VALID, $kontak->refresh()->status);
    }
}
