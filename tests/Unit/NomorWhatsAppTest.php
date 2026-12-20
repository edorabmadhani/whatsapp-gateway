<?php

namespace Tests\Unit;

use App\Support\NomorWhatsApp;
use PHPUnit\Framework\TestCase;

/**
 * Normalisasi nomor untuk MENAUTKAN PERANGKAT — negara mana pun.
 *
 * Dilaporkan 7 Agu 2026: "kalau pakai nomor selain Indo gak bisa". Jalur
 * penautan lewat Nomor HP memakai aturan impor kontak yang mensyaratkan nomor
 * Indonesia, padahal perangkat pengirim boleh dari negara mana saja — sistem
 * ini sendiri sudah memakai nomor Brasil (+55) berdampingan dengan Indonesia.
 * (Yang Brasil bisa masuk karena ditautkan lewat QR, yang tidak melewati
 * normalisasi sama sekali.)
 */
class NomorWhatsAppTest extends TestCase
{
    private function nomor(string $mentah): ?string
    {
        return NomorWhatsApp::normalisasi($mentah)['nomor'];
    }

    private function alasan(string $mentah): ?string
    {
        return NomorWhatsApp::normalisasi($mentah)['alasan'];
    }

    public function test_menerima_nomor_brasil_yang_dipakai_sistem_ini(): void
    {
        $this->assertSame('5521900001111', $this->nomor('+5521900001111'));
        $this->assertSame('554861367498', $this->nomor('+55 48 6136-7498'));
    }

    public function test_menerima_negara_lain_dengan_tanda_plus(): void
    {
        $this->assertSame('61412345678', $this->nomor('+61 412 345 678'));   // Australia
        $this->assertSame('971501234567', $this->nomor('+971 50 123 4567')); // UEA
        $this->assertSame('14155552671', $this->nomor('+1 415 555 2671'));   // AS
    }

    public function test_awalan_00_diperlakukan_sebagai_kode_internasional(): void
    {
        $this->assertSame('5521900001111', $this->nomor('005521900001111'));
    }

    public function test_nomor_indonesia_tetap_bekerja_seperti_sebelumnya(): void
    {
        // Perbaikan ini tidak boleh mengubah apa pun untuk nomor Indonesia.
        $this->assertSame('628123456789', $this->nomor('08123456789'));
        $this->assertSame('628123456789', $this->nomor('+62 812-3456-789'));
        $this->assertSame('628123456789', $this->nomor('628123456789'));
        $this->assertSame('628123456789', $this->nomor('8123456789'));
    }

    /**
     * Angka berawalan 8 itu MENDUA: bisa nomor Indonesia tanpa nol di depan,
     * bisa juga Jepang (+81), Korea (+82), atau Cina (+86). Tanda plus yang
     * diketik penggunalah yang memutuskan.
     */
    public function test_awalan_8_tanpa_plus_tetap_dibaca_sebagai_indonesia(): void
    {
        $this->assertSame('628123456789', $this->nomor('8123456789'));
    }

    public function test_awalan_8_dengan_plus_dibaca_sebagai_kode_negara(): void
    {
        $this->assertSame('818012345678', $this->nomor('+81 80 1234 5678'));  // Jepang
        $this->assertSame('8613800138000', $this->nomor('+86 138 0013 8000')); // Cina
    }

    public function test_nomor_indonesia_yang_salah_tetap_ditolak_dengan_alasan_indonesia(): void
    {
        // Bentuk Indonesia diserahkan ke NomorIndonesia, jadi pesan salahnya
        // tetap yang spesifik — bukan berubah jadi "terlalu pendek".
        $this->assertNull($this->nomor('0812'));
        $this->assertStringContainsString('pendek', (string) $this->alasan('0812'));

        $this->assertNull($this->nomor('+62 712 3456 789'));
        $this->assertStringContainsString('seluler', (string) $this->alasan('+62 712 3456 789'));
    }

    public function test_menolak_yang_jelas_bukan_nomor(): void
    {
        $this->assertNull($this->nomor(''));
        $this->assertNull($this->nomor('halo'));
        $this->assertNull($this->nomor('+55 21'));
        $this->assertStringContainsString('pendek', (string) $this->alasan('+55 21'));
    }

    public function test_menolak_yang_melebihi_batas_e164(): void
    {
        $this->assertNull($this->nomor('+55219000011111234'));
        $this->assertStringContainsString('panjang', (string) $this->alasan('+55219000011111234'));
    }

    public function test_menolak_notasi_ilmiah_excel(): void
    {
        // Sama seperti impor kontak: digit terakhirnya sudah hilang, jadi tidak
        // bisa dipulihkan dengan aman — ditolak, bukan ditebak.
        $this->assertNull($this->nomor('5.5219841E+12'));
        $this->assertStringContainsString('Excel', (string) $this->alasan('5.5219841E+12'));
    }

    public function test_membuang_spasi_tanda_kurung_dan_strip(): void
    {
        $this->assertSame('5521900001111', $this->nomor(' +55 (21) 90000-1111 '));
    }
}
