<?php

namespace Tests\Feature;

use App\Http\Middleware\CekApiKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Menerbitkan dan mencabut kunci API.
 *
 * Yang dijaga di sini ada tiga, dan ketiganya tidak akan terlihat gagal dari
 * layar mana pun:
 *
 *  1. Kunci mentah HANYA muncul sekali. Kalau suatu hari ia ikut tersimpan,
 *     tidak ada yang berubah di antarmuka — yang berubah cuma nilai satu dump
 *     `users` bagi orang yang mendapatkannya.
 *  2. Penerbitan ulang MEMBATALKAN kunci lama. Kalau tidak, kunci yang bocor
 *     tetap hidup selamanya dan "terbitkan ulang" bukan tindakan pemulihan.
 *  3. Hanya Pemilik yang boleh menerbitkan. Kunci API bisa mengirim WhatsApp
 *     tanpa layar, tanpa jeda, tanpa penonton.
 */
class ApiKeyTerbitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Dituntut ada, tidak didaftarkan sendiri: pendaftaran mandiri membuat
        // kelas ini lulus walau wiring di routes/web.php lupa dipasang, sehingga
        // tidak ada satu pun cara menerbitkan kunci di aplikasi sungguhan
        // sementara CI tetap hijau.
        $this->assertTrue(Route::has('pengguna.api-key.terbit'),
            'Rute penerbitan kunci API belum dipasang di routes/web.php.');
    }

    public function test_kunci_diterbitkan_dan_ditampilkan_sekali(): void
    {
        $pemilik = User::factory()->pemilik()->create();
        $agen = User::factory()->agen()->create();

        $balasan = $this->actingAs($pemilik)
            ->post("/pengguna/{$agen->id}/api-key")
            ->assertRedirect();

        $kunci = $balasan->getSession()->get('api_key_baru');

        $this->assertIsString($kunci);
        $this->assertStringStartsWith(CekApiKey::AWALAN, $kunci);

        // Yang tersimpan sidiknya, bukan kuncinya. Ini satu-satunya alasan
        // "tampilkan lagi kunci saya" tidak bisa dibuat — dan itu memang harga
        // yang dibayar dengan sengaja.
        $tersimpan = $agen->fresh()->api_key;

        $this->assertNotSame($kunci, $tersimpan);
        $this->assertSame(CekApiKey::sidik($kunci), $tersimpan);
    }

    public function test_terbitkan_ulang_membatalkan_kunci_lama(): void
    {
        $pemilik = User::factory()->pemilik()->create();
        $agen = User::factory()->agen()->create();

        $pertama = $this->actingAs($pemilik)->post("/pengguna/{$agen->id}/api-key")
            ->getSession()->get('api_key_baru');

        $kedua = $this->actingAs($pemilik)->post("/pengguna/{$agen->id}/api-key")
            ->getSession()->get('api_key_baru');

        $this->assertNotSame($pertama, $kedua);

        // Kalau yang lama masih cocok, "terbitkan ulang" bukan tindakan
        // pemulihan — kunci yang bocor akan tetap hidup selamanya.
        $this->assertSame(CekApiKey::sidik($kedua), $agen->fresh()->api_key);
        $this->assertNotSame(CekApiKey::sidik($pertama), $agen->fresh()->api_key);
    }

    public function test_kunci_bisa_dicabut(): void
    {
        $pemilik = User::factory()->pemilik()->create();
        $agen = User::factory()->agen()->create();

        $this->actingAs($pemilik)->post("/pengguna/{$agen->id}/api-key");
        $this->assertNotNull($agen->fresh()->api_key);

        $this->actingAs($pemilik)->delete("/pengguna/{$agen->id}/api-key")->assertRedirect();

        $this->assertNull($agen->fresh()->api_key);
    }

    public function test_akun_nonaktif_tidak_bisa_diberi_kunci(): void
    {
        $pemilik = User::factory()->pemilik()->create();
        $agen = User::factory()->agen()->create();
        $agen->forceFill(['status' => 'nonaktif'])->save();

        // Kuncinya tidak akan pernah bisa dipakai (CekApiKey menolaknya), jadi
        // menerbitkannya hanya menciptakan rahasia yang beredar tanpa guna.
        $this->actingAs($pemilik)->post("/pengguna/{$agen->id}/api-key")->assertRedirect();

        $this->assertNull($agen->fresh()->api_key);
    }

    /**
     * Penerbitan duduk di area Pengguna — area yang hanya boleh dibuka Pemilik.
     * Kalau peran lain bisa menerbitkan kunci untuk dirinya sendiri, batas peran
     * yang dijaga seluruh sistem bisa dilangkahi lewat satu permintaan HTTP.
     */
    public function test_selain_pemilik_tidak_boleh_menerbitkan(): void
    {
        $korban = User::factory()->agen()->create();

        foreach (['admin', 'operator', 'agen', 'penaut'] as $peran) {
            $pelaku = User::factory()->{$peran}()->create();

            $this->actingAs($pelaku)
                ->post("/pengguna/{$korban->id}/api-key")
                ->assertForbidden();

            $this->actingAs($pelaku)
                ->post("/pengguna/{$pelaku->id}/api-key")
                ->assertForbidden();
        }

        $this->assertNull($korban->fresh()->api_key);
    }
}
