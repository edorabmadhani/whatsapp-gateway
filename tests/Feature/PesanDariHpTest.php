<?php

namespace Tests\Feature;

use App\Models\Percakapan;
use App\Models\Pesan;
use App\Models\WaDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Balasan yang diketik pemilik nomor LANGSUNG DARI HP-nya harus ikut tercatat.
 *
 * Gerbang meneruskannya dengan penanda `dari_saya=1` (fromMe di upsert hanya
 * datang dari perangkat lain — kiriman lewat socket sistem tidak memicu event
 * karena emitOwnEvents: false, jadi tidak ada risiko dobel). Sebelum ini,
 * pesan fromMe DIBUANG di gerbang: percakapan di sistem kehilangan separuh
 * dialog dan tampak "tidak sinkron" dengan perangkat — persis keluhan pemilik.
 */
class PesanDariHpTest extends TestCase
{
    use RefreshDatabase;

    private string $rahasia = 'rahasia-uji';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.mpwa.webhook_secret' => $this->rahasia]);

        WaDevice::create([
            'nama' => 'dandy-01',
            'status' => WaDevice::STATUS_CONNECTED,
            'aktif' => true,
            'kuota_harian' => 50,
        ]);
    }

    private function kirim(array $ubah = [])
    {
        return $this->postJson(
            '/api/webhook/wa?rahasia='.$this->rahasia.'&device=dandy-01',
            array_merge([
                'message' => 'oke, saya proses ya',
                // `from` pada payload dari_saya adalah LAWAN CHAT, bukan nomor
                // sendiri — bentuk persis seperti yang dikirim gerbang.
                'from' => '628123456789',
                'name' => '',
                'dari_saya' => 1,
            ], $ubah)
        );
    }

    public function test_pesan_dari_hp_tercatat_sebagai_keluar(): void
    {
        $this->kirim()->assertOk();

        $pesan = Pesan::sole();
        $this->assertSame(Pesan::KELUAR, $pesan->arah);
        $this->assertSame(Pesan::SUMBER_HP, $pesan->sumber);
        $this->assertSame('oke, saya proses ya', $pesan->isi);

        // Masuk ke percakapan lawan chat yang benar.
        $this->assertSame('628123456789', Percakapan::sole()->nomor);
    }

    public function test_pesan_dari_hp_tidak_menaikkan_belum_dibaca(): void
    {
        // Ini pesan yang DITULIS pemiliknya sendiri — menandainya "belum
        // dibaca" berarti lonceng berbunyi untuk pesan yang ia ketik sendiri.
        $this->kirim();

        $this->assertSame(0, (int) Percakapan::sole()->belum_dibaca);
    }

    public function test_pesan_dari_hp_tidak_memicu_balasan_otomatis(): void
    {
        // Balasan otomatis dipicu pesan MASUK dari kontak kampanye. Pesan
        // sendiri bukan pesan masuk; kalau ikut memicu, sistem membalas
        // pemiliknya sendiri.
        $balasan = $this->kirim();
        $balasan->assertOk();
        $this->assertSame('false', $balasan->getContent(),
            'Webhook harus membalas false (tanpa balasan otomatis) untuk pesan sendiri.');

        // Hanya satu baris pesan (yang dari HP) — tidak ada balasan otomatis
        // yang ikut tercatat.
        $this->assertSame(1, Pesan::count());
    }

    public function test_pesan_masuk_biasa_tetap_masuk(): void
    {
        // Regresi: penanganan dari_saya tidak boleh mengubah jalur normal.
        $this->kirim(['dari_saya' => 0, 'message' => 'halo kak'])->assertOk();

        $pesan = Pesan::sole();
        $this->assertSame(Pesan::MASUK, $pesan->arah);
        $this->assertSame(1, (int) Percakapan::sole()->belum_dibaca);
    }
}
