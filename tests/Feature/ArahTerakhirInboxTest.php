<?php

namespace Tests\Feature;

use App\Models\Percakapan;
use App\Models\Pesan;
use App\Models\User;
use App\Models\WaDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Endpoint `/inbox/lonceng` — penanda yang menggerakkan lonceng notifikasi dan
 * lencana sidebar, dipanggil dari layout di halaman mana pun tiap 10 detik.
 *
 * Aturan yang dijaga di sini: HANYA pesan masuk yang menggeser penandanya.
 * Kalau salah, gejalanya menyebalkan dan tidak jelas asalnya — lonceng berbunyi
 * tiap kali kita membalas, atau berbunyi terus-menerus selama kampanye jalan.
 */
class ArahTerakhirInboxTest extends TestCase
{
    use RefreshDatabase;

    private function percakapan(): Percakapan
    {
        $device = WaDevice::create([
            'nama' => 'dandy-01',
            'status' => WaDevice::STATUS_CONNECTED,
            'aktif' => true,
            'kuota_harian' => 50,
        ]);

        return Percakapan::create([
            'wa_device_id' => $device->id,
            'nomor' => '628123456789',
            'nama' => 'Budi',
        ]);
    }

    private function penanda(?User $sebagai = null): array
    {
        return $this->actingAs($sebagai ?? User::factory()->pemilik()->create())
            ->getJson('/inbox/lonceng')
            ->assertOk()
            ->json();
    }

    public function test_pesan_masuk_menggeser_penanda(): void
    {
        $p = $this->percakapan();
        $p->catat(Pesan::MASUK, 'Halo, saya tertarik');

        $this->assertNotNull($this->penanda()['terbaru']);
    }

    /**
     * `max()` melewati cast model dan mengembalikan string mentah
     * "Y-m-d H:i:s". Bentuk berspasi tanpa zona waktu itu diperlakukan
     * berbeda-beda oleh peramban — Safari bisa menghasilkan Invalid Date,
     * dan lonceng jadi tidak pernah berbunyi tanpa satu pun pesan error.
     */
    public function test_penanda_waktu_berbentuk_iso8601_dengan_zona_waktu(): void
    {
        $p = $this->percakapan();
        $p->catat(Pesan::MASUK, 'Halo');

        $terbaru = $this->penanda()['terbaru'];

        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/',
            $terbaru,
            "Penanda waktu harus ISO8601 lengkap dengan offset, dapat: {$terbaru}",
        );
    }

    public function test_balasan_kita_tidak_menggeser_penanda(): void
    {
        // Inilah yang mencegah lonceng berbunyi untuk pesan kita sendiri.
        $p = $this->percakapan();
        $p->catat(Pesan::KELUAR, 'Terima kasih, berikut infonya', Pesan::SUMBER_MANUAL);

        $this->assertNull($this->penanda()['terbaru']);
    }

    public function test_pesan_kampanye_tidak_menggeser_penanda(): void
    {
        // Kampanye mengirim ratusan pesan; kalau ini ikut terhitung, loncengnya
        // berbunyi terus-menerus tanpa ada seorang pun yang membalas.
        $p = $this->percakapan();
        $p->catat(Pesan::KELUAR, 'Promo spesial hari ini', Pesan::SUMBER_KAMPANYE);

        $this->assertNull($this->penanda()['terbaru']);
    }

    public function test_balasan_penerima_setelah_kampanye_menggeser_penanda(): void
    {
        // Urutan yang paling sering terjadi di lapangan: kita kirim kampanye,
        // lalu orangnya membalas. Inilah momen lonceng HARUS berbunyi.
        $p = $this->percakapan();
        $p->catat(Pesan::KELUAR, 'Promo spesial hari ini', Pesan::SUMBER_KAMPANYE);
        $p->catat(Pesan::MASUK, 'Berapa harganya?');

        $this->assertNotNull($this->penanda()['terbaru']);
    }

    public function test_balasan_kita_sesudahnya_tidak_memundurkan_penanda(): void
    {
        // Penanda hanya boleh maju. Kalau balasan kita membuatnya mundur,
        // pesan masuk BERIKUTNYA yang lebih lama dari itu tidak akan berbunyi.
        $p = $this->percakapan();
        $p->catat(Pesan::MASUK, 'Berapa harganya?');
        $sesudahMasuk = $this->penanda()['terbaru'];

        $p->catat(Pesan::KELUAR, 'Rp 150.000', Pesan::SUMBER_MANUAL);

        $this->assertSame($sesudahMasuk, $this->penanda()['terbaru']);
    }

    public function test_hitungan_belum_dibaca_ikut_dikirim_untuk_lencana(): void
    {
        $p = $this->percakapan();
        $p->catat(Pesan::MASUK, 'Halo');
        $p->catat(Pesan::MASUK, 'Masih buka?');

        $this->assertSame(2, $this->penanda()['belum_dibaca']);
    }

    public function test_inbox_kosong_tidak_membuat_endpoint_gagal(): void
    {
        $this->assertNull($this->penanda()['terbaru']);
        $this->assertSame(0, $this->penanda()['belum_dibaca']);
    }

    public function test_peran_tanpa_inbox_ditolak(): void
    {
        // Penaut tidak punya menu Inbox, jadi tidak boleh memantaunya juga —
        // layout memang tidak memanggilnya, tapi penjaganya tetap harus ada.
        $this->actingAs(User::factory()->penaut()->create())
            ->getJson('/inbox/lonceng')
            ->assertForbidden();
    }
}
