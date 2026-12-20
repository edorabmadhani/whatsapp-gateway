<?php

namespace Tests\Feature;

use App\Models\Pesan;
use App\Models\WaDevice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Pesan non-teks (voice note, stiker, foto polos, lokasi) TIDAK boleh dibuang.
 *
 * Dulu webhook membuang semua payload ber-isi kosong — padahal voice note,
 * stiker, foto tanpa caption, dan lokasi semuanya tiba dengan message kosong
 * tapi `type` terisi. Di HP terlihat, di sistem tidak ada jejaknya sama sekali:
 * porsi terbesar keluhan "chat tidak sinkron antara sistem dan perangkat".
 */
class PesanNonTeksMasukTest extends TestCase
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
                'message' => '',
                'from' => '628123456789',
                'name' => 'Budi',
            ], $ubah)
        );
    }

    public function test_voice_note_tercatat_dengan_placeholder(): void
    {
        $this->kirim(['type' => 'audio'])->assertOk();

        $pesan = Pesan::sole();
        $this->assertSame('[Pesan suara]', $pesan->isi);
        $this->assertSame('media', $pesan->tipe);
    }

    public function test_stiker_dan_lokasi_tercatat(): void
    {
        $this->kirim(['type' => 'sticker']);
        $this->kirim(['type' => 'locationMessage']);

        $this->assertSame(2, Pesan::count());
        $this->assertSame(['[Stiker]', '[Lokasi]'], Pesan::orderBy('id')->pluck('isi')->all());
        $this->assertSame(['stiker', 'lokasi'], Pesan::orderBy('id')->pluck('tipe')->all());
    }

    public function test_foto_bercaption_menyimpan_caption_dan_lampiran(): void
    {
        Storage::fake('public');

        // PNG 1x1 sah — MIME diperiksa dari isi berkas, jadi harus gambar asli.
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');

        $this->kirim([
            'message' => 'ini bukti transfer',
            'type' => 'image',
            'bufferImage' => base64_encode($png),
        ])->assertOk();

        $pesan = Pesan::sole();
        $this->assertSame('ini bukti transfer', $pesan->isi);
        $this->assertSame('media', $pesan->tipe);
        $this->assertNotNull($pesan->media_url, 'Lampiran foto harus tersimpan dan ber-URL.');
    }

    public function test_buffer_bukan_gambar_dilewati_tapi_pesan_tetap_tercatat(): void
    {
        Storage::fake('public');

        // Mengaku image tapi isinya teks — MIME dari isi tidak cocok, lampiran
        // dilewati. PESANNYA sendiri tidak boleh ikut hilang.
        $this->kirim([
            'type' => 'image',
            'bufferImage' => base64_encode('bukan gambar sama sekali'),
        ])->assertOk();

        $pesan = Pesan::sole();
        $this->assertSame('[Foto]', $pesan->isi);
        $this->assertNull($pesan->media_url);
    }

    public function test_payload_kosong_total_tetap_dibuang(): void
    {
        // Regresi: tanpa isi DAN tanpa jenis memang bukan pesan.
        $this->kirim([])->assertOk();

        $this->assertSame(0, Pesan::count());
    }
}
