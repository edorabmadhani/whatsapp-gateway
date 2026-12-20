<?php

namespace Tests\Feature;

use App\Http\Controllers\MediaController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Unggahan media pesan mendarat di folder yang BISA DIBUKA SIAPA SAJA.
 *
 * Itu bukan kelalaian, itu syarat: gerbang menerima URL lalu menembak HEAD +
 * GET ke sana tanpa membawa sesi login, jadi berkas di disk privat tidak akan
 * pernah terkirim. Konsekuensinya yang diuji di sini:
 *
 *  - Apa yang masuk ke folder publik harus tersaring dua kali (nama DAN isi).
 *  - Nama berkasnya harus benar-benar acak. Untuk berkas yang tidak dilindungi
 *    sesi, nama yang tidak bisa ditebak adalah satu-satunya yang memisahkan
 *    "hanya penerima yang tahu" dari "siapa pun yang menebak".
 */
class UnggahMediaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        // Rute sungguhannya dipasang di routes/web.php — berkas milik agen
        // lain. Selama belum terpasang, penjagaan unggahan tetap harus bisa
        // dibuktikan, jadi rutenya didaftarkan di sini KALAU BELUM ADA. Begitu
        // rute asli hadir, cabang ini tidak jalan dan tes menguji jalur
        // sebenarnya — termasuk middleware yang dipasang di sana.
        if (! Route::has('media.store')) {
            Route::middleware(['web', 'auth'])
                ->post('media', [MediaController::class, 'store'])
                ->name('media.store');
        }
    }

    private function unggah(UploadedFile $berkas, string $kategori = 'gambar')
    {
        return $this->actingAs(User::factory()->pemilik()->create())
            ->post('/media', ['berkas' => $berkas, 'kategori' => $kategori]);
    }

    public function test_menolak_ekstensi_yang_tidak_ada_di_daftar_putih(): void
    {
        $this->unggah(UploadedFile::fake()->create('jahat.php', 8, 'application/x-httpd-php'), 'dokumen')
            ->assertSessionHasErrors('berkas');

        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertDatabaseCount('media_pesan', 0);
    }

    public function test_menolak_berkas_yang_menyamar_lewat_nama(): void
    {
        // Nama berkas sepenuhnya milik pengirim, jadi pemeriksaan ekstensi saja
        // bisa dilewati hanya dengan mengganti nama. Yang menentukan adalah isi
        // berkasnya — inilah lapis yang benar-benar menutup unggahan skrip.
        $this->unggah(UploadedFile::fake()->create('foto.jpg', 8, 'text/x-php'))
            ->assertSessionHasErrors('berkas');

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_menolak_berkas_kebesaran(): void
    {
        // Batas gambar 5 MB.
        $this->unggah(UploadedFile::fake()->create('besar.jpg', 6144, 'image/jpeg'))
            ->assertSessionHasErrors('berkas');

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_batas_ukuran_berbeda_per_kategori(): void
    {
        // Berkas 8 MB: kebesaran untuk gambar (5 MB), tapi masih muat sebagai
        // video (16 MB). Membuktikan batasnya memang per kategori, bukan satu
        // angka yang kebetulan sama.
        $this->unggah(UploadedFile::fake()->create('klip.mp4', 8192, 'video/mp4'), 'video')
            ->assertSessionHasNoErrors();

        $this->assertCount(1, Storage::disk('public')->allFiles());
    }

    public function test_nama_berkas_benar_benar_diacak(): void
    {
        $this->unggah(UploadedFile::fake()->create('Harga Distributor RAHASIA.jpg', 12, 'image/jpeg'))
            ->assertSessionHasNoErrors();

        $tersimpan = Storage::disk('public')->allFiles();

        $this->assertCount(1, $tersimpan);

        // Tidak satu pun karakter dari nama pengguna boleh ikut ke path: nama
        // unggahan kerap membocorkan isinya, sementara URL-nya bisa dibuka
        // siapa saja yang memilikinya.
        $this->assertStringNotContainsStringIgnoringCase('rahasia', $tersimpan[0]);
        $this->assertStringNotContainsStringIgnoringCase('distributor', $tersimpan[0]);
        $this->assertStringNotContainsStringIgnoringCase('harga', $tersimpan[0]);

        $this->assertMatchesRegularExpression(
            '#^media/gambar/\d{4}/\d{2}/[A-Za-z0-9]{40}\.jpg$#',
            $tersimpan[0],
        );

        // Nama aslinya tetap tercatat — jejak audit tidak ikut hilang bersama
        // nama berkasnya.
        $this->assertDatabaseHas('media_pesan', [
            'kategori' => 'gambar',
            'nama_asli' => 'Harga Distributor RAHASIA.jpg',
            'mime' => 'image/jpeg',
        ]);
    }

    public function test_ekstensi_simpan_mengikuti_isi_berkas_bukan_nama(): void
    {
        // Diberi nama .jpg, isinya PNG. Yang disimpan harus .png — kalau
        // ekstensi diambil dari nama, satu nama berekstensi berbahaya cukup
        // untuk menaruh berkas yang bisa dieksekusi di folder publik.
        $this->unggah(UploadedFile::fake()->create('salah-nama.jpg', 10, 'image/png'))
            ->assertSessionHasNoErrors();

        $this->assertStringEndsWith('.png', Storage::disk('public')->allFiles()[0]);
    }

    public function test_dua_unggahan_bernama_sama_tidak_saling_menimpa(): void
    {
        $this->unggah(UploadedFile::fake()->create('brosur.jpg', 10, 'image/jpeg'));
        $this->unggah(UploadedFile::fake()->create('brosur.jpg', 10, 'image/jpeg'));

        // Kalau namanya diambil dari pengguna, unggahan kedua akan menimpa yang
        // pertama — dan pesan yang sudah terkirim ikut berubah isinya.
        $this->assertCount(2, Storage::disk('public')->allFiles());
        $this->assertDatabaseCount('media_pesan', 2);
    }

    public function test_kategori_asing_ditolak(): void
    {
        $this->unggah(UploadedFile::fake()->create('brosur.jpg', 10, 'image/jpeg'), 'apa_saja')
            ->assertSessionHasErrors('kategori');
    }

    public function test_tamu_tidak_bisa_mengunggah(): void
    {
        $this->post('/media', [
            'berkas' => UploadedFile::fake()->create('brosur.jpg', 10, 'image/jpeg'),
            'kategori' => 'gambar',
        ])->assertRedirect('/login');

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_peran_tanpa_kampanye_dan_inbox_ditolak(): void
    {
        // Penaut hanya mengurus penautan nomor. Memberinya jalan mengunggah
        // berkas ke folder publik bukan bagian dari pekerjaan itu.
        $this->actingAs(User::factory()->penaut()->create())
            ->post('/media', [
                'berkas' => UploadedFile::fake()->create('brosur.jpg', 10, 'image/jpeg'),
                'kategori' => 'gambar',
            ])
            ->assertForbidden();

        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_agen_boleh_mengunggah_untuk_membalas_inbox(): void
    {
        // Agen tidak punya area Kampanye tapi punya Inbox — dan balasan Inbox
        // juga butuh melampirkan berkas.
        $this->actingAs(User::factory()->agen()->create())
            ->post('/media', [
                'berkas' => UploadedFile::fake()->create('brosur.jpg', 10, 'image/jpeg'),
                'kategori' => 'gambar',
            ])
            ->assertSessionHasNoErrors();

        $this->assertCount(1, Storage::disk('public')->allFiles());
    }
}
