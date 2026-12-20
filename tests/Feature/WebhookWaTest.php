<?php

namespace Tests\Feature;

use App\Models\BalasanOtomatis;
use App\Models\Kampanye;
use App\Models\Percakapan;
use App\Models\Pesan;
use App\Models\Sasaran;
use App\Models\WaDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebhookWaTest extends TestCase
{
    use RefreshDatabase;

    private string $rahasia = 'rahasia-uji';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.mpwa.webhook_secret' => $this->rahasia]);
    }

    private function device(): WaDevice
    {
        return WaDevice::create([
            'nama' => 'dandy-01',
            'status' => WaDevice::STATUS_CONNECTED,
            'aktif' => true,
            'kuota_harian' => 50,
        ]);
    }

    private function kampanyeDenganSasaran(string $nomor): Kampanye
    {
        $k = Kampanye::create([
            'nama' => 'Promo',
            'pesan' => 'Halo {nama}',
            'jam_mulai' => '00:00',
            'jam_selesai' => '23:59',
            'jeda_min' => 5,
            'jeda_maks' => 10,
            'status' => Kampanye::STATUS_BERJALAN,
        ]);

        Sasaran::create([
            'kampanye_id' => $k->id,
            'nama' => 'Budi',
            'nomor' => $nomor,
            'status' => Sasaran::STATUS_TERKIRIM,
            'dikirim_pada' => now(),
        ]);

        return $k;
    }

    private function kirimWebhook(array $ubah = [], ?string $rahasia = null, string $device = 'dandy-01')
    {
        return $this->postJson(
            '/api/webhook/wa?rahasia='.($rahasia ?? $this->rahasia).'&device='.$device,
            array_merge([
                'message' => 'iya minat',
                // Bentuk asli dari gerbang: nomor telanjang, tanpa akhiran JID.
                'from' => '628123456789',
                'name' => 'Budi',
            ], $ubah)
        );
    }

    // ---- Penjagaan ---------------------------------------------------------

    public function test_menolak_tanpa_rahasia(): void
    {
        $this->device();

        $this->kirimWebhook(rahasia: 'salah')->assertStatus(403);
        $this->assertDatabaseCount('percakapan', 0);
    }

    public function test_rahasia_kosong_berarti_pintu_tertutup(): void
    {
        config(['services.mpwa.webhook_secret' => '']);
        $this->device();

        $this->kirimWebhook(rahasia: '')->assertStatus(403);
    }

    public function test_tidak_butuh_csrf(): void
    {
        // Gerbang bukan peramban — tidak punya token CSRF.
        $this->device();

        $this->kirimWebhook()->assertOk();
    }

    public function test_mengabaikan_device_tak_dikenal(): void
    {
        $this->device();

        $this->kirimWebhook(device: 'entah-apa')->assertOk();
        $this->assertDatabaseCount('percakapan', 0);
    }

    public function test_mengabaikan_pesan_grup(): void
    {
        $this->device();

        // Di grup, `participant` adalah pengirim di dalam grup — berbeda dari `from`.
        $this->kirimWebhook(['participant' => '628999999999@s.whatsapp.net'])->assertOk();
        $this->assertDatabaseCount('percakapan', 0);
    }

    public function test_chat_pribadi_tetap_masuk_walau_participant_terisi(): void
    {
        // Gerbang mengisi `participant` juga untuk chat pribadi, dengan bentuk
        // ber-JID sedangkan `from` berupa nomor telanjang. Pernah membuat SEMUA
        // pesan pribadi terbuang karena dibandingkan mentah-mentah.
        $this->device();

        $this->kirimWebhook([
            'from' => '628123456789',
            'participant' => '628123456789@s.whatsapp.net',
        ])->assertOk();

        $this->assertDatabaseCount('percakapan', 1);
    }

    // ---- Penyimpanan percakapan -------------------------------------------

    public function test_menyimpan_pesan_masuk(): void
    {
        $device = $this->device();

        $this->kirimWebhook(['message' => 'halo saya minat'])->assertOk();

        $p = Percakapan::first();
        $this->assertSame('628123456789', $p->nomor);
        $this->assertSame('Budi', $p->nama);
        $this->assertSame(1, $p->belum_dibaca);
        $this->assertSame($device->id, $p->wa_device_id);
        $this->assertSame('halo saya minat', $p->pesan()->first()->isi);
        $this->assertSame(Pesan::MASUK, $p->pesan()->first()->arah);
    }

    public function test_pesan_kedua_masuk_ke_percakapan_yang_sama(): void
    {
        $this->device();

        $this->kirimWebhook(['message' => 'satu']);
        $this->kirimWebhook(['message' => 'dua']);

        $this->assertDatabaseCount('percakapan', 1);
        $this->assertSame(2, Percakapan::first()->pesan()->where('arah', Pesan::MASUK)->count());
    }

    // ---- Corong balasan bertingkat ----------------------------------------

    public function test_balasan_pertama_memicu_skrip_urutan_satu(): void
    {
        $this->device();
        $k = $this->kampanyeDenganSasaran('628123456789');
        BalasanOtomatis::create(['kampanye_id' => $k->id, 'urutan' => 1, 'isi' => 'Terima kasih {nama}, ini detailnya…']);
        BalasanOtomatis::create(['kampanye_id' => $k->id, 'urutan' => 2, 'isi' => 'Mau saya kirim brosurnya?']);

        $res = $this->kirimWebhook(['message' => 'minat']);

        // Bentuk balasan HARUS tanpa kunci `type` — lihat alasannya di controller.
        $res->assertOk()->assertExactJson(['text' => 'Terima kasih Budi, ini detailnya…']);
        $this->assertSame(1, Sasaran::first()->langkah_balasan);
    }

    public function test_balasan_kedua_memicu_skrip_urutan_dua(): void
    {
        $this->device();
        $k = $this->kampanyeDenganSasaran('628123456789');
        BalasanOtomatis::create(['kampanye_id' => $k->id, 'urutan' => 1, 'isi' => 'Balasan satu']);
        BalasanOtomatis::create(['kampanye_id' => $k->id, 'urutan' => 2, 'isi' => 'Balasan dua']);

        $this->kirimWebhook(['message' => 'pertama'])->assertJson(['text' => 'Balasan satu']);
        $this->kirimWebhook(['message' => 'kedua'])->assertJson(['text' => 'Balasan dua']);

        $this->assertSame(2, Sasaran::first()->langkah_balasan);
    }

    public function test_berhenti_membalas_saat_skrip_habis(): void
    {
        $this->device();
        $k = $this->kampanyeDenganSasaran('628123456789');
        BalasanOtomatis::create(['kampanye_id' => $k->id, 'urutan' => 1, 'isi' => 'Satu-satunya balasan']);

        $this->kirimWebhook(['message' => 'a'])->assertJson(['text' => 'Satu-satunya balasan']);

        // Balasan berikutnya tidak dijawab otomatis — diserahkan ke manusia.
        $this->kirimWebhook(['message' => 'b'])->assertOk()->assertContent('false');
    }

    public function test_langkah_tetap_naik_walau_skripnya_belum_ada(): void
    {
        // Kalau langkah tidak naik, menambahkan skrip belakangan akan membuat
        // orang ini menerima urutan 1 padahal sudah lama berbalas-balasan.
        $this->device();
        $this->kampanyeDenganSasaran('628123456789');

        $this->kirimWebhook(['message' => 'a']);
        $this->kirimWebhook(['message' => 'b']);

        $this->assertSame(2, Sasaran::first()->langkah_balasan);
    }

    public function test_percakapan_di_luar_kampanye_tidak_dibalas_otomatis(): void
    {
        $this->device();

        $this->kirimWebhook(['message' => 'halo'])->assertOk()->assertContent('false');
        $this->assertDatabaseCount('percakapan', 1);
    }

    public function test_balasan_otomatis_ikut_tercatat_di_riwayat(): void
    {
        $this->device();
        $k = $this->kampanyeDenganSasaran('628123456789');
        BalasanOtomatis::create(['kampanye_id' => $k->id, 'urutan' => 1, 'isi' => 'Jawaban otomatis']);

        $this->kirimWebhook(['message' => 'minat']);

        $keluar = Percakapan::first()->pesan()->where('arah', Pesan::KELUAR)->first();
        $this->assertSame('Jawaban otomatis', $keluar->isi);
        $this->assertSame(Pesan::SUMBER_OTOMATIS, $keluar->sumber);
    }

    public function test_balasan_tidak_boleh_memuat_kunci_type(): void
    {
        // Kalau `type` ikut terkirim, gerbang mengarahkannya ke jalur media dan
        // pesannya tidak pernah sampai — pernah terjadi di produksi.
        $this->device();
        $k = $this->kampanyeDenganSasaran('628123456789');
        BalasanOtomatis::create(['kampanye_id' => $k->id, 'urutan' => 1, 'isi' => 'Halo']);

        $res = $this->kirimWebhook(['message' => 'a']);

        $this->assertArrayNotHasKey('type', $res->json());
        $this->assertSame(['text' => 'Halo'], $res->json());
    }

    public function test_skrip_nonaktif_dilewati(): void
    {
        $this->device();
        $k = $this->kampanyeDenganSasaran('628123456789');
        BalasanOtomatis::create(['kampanye_id' => $k->id, 'urutan' => 1, 'isi' => 'Mati', 'aktif' => false]);

        $this->kirimWebhook(['message' => 'a'])->assertContent('false');
    }
}
