<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Saringan riwayat yang rusak harus DIBUANG, bukan menghentikan halaman.
 *
 * Itu janji yang ditulis eksplisit di docblock RiwayatController::filter():
 * halaman ini sering dibuka dari tautan yang ditempel orang, dan satu-satunya
 * tempat memantul balik adalah URL bersaringan rusak itu sendiri.
 *
 * Tes penjaga yang sudah ada hanya mengirim sampah berbentuk SKALAR
 * (dari=bukan-tanggal, device=abc), tidak pernah berbentuk array — padahal
 * `?cari[]=a` memicu "Array to string conversion" yang dinaikkan jadi
 * ErrorException, alias 500. Cukup satu crawler yang menambahkan `[]`.
 */
class RiwayatSaringanRusakTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<array{0: string}> */
    public static function saringanArray(): array
    {
        return [
            'cari' => ['cari[]=a'],
            'asal' => ['asal[]=a'],
            'status' => ['status[]=a'],
            'dari' => ['dari[]=a'],
            'sampai' => ['sampai[]=a'],
            'device' => ['device[]=a'],
        ];
    }

    #[DataProvider('saringanArray')]
    public function test_saringan_berbentuk_array_diabaikan_bukan_meledak(string $query): void
    {
        $this->actingAs(User::factory()->pemilik()->create())
            ->get("/riwayat?{$query}")
            ->assertSuccessful();
    }

    #[DataProvider('saringanArray')]
    public function test_ekspor_juga_tidak_meledak(string $query): void
    {
        $this->actingAs(User::factory()->pemilik()->create())
            ->get("/riwayat/ekspor?{$query}")
            ->assertSuccessful();
    }

    public function test_tanggal_meluap_ditolak_bukan_dibulatkan_diam_diam(): void
    {
        // Carbon menerima 2026-13-45 tanpa protes dan mengembalikan 2027-02-14.
        // Kalau itu diloloskan, pengguna melihat daftar untuk rentang yang sama
        // sekali berbeda — dan kolom tanggal di layar ikut menampilkan hasil
        // luapannya, sehingga tidak ada tanda bahwa permintaannya diganti.
        $balasan = $this->actingAs(User::factory()->pemilik()->create())
            ->get('/riwayat?dari=2026-13-45');

        $balasan->assertSuccessful();

        $filter = $balasan->viewData('page')['props']['filter'] ?? [];

        $this->assertSame('', $filter['dari'] ?? null,
            'Tanggal yang meluap harus dibuang, bukan diubah jadi tanggal lain.');
    }

    public function test_tanggal_yang_benar_tetap_dipakai(): void
    {
        $balasan = $this->actingAs(User::factory()->pemilik()->create())
            ->get('/riwayat?dari=2026-08-09');

        $filter = $balasan->viewData('page')['props']['filter'] ?? [];

        $this->assertSame('2026-08-09', $filter['dari'] ?? null);
    }
}
