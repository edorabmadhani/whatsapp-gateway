<?php

namespace Tests\Feature;

use App\Services\Mpwa\MpwaClient;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Gerbanglah yang mengambil URL media, dan ia berdiri SEHOST dengan aplikasi.
 *
 * Artinya URL yang diterima apa adanya berubah jadi alat baca sumber daya
 * internal: `http://127.0.0.1:13715/...` membuat gerbang mengambil isinya dari
 * dalam jaringan lalu mengirimkannya keluar sebagai lampiran WhatsApp. Di
 * `wa_send_logs` jejaknya cuma terbaca "media terkirim".
 *
 * Permukaan itu terbuka lewat API publik: endpoint kirim dijaga
 * `api.kunci:inbox`, dan peran AGEN punya Area::INBOX — orang yang lewat layar
 * hanya boleh membaca dan membalas Inbox. Sebelum ada API dan penyusun pesan,
 * satu-satunya yang bisa mengisi URL adalah penyusun kampanye, sehingga
 * penjagaan skema saja masih masuk akal.
 *
 * Yang diuji di sini PERILAKUNYA: URL ke dalam ditolak SEBELUM satu permintaan
 * pun berangkat ke gerbang.
 */
class UrlMediaTidakBolehKeDalamTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Produksi memakai host publik. Kalau APP_URL dibiarkan
        // http://localhost seperti di mesin pengembang, `localhost` masuk daftar
        // izin dan justru kasus yang paling penting jadi tidak teruji.
        config()->set('app.url', 'https://panel.example.com');
        config()->set('whatsapp.gerbang.langsung', true);
        config()->set('whatsapp.gerbang.url', 'http://127.0.0.1:13715');
    }

    /** @return list<array{0: string}> */
    public static function urlKeDalam(): array
    {
        // Semuanya IP literal supaya tes tidak bergantung pada DNS.
        return [
            'loopback' => ['http://127.0.0.1:13715/creds'],
            'loopback IPv6' => ['http://[::1]/rahasia.png'],
            'jaringan privat 10.x' => ['http://10.0.0.5/laporan-internal.pdf'],
            'jaringan privat 192.168.x' => ['http://192.168.1.10/berkas.pdf'],
            'metadata link-local' => ['http://169.254.169.254/latest/meta-data/'],
            'skema berkas' => ['file:///etc/passwd'],
            'skema data' => ['data:text/plain;base64,aGFsbw=='],
        ];
    }

    #[DataProvider('urlKeDalam')]
    public function test_url_ke_jaringan_dalam_ditolak_tanpa_menyentuh_gerbang(string $url): void
    {
        Http::fake();

        $hasil = app(MpwaClient::class)->kirimMedia('dandy-01', '628123456789', $url, 'document');

        $this->assertFalse($hasil['ok'], "URL ke dalam LOLOS: {$url}");

        // Yang paling penting: tidak ada satu pun permintaan yang berangkat.
        // Menolak setelah gerbang menembak bukan penjagaan — berkasnya sudah
        // terambil dan sudah terkirim.
        Http::assertNothingSent();
    }

    public function test_host_aplikasi_sendiri_tetap_boleh(): void
    {
        // Media hasil unggahan dilayani dari host aplikasi. Kalau penjagaannya
        // ikut memblokir ini, seluruh fitur unggah mati.
        Http::fake(['*' => Http::response(['status' => true], 200)]);

        $hasil = app(MpwaClient::class)->kirimMedia(
            'dandy-01', '628123456789',
            'https://panel.example.com/storage/media/abc123.jpg', 'image',
        );

        $this->assertTrue($hasil['ok']);
    }
}
