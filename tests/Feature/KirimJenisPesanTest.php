<?php

namespace Tests\Feature;

use App\Services\Mpwa\MpwaClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Kirim jenis pesan selain teks: media, stiker, lokasi, kartu nama, polling,
 * tombol, daftar, dan kartu produk.
 *
 * Yang diuji di sini BUKAN "apakah pesannya sampai" — itu urusan WhatsApp —
 * melainkan dua hal yang benar-benar bisa rusak diam-diam di sisi kita:
 *
 *  1. Setiap metode menembak endpoint yang benar dengan field yang benar.
 *     Salah nama field tidak pernah muncul sebagai galat: gerbang membalas
 *     HTTP 200 dengan status:false, atau lebih buruk, mengirim pesan yang
 *     isinya tidak sesuai ke pelanggan.
 *  2. Masukan buruk ditolak SEBELUM gerbang ditembak. Sebagian besar
 *     penjagaan di gerbang memakai truthiness JavaScript dan membalas 'Check
 *     your parameter' tanpa menyebut field mana yang salah — pesan itu
 *     mustahil diterjemahkan jadi keterangan yang berguna untuk pengguna.
 *
 * Satu `Http::fake` per metode tes, tanpa kecuali: fake kedua di tes yang sama
 * menimpa yang pertama dan membuat assertion-nya menguji hal lain daripada
 * yang tertulis di namanya.
 */
class KirimJenisPesanTest extends TestCase
{
    private function klien(bool $langsung = true): MpwaClient
    {
        return new MpwaClient(
            baseUrl: 'https://perantara.uji',
            apiKey: 'kunci-uji',
            timeout: 3,
            langsung: $langsung,
            gerbangUrl: 'http://gerbang.uji',
            gerbangSecret: 'rahasia-uji',
        );
    }

    /** Balasan sukses gerbang: {status:true, data:<WAMessage mentah>}. */
    private function gerbangSukses(): void
    {
        Http::fake(['*' => Http::response(['status' => true, 'data' => ['key' => ['id' => 'ABC123']]])]);
    }

    public function test_media_gambar_menembak_endpoint_media(): void
    {
        $this->gerbangSukses();

        $hasil = $this->klien()->kirimMedia('dandy-01', '628123456789', 'https://cdn.uji/promo.jpg', 'image', 'Promo hari ini');

        $this->assertTrue($hasil['ok']);

        Http::assertSent(function (Request $r) {
            return $r->url() === 'http://gerbang.uji/backend-send-media'
                && $r['token'] === 'dandy-01'
                && $r['number'] === '628123456789'
                && $r['type'] === 'image'
                && $r['url'] === 'https://cdn.uji/promo.jpg'
                && $r['caption'] === 'Promo hari ini'
                // `filename` hanya dipakai jalur dokumen; mengirimnya untuk
                // gambar cuma bikin pembaca kode berikutnya salah sangka.
                && ! isset($r['filename']);
        });
    }

    public function test_dokumen_selalu_membawa_filename(): void
    {
        // Kalau `filename` dikosongkan, gerbang menebaknya dengan regex lalu
        // membaca hasilnya tanpa memeriksa null — URL tanpa titik sesudah
        // garis miring terakhir membuat gerbang melempar dan Express membalas
        // HTML 500. Jadi field ini WAJIB selalu terisi dari sisi kita.
        $this->gerbangSukses();

        $this->klien()->kirimMedia('dandy-01', '628123456789', 'https://cdn.uji/berkas/invoice-01.pdf', 'document');

        Http::assertSent(function (Request $r) {
            return $r->url() === 'http://gerbang.uji/backend-send-media'
                && $r['type'] === 'document'
                && $r['filename'] === 'invoice-01.pdf';
        });
    }

    public function test_tipe_media_asing_ditolak_tanpa_menembak_gerbang(): void
    {
        // Gerbang tidak punya daftar tipe: apa pun selain audio/image/video
        // dikirim sebagai DOKUMEN. Jadi 'gambar' tidak akan gagal di sana — ia
        // sampai ke pelanggan sebagai lampiran dokumen.
        Http::fake();

        $hasil = $this->klien()->kirimMedia('dandy-01', '628123456789', 'https://cdn.uji/promo.jpg', 'gambar');

        $this->assertFalse($hasil['ok']);
        $this->assertStringContainsString('Tipe media', (string) $hasil['pesan']);
        Http::assertNothingSent();
    }

    public function test_media_dengan_skema_bukan_http_ditolak(): void
    {
        Http::fake();

        $hasil = $this->klien()->kirimMedia('dandy-01', '628123456789', 'file:///etc/passwd', 'document');

        $this->assertFalse($hasil['ok']);
        $this->assertStringContainsString('http', (string) $hasil['pesan']);
        Http::assertNothingSent();
    }

    public function test_stiker_menembak_endpoint_stiker(): void
    {
        $this->gerbangSukses();

        $hasil = $this->klien()->kirimStiker('dandy-01', '628123456789', 'https://cdn.uji/stiker.webp');

        $this->assertTrue($hasil['ok']);

        Http::assertSent(function (Request $r) {
            return $r->url() === 'http://gerbang.uji/backend-send-sticker'
                && $r['token'] === 'dandy-01'
                && $r['number'] === '628123456789'
                && $r['url'] === 'https://cdn.uji/stiker.webp';
        });
    }

    public function test_stiker_menolak_path_berkas_lokal_gerbang(): void
    {
        // Field-nya bernama `url`, tapi gerbang membaca BERKAS LOKAL untuk apa
        // pun yang tidak diawali http(s). Meneruskan masukan pengguna apa
        // adanya berarti siapa pun yang boleh mengirim stiker bisa menyuruh
        // gerbang membaca kredensial sesi WhatsApp lalu mengirimkannya keluar
        // sebagai gambar.
        Http::fake();

        $hasil = $this->klien()->kirimStiker('dandy-01', '628123456789', '/var/www/credentials/dandy-01/creds.json');

        $this->assertFalse($hasil['ok']);
        Http::assertNothingSent();
    }

    public function test_lokasi_dikirim_sebagai_json_bertipe_angka(): void
    {
        // Lewat form-urlencoded koordinat tiba di gerbang sebagai STRING dan
        // diteruskan apa adanya ke degreesLatitude/degreesLongitude milik
        // Baileys yang menuntut number — penyandian proto gagal dan balasannya
        // berbunyi 'Check your whatsapp connection', menuduh sesi padahal yang
        // salah tipe datanya.
        $this->gerbangSukses();

        $hasil = $this->klien()->kirimLokasi('dandy-01', '628123456789', -6.2, 106.8, 'Kantor');

        $this->assertTrue($hasil['ok']);

        Http::assertSent(function (Request $r) {
            return $r->url() === 'http://gerbang.uji/backend-send-location'
                && $r->isJson()
                && str_contains($r->body(), '"latitude":-6.2')
                && str_contains($r->body(), '"longitude":106.8');
        });
    }

    public function test_koordinat_di_luar_rentang_ditolak(): void
    {
        Http::fake();

        $hasil = $this->klien()->kirimLokasi('dandy-01', '628123456789', 95.0, 106.8);

        $this->assertFalse($hasil['ok']);
        $this->assertStringContainsString('Latitude', (string) $hasil['pesan']);
        Http::assertNothingSent();
    }

    public function test_koordinat_nol_ditolak_dengan_alasan_yang_jelas(): void
    {
        // Nol itu koordinat yang SAH, tapi guard gerbang `if (latitude &&
        // longitude)` membacanya sebagai "parameter tidak dikirim". Ditolak di
        // sini supaya alasannya terbaca, bukan dikirim lalu kembali sebagai
        // 'Check your parameter'.
        Http::fake();

        $hasil = $this->klien()->kirimLokasi('dandy-01', '628123456789', 0.0, 106.8);

        $this->assertFalse($hasil['ok']);
        $this->assertStringContainsString('0', (string) $hasil['pesan']);
        Http::assertNothingSent();
    }

    public function test_vcard_menormalkan_nomor_kontak_di_dalam_kartu(): void
    {
        // Gerbang menempelkan nomor MENTAH ke `waid=` dan `TEL:+`. Nomor
        // berformat lokal menghasilkan kartu yang tampak benar tapi tidak bisa
        // ditekan untuk memulai chat.
        $this->gerbangSukses();

        $hasil = $this->klien()->kirimVcard('dandy-01', '628123456789', 'Budi Santoso', '0812-3456-7890');

        $this->assertTrue($hasil['ok']);

        Http::assertSent(function (Request $r) {
            return $r->url() === 'http://gerbang.uji/backend-send-vcard'
                && $r['name'] === 'Budi Santoso'
                && $r['phone'] === '6281234567890'
                // Tujuan tetap `number`; `phone` adalah isi kartunya.
                && $r['number'] === '628123456789';
        });
    }

    public function test_polling_mengirim_options_sebagai_string_json(): void
    {
        // Gerbang menjalankan JSON.parse(options): array asli membuatnya
        // melempar SyntaxError dan Express membalas HTML 500. Sementara
        // `countable` harus tetap ANGKA karena diteruskan apa adanya ke
        // selectableCount milik Baileys.
        $this->gerbangSukses();

        $hasil = $this->klien()->kirimPolling('dandy-01', '628123456789', 'Ikut acara?', ['Ya', 'Tidak']);

        $this->assertTrue($hasil['ok']);

        Http::assertSent(function (Request $r) {
            return $r->url() === 'http://gerbang.uji/backend-send-poll'
                && $r->isJson()
                && $r['name'] === 'Ikut acara?'
                && $r['options'] === '["Ya","Tidak"]'
                && str_contains($r->body(), '"countable":1');
        });
    }

    public function test_polling_boleh_banyak_menaikkan_countable(): void
    {
        $this->gerbangSukses();

        $this->klien()->kirimPolling('dandy-01', '628123456789', 'Pilih hari', ['Senin', 'Selasa', 'Rabu'], true);

        Http::assertSent(fn (Request $r) => str_contains($r->body(), '"countable":3'));
    }

    public function test_polling_kurang_dari_dua_pilihan_ditolak(): void
    {
        Http::fake();

        $hasil = $this->klien()->kirimPolling('dandy-01', '628123456789', 'Ikut acara?', ['Ya']);

        $this->assertFalse($hasil['ok']);
        $this->assertStringContainsString('minimal 2 pilihan', (string) $hasil['pesan']);
        Http::assertNothingSent();
    }

    public function test_polling_dengan_pilihan_kembar_ditolak(): void
    {
        // Suara polling kembali sebagai hash dari TEKS pilihan, bukan nomor
        // urut — dua pilihan yang sama persis membuat suaranya tidak bisa
        // dibedakan lagi.
        Http::fake();

        $hasil = $this->klien()->kirimPolling('dandy-01', '628123456789', 'Ikut acara?', ['Ya', 'Ya']);

        $this->assertFalse($hasil['ok']);
        $this->assertStringContainsString('sama persis', (string) $hasil['pesan']);
        Http::assertNothingSent();
    }

    public function test_tombol_mengirim_json_valid_dan_gambar_wajib(): void
    {
        // `image` ikut diperiksa guard gerbang walau tombol tidak butuh gambar;
        // tanpa field itu permintaan ditolak dengan 'Check your parameterr'.
        $this->gerbangSukses();

        $hasil = $this->klien()->kirimTombol('dandy-01', '628123456789', 'Mau lanjut?', [
            'Ya, lanjut',
            ['teks' => 'Buka katalog', 'tipe' => 'tautan', 'url' => 'https://toko.uji/katalog'],
            ['teks' => 'Salin kode', 'tipe' => 'salin', 'kode' => 'DISKON10'],
            ['teks' => 'Telepon', 'tipe' => 'telepon', 'nomor' => '0812-3456-7890'],
        ], 'Balas kapan saja');

        $this->assertTrue($hasil['ok']);

        Http::assertSent(function (Request $r) {
            $tombol = json_decode((string) $r['button'], true);

            return $r->url() === 'http://gerbang.uji/backend-send-button'
                && $r['message'] === 'Mau lanjut?'
                && $r['footer'] === 'Balas kapan saja'
                && is_string($r['image']) && $r['image'] !== ''
                && $tombol[0] === ['type' => 'reply', 'displayText' => 'Ya, lanjut']
                && $tombol[1] === ['type' => 'url', 'displayText' => 'Buka katalog', 'url' => 'https://toko.uji/katalog']
                && $tombol[2] === ['type' => 'copy', 'displayText' => 'Salin kode', 'copyCode' => 'DISKON10']
                && $tombol[3] === ['type' => 'call', 'displayText' => 'Telepon', 'phoneNumber' => '6281234567890'];
        });
    }

    public function test_tipe_tombol_asing_ditolak(): void
    {
        // Tipe di luar keempat yang dikenali membuat gerbang menghasilkan
        // buttonParamsJson KOSONG: tombolnya terkirim, tampak normal, tapi
        // tidak melakukan apa-apa saat ditekan — tanpa satu pun galat.
        Http::fake();

        $hasil = $this->klien()->kirimTombol('dandy-01', '628123456789', 'Mau lanjut?', [
            ['teks' => 'Kirim lokasi', 'tipe' => 'lokasi'],
        ]);

        $this->assertFalse($hasil['ok']);
        $this->assertStringContainsString('Tipe tombol', (string) $hasil['pesan']);
        Http::assertNothingSent();
    }

    public function test_daftar_mengisi_title_dan_button_text_dengan_label_yang_sama(): void
    {
        // `title` wajib non-kosong agar lolos guard padahal tidak pernah
        // dibaca; judul yang benar-benar tampil diambil dari `buttonText`.
        $this->gerbangSukses();

        $hasil = $this->klien()->kirimDaftar('dandy-01', '628123456789', 'Silakan pilih paket', [
            ['judul' => 'Paket', 'baris' => [
                ['judul' => 'Paket A', 'deskripsi' => 'Rp10.000', 'id' => 'paket-a'],
                'Paket B',
            ]],
        ], 'Lihat paket', 'Berlaku hari ini');

        $this->assertTrue($hasil['ok']);

        Http::assertSent(function (Request $r) {
            $bagian = json_decode((string) $r['list'], true);

            return $r->url() === 'http://gerbang.uji/backend-send-list'
                && $r['text'] === 'Silakan pilih paket'
                && $r['title'] === 'Lihat paket'
                && $r['buttonText'] === 'Lihat paket'
                && $r['footer'] === 'Berlaku hari ini'
                && is_string($r['image']) && $r['image'] !== ''
                && $bagian[0]['title'] === 'Paket'
                && $bagian[0]['rows'][0] === ['title' => 'Paket A', 'description' => 'Rp10.000', 'id' => 'paket-a']
                && $bagian[0]['rows'][1] === ['title' => 'Paket B'];
        });
    }

    public function test_bagian_daftar_tanpa_baris_ditolak(): void
    {
        // Gerbang memanggil sectionData.rows.map() tanpa penjagaan; bagian
        // tanpa rows melempar lalu membalas 'Check your whatsapp connection' —
        // menuduh sesi padahal bentuk datanya yang salah.
        Http::fake();

        $hasil = $this->klien()->kirimDaftar('dandy-01', '628123456789', 'Silakan pilih', [
            ['judul' => 'Paket'],
        ], 'Lihat paket');

        $this->assertFalse($hasil['ok']);
        $this->assertStringContainsString('baris', (string) $hasil['pesan']);
        Http::assertNothingSent();
    }

    public function test_gambar_header_dari_pemanggil_dipakai_untuk_tombol_dan_daftar(): void
    {
        // Placeholder bawaan menuntut gerbang bisa menembak internet. Pemanggil
        // yang punya gambar sendiri harus bisa memakainya — argumen tambahan di
        // ujung, jadi pemanggil lama tetap sah.
        $this->gerbangSukses();

        $k = $this->klien();
        $k->kirimTombol('dandy-01', '628123456789', 'Halo', ['Ya'], null, 'https://cdn.uji/header.png');
        $k->kirimDaftar('dandy-01', '628123456789', 'Pilih', [['judul' => 'A', 'baris' => ['A1']]], 'Lihat', null, 'https://cdn.uji/header.png');

        Http::assertSentCount(2);

        // DUA ASERSI TERPISAH, masing-masing mengunci endpointnya.
        //
        // Satu `assertSent` untuk keduanya lolos kalau CUKUP SATU permintaan yang
        // cocok — jadi separuh nama tes ini ("dan daftar") tidak teruji sama
        // sekali. Terbukti lewat uji mutasi: membuang gambar pemanggil khusus
        // untuk pesan DAFTAR dan menggantinya dengan placeholder tetap membuat
        // seluruh kelas ini hijau.
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/backend-send-button')
            && $r['image'] === 'https://cdn.uji/header.png');

        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/backend-send-list')
            && $r['image'] === 'https://cdn.uji/header.png');
    }

    public function test_gambar_header_bukan_url_ditolak(): void
    {
        Http::fake();

        $hasil = $this->klien()->kirimTombol('dandy-01', '628123456789', 'Halo', ['Ya'], null, 'gambar-lokal.png');

        $this->assertFalse($hasil['ok']);
        $this->assertStringContainsString('gambar header', (string) $hasil['pesan']);
        Http::assertNothingSent();
    }

    public function test_produk_memetakan_field_dan_membuang_yang_kosong(): void
    {
        // Field opsional yang kosong TIDAK boleh ikut dikirim: gerbang memasang
        // nilai baku dengan `??` yang cuma menangkap null/undefined, sehingga
        // string kosong lolos dan merusak payload (mis. productImage.url = '').
        $this->gerbangSukses();

        $hasil = $this->klien()->kirimProduk('dandy-01', '628123456789', [
            'id_produk' => 'PRD-1',
            'nomor_toko' => '0812-3456-7890',
            'judul' => 'Kaos Polos',
            'harga' => 75000,
            'deskripsi' => 'Bahan katun',
        ]);

        $this->assertTrue($hasil['ok']);

        Http::assertSent(function (Request $r) {
            return $r->url() === 'http://gerbang.uji/backend-send-product'
                && $r['product_id'] === 'PRD-1'
                && $r['phone'] === '6281234567890'
                && $r['product_title'] === 'Kaos Polos'
                && $r['description'] === 'Bahan katun'
                // Harga rupiah penuh; gerbang yang mengalikan 1000.
                && $r['price'] === '75000'
                && ! isset($r['image'])
                && ! isset($r['old_price'])
                && ! isset($r['currency']);
        });
    }

    public function test_produk_tanpa_id_ditolak(): void
    {
        Http::fake();

        $hasil = $this->klien()->kirimProduk('dandy-01', '628123456789', [
            'nomor_toko' => '0812-3456-7890',
            'judul' => 'Kaos Polos',
        ]);

        $this->assertFalse($hasil['ok']);
        $this->assertStringContainsString('ID produk', (string) $hasil['pesan']);
        Http::assertNothingSent();
    }

    public function test_balasan_html_500_tidak_dibaca_sebagai_sukses(): void
    {
        // Endpoint media/stiker/tombol tidak punya try/catch di gerbang, jadi
        // URL mati atau sesi belum hidup keluar sebagai HTTP 500 ber-body HTML.
        // Tanpa pesan pengganti, pemanggil cuma melihat "gagal" tanpa sebab.
        Http::fake(['*' => Http::response('<!DOCTYPE html><html><body>Error</body></html>', 500)]);

        $hasil = $this->klien()->kirimStiker('dandy-01', '628123456789', 'https://cdn.uji/stiker.png');

        $this->assertFalse($hasil['ok']);
        $this->assertStringContainsString('Gerbang gagal memproses stiker', (string) $hasil['pesan']);
        $this->assertSame([], $hasil['mentah']);
    }

    public function test_mode_perantara_lama_menolak_dengan_pesan_yang_jelas(): void
    {
        // Kontrak perantara PHP MPWA lama tidak bisa diverifikasi dari repo
        // ini, dan tebakan nama field tidak muncul sebagai galat — MPWA
        // membalas 200 atau mengirim pesan yang isinya tidak sesuai. Lebih baik
        // gagal jujur sebelum menembak.
        Http::fake();

        $hasil = $this->klien(langsung: false)->kirimMedia('dandy-01', '628123456789', 'https://cdn.uji/promo.jpg', 'image');

        $this->assertFalse($hasil['ok']);
        $this->assertStringContainsString('gerbang langsung', (string) $hasil['pesan']);
        Http::assertNothingSent();
    }

    public function test_semua_metode_mengembalikan_bentuk_hasil_yang_sama(): void
    {
        // Pemanggil (job kirim, controller inbox) memperlakukan semua jenis
        // pesan dengan kode yang sama. Satu metode yang lupa membawa `mentah`
        // atau `pesan` baru ketahuan saat produksi.
        $this->gerbangSukses();

        $k = $this->klien();

        $semua = [
            'media' => $k->kirimMedia('dandy-01', '628123456789', 'https://cdn.uji/a.jpg', 'image'),
            'stiker' => $k->kirimStiker('dandy-01', '628123456789', 'https://cdn.uji/a.webp'),
            'lokasi' => $k->kirimLokasi('dandy-01', '628123456789', -6.2, 106.8),
            'vcard' => $k->kirimVcard('dandy-01', '628123456789', 'Budi', '628123456789'),
            'polling' => $k->kirimPolling('dandy-01', '628123456789', 'Ikut?', ['Ya', 'Tidak']),
            'tombol' => $k->kirimTombol('dandy-01', '628123456789', 'Halo', ['Ya']),
            'daftar' => $k->kirimDaftar('dandy-01', '628123456789', 'Pilih', [['judul' => 'A', 'baris' => ['A1']]], 'Lihat'),
            'produk' => $k->kirimProduk('dandy-01', '628123456789', ['id_produk' => 'P1', 'nomor_toko' => '628123456789']),
        ];

        foreach ($semua as $jenis => $hasil) {
            $this->assertSame(['ok', 'pesan', 'mentah'], array_keys($hasil), "bentuk hasil {$jenis} berbeda");
            $this->assertTrue($hasil['ok'], "kirim {$jenis} seharusnya sukses");
        }
    }
}
