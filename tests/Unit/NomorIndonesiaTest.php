<?php

namespace Tests\Unit;

use App\Support\NomorIndonesia;
use PHPUnit\Framework\TestCase;

class NomorIndonesiaTest extends TestCase
{
    public function test_mengubah_awalan_nol_menjadi_62(): void
    {
        $this->assertSame('628123456789', NomorIndonesia::normalisasi('08123456789')['nomor']);
    }

    public function test_menerima_nomor_yang_sudah_berawalan_62(): void
    {
        $this->assertSame('628123456789', NomorIndonesia::normalisasi('628123456789')['nomor']);
    }

    public function test_menerima_nomor_berawalan_plus_62(): void
    {
        $this->assertSame('628123456789', NomorIndonesia::normalisasi('+62 812 3456 789')['nomor']);
    }

    public function test_menerima_nomor_tanpa_awalan(): void
    {
        $this->assertSame('628123456789', NomorIndonesia::normalisasi('8123456789')['nomor']);
    }

    public function test_membuang_strip_titik_spasi_dan_kurung(): void
    {
        $this->assertSame('628123456789', NomorIndonesia::normalisasi('0812-3456-789')['nomor']);
        $this->assertSame('628123456789', NomorIndonesia::normalisasi('(0812) 3456.789')['nomor']);
    }

    public function test_semua_penulisan_nomor_yang_sama_menghasilkan_satu_nilai(): void
    {
        $bentuk = ['08123456789', '+628123456789', '628123456789', '8123456789', '0812 3456 789'];
        $hasil = array_map(fn ($b) => NomorIndonesia::normalisasi($b)['nomor'], $bentuk);

        $this->assertCount(1, array_unique($hasil), 'Bentuk penulisan berbeda harus jadi nomor yang sama');
    }

    public function test_menangani_awalan_0062(): void
    {
        $this->assertSame('628123456789', NomorIndonesia::normalisasi('00628123456789')['nomor']);
    }

    public function test_menolak_notasi_ilmiah_excel_tanpa_menebak(): void
    {
        $hasil = NomorIndonesia::normalisasi('8.1234567891E+11');

        $this->assertNull($hasil['nomor']);
        $this->assertStringContainsString('notasi ilmiah', $hasil['alasan']);
    }

    public function test_menolak_nomor_kosong(): void
    {
        $this->assertNull(NomorIndonesia::normalisasi('')['nomor']);
        $this->assertNull(NomorIndonesia::normalisasi(null)['nomor']);
    }

    public function test_menolak_yang_tidak_mengandung_angka(): void
    {
        $this->assertNull(NomorIndonesia::normalisasi('tidak ada')['nomor']);
    }

    public function test_menolak_nomor_terlalu_pendek(): void
    {
        $hasil = NomorIndonesia::normalisasi('0812345');

        $this->assertNull($hasil['nomor']);
        $this->assertStringContainsString('pendek', $hasil['alasan']);
    }

    public function test_menolak_nomor_terlalu_panjang(): void
    {
        $hasil = NomorIndonesia::normalisasi('08123456789012345');

        $this->assertNull($hasil['nomor']);
        $this->assertStringContainsString('panjang', $hasil['alasan']);
    }

    public function test_menolak_nomor_rumah_yang_bukan_seluler(): void
    {
        // 021 = telepon rumah Jakarta, bukan nomor WhatsApp seluler.
        $hasil = NomorIndonesia::normalisasi('0215551234');

        $this->assertNull($hasil['nomor']);
        $this->assertStringContainsString('seluler', $hasil['alasan']);
    }

    public function test_menolak_nomor_negara_lain(): void
    {
        $this->assertNull(NomorIndonesia::normalisasi('+1 555 123 4567')['nomor']);
    }

    public function test_memformat_nomor_agar_mudah_dibaca(): void
    {
        $this->assertSame('+62 812-3456-789', NomorIndonesia::untukTampilan('628123456789'));
    }
}
