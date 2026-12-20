<?php

namespace Tests\Feature;

use App\Services\Mpwa\MpwaClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * `cekNomor` tidak boleh pernah menjawab `false`.
 *
 * DUDUK PERKARANYA
 *
 * Gerbang membalas `active: false` HANYA ketika sesi PENGIRIM bermasalah —
 * bukan ketika nomor tujuan tidak terdaftar. Buktinya di pustaka Baileys:
 *
 *   USyncContactProtocol::parser -> `node.attrs.type === 'in'`
 *   Socket/socket.js onWhatsApp  -> `results.list.filter(a => !!a.contact)`
 *
 * Baris kedua MEMBUANG entri yang bernilai false, sehingga nomor yang tidak
 * terdaftar menghasilkan ARRAY KOSONG. Di gerbang itu menjadi `undefined`,
 * JSON membuang kunci undefined, dan di sisi PHP ia tiba sebagai `null`.
 *
 * Satu-satunya jalan `false` sampai ke sini adalah dua `return false` di
 * `isExist` gerbang: `connectWaBeforeSend` gagal, dan blok catch.
 *
 * KENAPA INI PENTING
 *
 * Sebelum diperbaiki, `false` diteruskan sebagai vonis tentang nomor TUJUAN,
 * dan tiga tempat mengubah sebab sementara jadi keputusan PERMANEN:
 *   - KirimSatuPesanJob : sasaran DILEWATI "Nomor tidak terdaftar"
 *   - ValidasiKontakJob : kontak TIDAK_VALID
 *   - PemeriksaNomor    : sesi yang tak bisa disambung disertifikasi AKTIF
 *
 * Itu kelas kesalahan yang sama dengan kaskade 193 kontak pada 8 Agu 2026.
 */
class CekNomorSemantikTest extends TestCase
{
    private function klien(): MpwaClient
    {
        return new MpwaClient('https://gerbang.uji', 'kunci-uji', 3);
    }

    private function balas(array $badan, int $kode = 200): void
    {
        Http::fake(['*/check-number' => Http::response($badan, $kode)]);
    }

    public function test_active_false_dari_gerbang_menjadi_null_bukan_false(): void
    {
        // Inilah inti perbaikannya. `false` berarti sesi pengirim bermasalah;
        // menerjemahkannya jadi "nomor tujuan tidak ada" membuang kontak sah.
        $this->balas(['status' => true, 'msg' => false]);

        $hasil = $this->klien()->cekNomorRinci('dandy-01', '628123456789');

        $this->assertNull($hasil['ada'], 'false dari gerbang WAJIB jadi null, bukan diteruskan');
        $this->assertTrue($hasil['pengirim_bermasalah'] ?? false, 'penyebabnya harus ditandai sebagai masalah pengirim');
        $this->assertNull($this->klien()->cekNomor('dandy-01', '628123456789'));
    }

    public function test_nomor_terdaftar_tetap_true(): void
    {
        $this->balas(['status' => true, 'msg' => true]);

        $this->assertTrue($this->klien()->cekNomor('dandy-01', '628123456789'));
    }

    public function test_kunci_active_hilang_berarti_belum_bisa_dipastikan(): void
    {
        // Bentuk yang sebenarnya diterima saat nomor tujuan TIDAK terdaftar:
        // gerbang mengirim `active: undefined`, JSON membuangnya.
        $this->balas(['status' => true]);

        $this->assertNull($this->klien()->cekNomor('dandy-01', '628123456789'));
    }

    public function test_bentuk_exists_true_tetap_dihormati(): void
    {
        // Bentuk balasan alternatif yang sudah didukung sebelumnya jangan
        // ikut berubah artinya oleh perbaikan ini.
        $this->balas(['status' => true, 'msg' => ['exists' => true]]);

        $this->assertTrue($this->klien()->cekNomor('dandy-01', '628123456789'));
    }

    public function test_bentuk_exists_false_tetap_berarti_tidak_ada(): void
    {
        // Bentuk `exists` menyatakan ketiadaan secara EKSPLISIT — berbeda dari
        // `active: false` yang sebenarnya sinyal sisi pengirim. Perbaikan ini
        // sengaja tidak menyentuh jalur tersebut.
        $this->balas(['status' => true, 'msg' => ['exists' => false]]);

        $this->assertFalse($this->klien()->cekNomor('dandy-01', '628123456789'));
    }

    public function test_gerbang_menolak_tetap_membawa_kode_http(): void
    {
        // Pembedaan yang sudah ada sebelumnya tidak boleh hilang: penolakan
        // karena laju (429) harus tetap bisa dibedakan dari sesi bisu.
        $this->balas(['status' => false], 429);

        $hasil = $this->klien()->cekNomorRinci('dandy-01', '628123456789');

        $this->assertNull($hasil['ada']);
        $this->assertSame(429, $hasil['kode']);
    }
}
