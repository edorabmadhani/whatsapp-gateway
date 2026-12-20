<?php

namespace Tests\Unit;

use App\Support\PenyusunPesan;
use PHPUnit\Framework\TestCase;

class PenyusunPesanTest extends TestCase
{
    public function test_mengganti_penanda_nama(): void
    {
        $hasil = PenyusunPesan::susun('Halo {nama}, apa kabar?', ['nama' => 'Budi']);

        $this->assertSame('Halo Budi, apa kabar?', $hasil);
    }

    public function test_penanda_kosong_menjadi_string_kosong(): void
    {
        $hasil = PenyusunPesan::susun('Halo {nama}!', ['nama' => null]);

        $this->assertSame('Halo !', $hasil);
    }

    public function test_penanda_tak_dikenal_dibiarkan_utuh(): void
    {
        // Dibiarkan supaya salah ketik terlihat, bukan diam-diam hilang.
        $hasil = PenyusunPesan::susun('Halo {namaa}', ['nama' => 'Budi']);

        $this->assertSame('Halo {namaa}', $hasil);
    }

    public function test_spintax_memilih_salah_satu_pilihan(): void
    {
        $hasil = PenyusunPesan::susun('{Halo|Hai|Hi} dunia');

        $this->assertContains($hasil, ['Halo dunia', 'Hai dunia', 'Hi dunia']);
    }

    public function test_spintax_menghasilkan_lebih_dari_satu_variasi(): void
    {
        $terlihat = [];
        for ($i = 0; $i < 60; $i++) {
            $terlihat[PenyusunPesan::susun('{a|b|c}')] = true;
        }

        $this->assertGreaterThan(1, count($terlihat), 'Spintax harus benar-benar bervariasi');
    }

    public function test_spintax_dan_penanda_bisa_dipakai_bersamaan(): void
    {
        $hasil = PenyusunPesan::susun('{Halo|Hai} {nama}', ['nama' => 'Siti']);

        $this->assertContains($hasil, ['Halo Siti', 'Hai Siti']);
    }

    public function test_pratinjau_selalu_memakai_pilihan_pertama(): void
    {
        $template = '{Halo|Hai|Hi} {nama}, {promo|diskon} hari ini';

        $this->assertSame(
            'Halo Budi, promo hari ini',
            PenyusunPesan::pratinjau($template, ['nama' => 'Budi'])
        );
        // Dipanggil lagi harus sama persis — pratinjau tidak boleh berkedip.
        $this->assertSame(
            PenyusunPesan::pratinjau($template, ['nama' => 'Budi']),
            PenyusunPesan::pratinjau($template, ['nama' => 'Budi'])
        );
    }

    public function test_menghitung_jumlah_variasi(): void
    {
        $this->assertSame(1, PenyusunPesan::jumlahVariasi('Halo {nama}'));
        $this->assertSame(3, PenyusunPesan::jumlahVariasi('{a|b|c} halo'));
        $this->assertSame(6, PenyusunPesan::jumlahVariasi('{a|b|c} {x|y}'));
    }

    public function test_contoh_beragam_menghasilkan_variasi_berbeda(): void
    {
        $contoh = PenyusunPesan::contohBeragam('{a|b|c} halo', [], 3);

        $this->assertCount(3, $contoh);
        $this->assertSame(3, count(array_unique($contoh)), 'Contoh harus berbeda satu sama lain');
    }

    public function test_contoh_beragam_tidak_memaksa_variasi_yang_tidak_ada(): void
    {
        // Template tanpa spintax hanya punya satu kemungkinan — jangan macet
        // mencoba mencari variasi kedua.
        $contoh = PenyusunPesan::contohBeragam('Halo {nama}', ['nama' => 'Budi'], 3);

        $this->assertSame(['Halo Budi'], $contoh);
    }

    public function test_teks_tanpa_kurung_tidak_berubah(): void
    {
        $teks = 'Pesan biasa tanpa apa pun.';

        $this->assertSame($teks, PenyusunPesan::susun($teks));
    }

    public function test_baris_baru_dipertahankan(): void
    {
        $teks = "Baris satu\nBaris dua";

        $this->assertSame($teks, PenyusunPesan::susun($teks));
    }
}
