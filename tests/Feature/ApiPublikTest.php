<?php

namespace Tests\Feature;

use App\Http\Middleware\CekApiKey;
use App\Models\Pengaturan;
use App\Models\User;
use App\Models\WaDevice;
use App\Models\WaSendLog;
use App\Services\Mpwa\MpwaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * API publik: siapa yang boleh masuk, dan apa yang WAJIB tercatat.
 *
 * Dua hal yang diuji di sini sama-sama tidak terlihat dari layar mana pun.
 *
 * 1. PENJAGANYA. Tidak ada halaman yang menampilkan "kunci ini ditolak", jadi
 *    kalau CekApiKey suatu hari meloloskan kunci yang salah atau akun yang sudah
 *    dinonaktifkan, tidak ada seorang pun yang akan menyadarinya sampai ada yang
 *    memakainya.
 *
 * 2. PENCATATANNYA. `wa_send_logs` adalah satu-satunya sumber kebenaran kuota
 *    harian dan pemanasan. Kiriman API yang tidak tercatat tetap sampai ke
 *    penerima — yang rusak diam-diam adalah seluruh pengaman anti-ban, karena
 *    nomornya terbaca "belum mengirim apa-apa" lalu kampanye menumpuk jatah
 *    penuhnya di atas itu.
 */
class ApiPublikTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Dituntut ada, tidak dimuat sendiri. Cabang pemuatan mandiri membuat
        // suite hijau sementara `POST /api/kirim/teks` membalas 404 di instans
        // sungguhan — persis jenis kegagalan yang tidak akan pernah tertangkap CI.
        $this->assertTrue(Route::has('api.kirim.teks'),
            'routes/api.php belum dipasang di bootstrap/app.php (kunci `api:`).');
    }

    /** Terbitkan kunci untuk seorang pengguna, dan kembalikan kunci MENTAH-nya. */
    private function berkunci(User $pengguna): string
    {
        $kunci = CekApiKey::AWALAN.Str::random(48);

        $pengguna->forceFill(['api_key' => CekApiKey::sidik($kunci)])->save();

        return $kunci;
    }

    private function device(array $ubah = []): WaDevice
    {
        return WaDevice::create([
            'nama' => 'dandy-01',
            'nomor' => '628111111111',
            'status' => WaDevice::STATUS_CONNECTED,
            'aktif' => true,
            'kuota_harian' => 50,
            ...$ubah,
        ]);
    }

    private function gerbang(bool $berhasil, string $pesan = 'gerbang menolak'): void
    {
        $this->app->instance(MpwaClient::class, Mockery::mock(
            MpwaClient::class,
            function (MockInterface $m) use ($berhasil, $pesan) {
                $m->shouldReceive('kirimTeks')->andReturn([
                    'ok' => $berhasil,
                    'pesan' => $berhasil ? null : $pesan,
                    'mentah' => [],
                ]);
                $m->shouldReceive('kirimMedia')->andReturn([
                    'ok' => $berhasil,
                    'pesan' => $berhasil ? null : $pesan,
                    'mentah' => [],
                ]);
            }
        ));
    }

    public function test_tanpa_kunci_ditolak_401(): void
    {
        $this->device();

        $this->postJson('/api/kirim/teks', [
            'pengirim' => 'dandy-01', 'tujuan' => '08123456789', 'pesan' => 'halo',
        ])->assertStatus(401)->assertJsonPath('success', false);

        $this->assertSame(0, WaSendLog::count(), 'Permintaan tanpa kunci tidak boleh menyentuh apa pun.');
    }

    public function test_kunci_salah_ditolak_401(): void
    {
        $this->berkunci(User::factory()->pemilik()->create());
        $this->device();

        $this->withHeader(CekApiKey::HEADER, CekApiKey::AWALAN.Str::random(48))
            ->postJson('/api/kirim/teks', [
                'pengirim' => 'dandy-01', 'tujuan' => '08123456789', 'pesan' => 'halo',
            ])
            ->assertStatus(401)
            ->assertJsonPath('success', false);

        $this->assertSame(0, WaSendLog::count());
    }

    /**
     * Kunci yang disalin apa adanya dari kolom `users.api_key` HARUS ditolak.
     *
     * Yang tersimpan di sana sidiknya, bukan kuncinya. Kalau tes ini suatu hari
     * lulus dengan nilai kolom itu, artinya ada yang mengubah penyimpanannya jadi
     * teks polos — dan sejak saat itu satu dump `users` cukup untuk mengirim
     * WhatsApp atas nama seluruh sistem.
     */
    public function test_isi_kolom_api_key_bukan_kunci_yang_bisa_dipakai(): void
    {
        $pengguna = User::factory()->pemilik()->create();
        $kunci = $this->berkunci($pengguna);
        $this->device();

        $tersimpan = $pengguna->fresh()->api_key;

        $this->assertNotSame($kunci, $tersimpan, 'Kunci API tersimpan apa adanya di database.');
        $this->assertSame(64, strlen((string) $tersimpan), 'Sidik SHA-256 heksadesimal panjangnya 64.');

        $this->withHeader(CekApiKey::HEADER, $tersimpan)
            ->postJson('/api/kirim/teks', [
                'pengirim' => 'dandy-01', 'tujuan' => '08123456789', 'pesan' => 'halo',
            ])
            ->assertStatus(401);
    }

    public function test_akun_nonaktif_ditolak_403(): void
    {
        $pengguna = User::factory()->pemilik()->create();
        $kunci = $this->berkunci($pengguna);
        $this->device();

        // Menonaktifkan akun harus langsung mematikan kuncinya juga — kalau
        // tidak, satu-satunya cara mencabut akses orang yang sudah pergi adalah
        // menghapus barisnya di `users`, yang ikut menyeret atribusi kepemilikan
        // nomor dan kampanye.
        $pengguna->forceFill(['status' => 'nonaktif'])->save();

        $this->withHeader(CekApiKey::HEADER, $kunci)
            ->postJson('/api/kirim/teks', [
                'pengirim' => 'dandy-01', 'tujuan' => '08123456789', 'pesan' => 'halo',
            ])
            ->assertStatus(403)
            ->assertJsonPath('success', false);

        $this->assertSame(0, WaSendLog::count());
    }

    /**
     * Kunci bertindak ATAS NAMA pemiliknya, jadi kuasanya tidak boleh melebihi
     * apa yang orang itu boleh lakukan lewat layar. Penaut hanya boleh
     * menautkan nomor — memberinya kunci tidak mengubah itu.
     */
    public function test_peran_tanpa_kuasa_kirim_ditolak_403(): void
    {
        $penaut = User::factory()->penaut()->create();
        $kunci = $this->berkunci($penaut);
        $this->device(['dibuat_oleh' => $penaut->id]);

        $this->withHeader(CekApiKey::HEADER, $kunci)
            ->postJson('/api/kirim/teks', [
                'pengirim' => 'dandy-01', 'tujuan' => '08123456789', 'pesan' => 'halo',
            ])
            ->assertStatus(403);

        $this->assertSame(0, WaSendLog::count());

        // Tapi endpoint baca tetap terbuka: nomor yang ia tautkan sendiri memang
        // haknya, dan tidak ada pesan yang keluar dari sana.
        $this->withHeader(CekApiKey::HEADER, $kunci)
            ->getJson('/api/nomor')
            ->assertOk()
            ->assertJsonPath('data.0.nama', 'dandy-01');
    }

    public function test_kirim_sukses_mencatat_wa_send_log(): void
    {
        $pengguna = User::factory()->pemilik()->create();
        $kunci = $this->berkunci($pengguna);
        $device = $this->device();
        $this->gerbang(berhasil: true);

        $this->assertSame(0, $device->terpakaiHariIni());

        $this->withHeader(CekApiKey::HEADER, $kunci)
            ->postJson('/api/kirim/teks', [
                'pengirim' => 'dandy-01',
                'tujuan' => '08123456789',
                'pesan' => 'kode OTP kamu 123456',
            ])
            ->assertStatus(201)
            ->assertJsonPath('success', true);

        $log = WaSendLog::sole();

        $this->assertSame($device->id, $log->wa_device_id);
        $this->assertSame('kode OTP kamu 123456', $log->isi);
        $this->assertSame(WaSendLog::TIPE_TEKS, $log->tipe);
        $this->assertSame(WaSendLog::STATUS_SENT, $log->status);

        // INI YANG PALING PENTING. Tanpa `asal` yang membedakan, kiriman API
        // tidak bisa dipisahkan dari kampanye dan inbox saat mendiagnosis —
        // dan sesudah cutover tidak ada lagi `message_histories` milik MPWA
        // yang diam-diam menyimpan pembedaan itu.
        $this->assertSame(WaSendLog::ASAL_API, $log->asal);

        // Nomor tujuan disimpan sudah TERNORMALISASI. Kalau `08123…` dan
        // `628123…` masuk apa adanya, pengaman "satu nomor cukup sekali sehari"
        // tidak akan pernah melihat keduanya sebagai orang yang sama.
        $this->assertSame('628123456789', $log->tujuan);

        $this->assertSame(1, $device->fresh()->terpakaiHariIni(),
            'kiriman API WAJIB terhitung oleh pengaman anti-ban');
    }

    public function test_setiap_jenis_pesan_tercatat_dengan_tipenya_sendiri(): void
    {
        // Untuk media, lokasi, dan vcard, isi yang tercatat memang bukan teks
        // yang dibaca penerima — jadi tanpa `tipe`, riwayatnya tidak bisa
        // dibaca ulang tanpa menebak.
        $kunci = $this->berkunci(User::factory()->pemilik()->create());
        $this->device();
        $this->gerbang(berhasil: true);

        $this->withHeader(CekApiKey::HEADER, $kunci)
            ->postJson('/api/kirim/media', [
                'pengirim' => 'dandy-01',
                'tujuan' => '08123456789',
                'url' => 'https://contoh.test/nota.pdf',
                'tipe' => 'document',
                'caption' => 'Nota pesanan',
            ])
            ->assertStatus(201);

        $log = WaSendLog::sole();

        $this->assertSame(WaSendLog::TIPE_MEDIA, $log->tipe);
        $this->assertSame(WaSendLog::ASAL_API, $log->asal);
        $this->assertStringContainsString('https://contoh.test/nota.pdf', (string) $log->isi);
    }

    /**
     * Setiap jenis pesan sampai ke MpwaClient dengan URUTAN ARGUMEN yang benar,
     * dan tercatat dengan tipenya masing-masing.
     *
     * Urutannya sengaja dikunci di sini. Delapan metode kirim punya tanda tangan
     * yang mirip tapi tidak sama — `kirimTombol` menerima isi lalu tombol,
     * sedangkan bentuk yang "sepertinya wajar" adalah kebalikannya. Salah urut
     * TIDAK menghasilkan galat PHP: argumennya sama-sama string dan array, jadi
     * yang terjadi adalah pesan terkirim dengan isi dan tombol tertukar, ke
     * orang sungguhan.
     */
    public function test_semua_jenis_kirim_sampai_ke_gerbang_dan_tercatat(): void
    {
        $kunci = $this->berkunci(User::factory()->pemilik()->create());
        $this->device();

        $ok = ['ok' => true, 'pesan' => null, 'mentah' => []];

        $this->app->instance(MpwaClient::class, Mockery::mock(
            MpwaClient::class,
            function (MockInterface $m) use ($ok) {
                $m->shouldReceive('kirimStiker')->once()
                    ->with('dandy-01', '628123456789', 'https://contoh.test/s.webp')->andReturn($ok);

                $m->shouldReceive('kirimLokasi')->once()
                    ->with('dandy-01', '628123456789', -6.2, 106.8, 'Kantor')->andReturn($ok);

                $m->shouldReceive('kirimVcard')->once()
                    ->with('dandy-01', '628123456789', 'Budi', '08129999999')->andReturn($ok);

                $m->shouldReceive('kirimPolling')->once()
                    ->with('dandy-01', '628123456789', 'Pilih hari', ['Senin', 'Selasa'], true)->andReturn($ok);

                $m->shouldReceive('kirimTombol')->once()
                    ->with('dandy-01', '628123456789', 'Mau lanjut?', Mockery::type('array'), null, null)
                    ->andReturn($ok);

                $m->shouldReceive('kirimDaftar')->once()
                    ->with('dandy-01', '628123456789', 'Pilih paket', Mockery::type('array'), 'Lihat paket', null, null)
                    ->andReturn($ok);
            }
        ));

        // Rem laju per nomor DIMATIKAN untuk tes ini.
        //
        // Yang diuji di sini adalah tiap endpoint jenis pesan menembak metode
        // yang benar — bukan lajunya. Dengan jeda bawaan, kiriman kedua dan
        // seterusnya menerima 429 karena `kirim_berikutnya_pada` nomornya baru
        // saja dimajukan, dan tes ini akan gagal karena alasan yang tidak ada
        // hubungannya dengan yang sedang diperiksa. Lajunya diuji tersendiri di
        // ApiHormatiJedaKirimTest.
        Pengaturan::simpanBanyak([Pengaturan::JEDA_API => 0]);

        $payload = [
            'stiker' => ['url' => 'https://contoh.test/s.webp'],
            'lokasi' => ['latitude' => -6.2, 'longitude' => 106.8, 'nama' => 'Kantor'],
            'vcard' => ['nama' => 'Budi', 'telepon' => '08129999999'],
            'polling' => ['nama' => 'Pilih hari', 'opsi' => ['Senin', 'Selasa'], 'boleh_ganda' => true],
            'tombol' => ['pesan' => 'Mau lanjut?', 'tombol' => ['Ya', 'Tidak']],
            'daftar' => [
                'teks' => 'Pilih paket',
                'teks_tombol' => 'Lihat paket',
                'daftar' => [['judul' => 'Paket', 'baris' => ['Paket A', 'Paket B']]],
            ],
        ];

        foreach ($payload as $jalur => $isi) {
            $this->withHeader(CekApiKey::HEADER, $kunci)
                ->postJson("/api/kirim/{$jalur}", ['pengirim' => 'dandy-01', 'tujuan' => '08123456789'] + $isi)
                ->assertStatus(201, "Endpoint kirim/{$jalur} gagal.");
        }

        $tipe = WaSendLog::query()->orderBy('id')->pluck('tipe')->all();

        $this->assertSame([
            WaSendLog::TIPE_STIKER,
            WaSendLog::TIPE_LOKASI,
            WaSendLog::TIPE_VCARD,
            WaSendLog::TIPE_POLLING,
            WaSendLog::TIPE_TOMBOL,
            WaSendLog::TIPE_DAFTAR,
        ], $tipe);

        $this->assertSame([WaSendLog::ASAL_API], WaSendLog::query()->distinct()->pluck('asal')->all());
    }

    public function test_kirim_gagal_dicatat_tapi_tidak_memakan_kuota(): void
    {
        $kunci = $this->berkunci(User::factory()->pemilik()->create());
        $device = $this->device();
        $this->gerbang(berhasil: false, pesan: 'Failed to send message!');

        $this->withHeader(CekApiKey::HEADER, $kunci)
            ->postJson('/api/kirim/teks', [
                'pengirim' => 'dandy-01', 'tujuan' => '08123456789', 'pesan' => 'halo',
            ])
            ->assertStatus(500)
            ->assertJsonPath('success', false);

        // Dicatat: tanpa baris ini, "kenapa API ini banyak gagal" tidak punya
        // satu pun catatan untuk dijawab.
        $log = WaSendLog::sole();
        $this->assertSame(WaSendLog::STATUS_FAILED, $log->status);
        $this->assertSame(WaSendLog::ASAL_API, $log->asal);

        // Tapi tidak memakan jatah: yang dihitung kuota hanya `status = sent`.
        // Kegagalan yang ikut memakan jatah akan membakar kuota nomor tanpa satu
        // pun pesan sampai ke siapa pun.
        $this->assertSame(0, $device->fresh()->terpakaiHariIni());
    }

    public function test_validasi_menolak_payload_buruk(): void
    {
        $kunci = $this->berkunci(User::factory()->pemilik()->create());
        $this->device();
        $this->gerbang(berhasil: true);

        $buruk = [
            'tanpa pesan' => ['pengirim' => 'dandy-01', 'tujuan' => '08123456789'],
            'tanpa tujuan' => ['pengirim' => 'dandy-01', 'pesan' => 'halo'],
            'tanpa pengirim' => ['tujuan' => '08123456789', 'pesan' => 'halo'],
            'pesan kosong' => ['pengirim' => 'dandy-01', 'tujuan' => '08123456789', 'pesan' => ''],
            'tujuan bukan nomor' => ['pengirim' => 'dandy-01', 'tujuan' => 'bukan-nomor', 'pesan' => 'halo'],
            'tujuan notasi excel' => ['pengirim' => 'dandy-01', 'tujuan' => '6.2812E+11', 'pesan' => 'halo'],
        ];

        foreach ($buruk as $keterangan => $payload) {
            $this->withHeader(CekApiKey::HEADER, $kunci)
                ->postJson('/api/kirim/teks', $payload)
                ->assertStatus(400)
                ->assertJsonPath('success', false);

            $this->assertSame(0, WaSendLog::count(), "Payload buruk ({$keterangan}) sempat terkirim.");
        }

        // Tipe media di luar daftar ikut ditolak — gerbang hanya mengenal empat.
        $this->withHeader(CekApiKey::HEADER, $kunci)
            ->postJson('/api/kirim/media', [
                'pengirim' => 'dandy-01', 'tujuan' => '08123456789',
                'url' => 'https://contoh.test/a.png', 'tipe' => 'hologram',
            ])
            ->assertStatus(400);

        $this->assertSame(0, WaSendLog::count());
    }

    /**
     * 404, bukan 403. Membalas 403 mengakui bahwa nama device itu memang
     * terpakai — dan dengan begitu seluruh daftar nomor bisa dipetakan lewat
     * tebakan nama satu per satu.
     */
    public function test_nomor_pengirim_yang_tidak_terlihat_dibalas_404(): void
    {
        $operator = User::factory()->operator()->create();
        $kunci = $this->berkunci($operator);

        // Milik orang lain, jadi tidak terlihat oleh Operator (tanpa NOMOR_SEMUA).
        $this->device(['dibuat_oleh' => User::factory()->pemilik()->create()->id]);

        $this->withHeader(CekApiKey::HEADER, $kunci)
            ->postJson('/api/kirim/teks', [
                'pengirim' => 'dandy-01', 'tujuan' => '08123456789', 'pesan' => 'halo',
            ])
            ->assertStatus(404);

        $this->withHeader(CekApiKey::HEADER, $kunci)
            ->getJson('/api/nomor/dandy-01')
            ->assertStatus(404);

        $this->assertSame(0, WaSendLog::count());
    }

    public function test_kuota_harian_habis_ditolak_429_tanpa_mengirim(): void
    {
        $kunci = $this->berkunci(User::factory()->pemilik()->create());
        $device = $this->device(['kuota_harian' => 1]);
        $this->gerbang(berhasil: true);

        WaSendLog::create([
            'wa_device_id' => $device->id,
            'tujuan' => '628999999999',
            'tipe' => WaSendLog::TIPE_TEKS,
            'asal' => WaSendLog::ASAL_KAMPANYE,
            'status' => WaSendLog::STATUS_SENT,
            'dikirim_at' => now(),
        ]);

        // Jatah nomor itu SATU, dipakai bersama kampanye, Inbox, dan API. Kalau
        // API boleh menembus batas yang sudah dihabiskan kampanye, mencatatnya
        // pun tidak menolong — pelanggarannya cuma jadi terlihat sesudah nomor
        // kena banned.
        $this->withHeader(CekApiKey::HEADER, $kunci)
            ->postJson('/api/kirim/teks', [
                'pengirim' => 'dandy-01', 'tujuan' => '08123456789', 'pesan' => 'halo',
            ])
            ->assertStatus(429)
            ->assertJsonPath('success', false);

        $this->assertSame(1, WaSendLog::count(), 'Penolakan kuota tidak boleh menambah baris log.');
    }

    public function test_nomor_yang_tidak_tersambung_ditolak_tanpa_menembak_gerbang(): void
    {
        $kunci = $this->berkunci(User::factory()->pemilik()->create());
        $this->device(['status' => WaDevice::STATUS_DISCONNECTED]);

        // Gerbang dipasang dengan larangan, bukan dengan jawaban: nomor yang
        // sudah diketahui mati harus ditolak SEBELUM satu permintaan pun keluar.
        // Menembak gerbang untuk sesi yang sudah pasti tidak menjawab hanya
        // memakan jatah 60 permintaan/menit milik kampanye yang sedang jalan.
        $this->app->instance(MpwaClient::class, Mockery::mock(
            MpwaClient::class,
            fn (MockInterface $m) => $m->shouldNotReceive('kirimTeks')
        ));

        $this->withHeader(CekApiKey::HEADER, $kunci)
            ->postJson('/api/kirim/teks', [
                'pengirim' => 'dandy-01', 'tujuan' => '08123456789', 'pesan' => 'halo',
            ])
            ->assertStatus(400);

        $this->assertSame(0, WaSendLog::count());
    }

    /**
     * `terdaftar` hanya boleh bernilai `true` atau `null`.
     *
     * Baileys MEMBUANG entri nomor yang tidak terdaftar dari hasilnya, jadi
     * "tidak terdaftar" dan "sesi pengirim bermasalah" tiba dalam bentuk yang
     * sama persis. Menerbitkan `false` ke pemanggil API berarti menjual
     * keterbatasan itu sebagai vonis — kesalahan yang di dalam aplikasi ini
     * pernah membuang 193 kontak tervalidasi dalam sehari.
     */
    public function test_cek_nomor_tidak_pernah_memvonis_tidak_terdaftar(): void
    {
        $kunci = $this->berkunci(User::factory()->pemilik()->create());
        $this->device();

        $this->app->instance(MpwaClient::class, Mockery::mock(
            MpwaClient::class,
            function (MockInterface $m) {
                // Bentuk balasan gerbang untuk nomor yang TIDAK terdaftar.
                $m->shouldReceive('cekNomorRinci')->andReturn(['ada' => null, 'kode' => 200]);
            }
        ));

        $this->withHeader(CekApiKey::HEADER, $kunci)
            ->postJson('/api/cek-nomor', ['pengirim' => 'dandy-01', 'nomor' => '08123456789'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.terdaftar', null)
            ->assertJsonPath('data.pasti', false);
    }

    public function test_cek_nomor_membalas_429_saat_gerbang_membatasi(): void
    {
        $kunci = $this->berkunci(User::factory()->pemilik()->create());
        $this->device();

        $this->app->instance(MpwaClient::class, Mockery::mock(
            MpwaClient::class,
            function (MockInterface $m) {
                $m->shouldReceive('cekNomorRinci')->andReturn(['ada' => null, 'kode' => 429]);
            }
        ));

        // Gerbang menolak menjawab BUKAN jawaban "nomornya tidak ada". Kalau
        // dibalas 200 dengan `terdaftar: null` seperti kasus di atas, pemanggil
        // tidak punya cara membedakan "sudah dijawab, belum pasti" dari "belum
        // sempat ditanya sama sekali".
        $this->withHeader(CekApiKey::HEADER, $kunci)
            ->postJson('/api/cek-nomor', ['pengirim' => 'dandy-01', 'nomor' => '08123456789'])
            ->assertStatus(429)
            ->assertJsonPath('success', false);
    }

    public function test_daftar_nomor_hanya_yang_terlihat_pemegang_kunci(): void
    {
        $operator = User::factory()->operator()->create();
        $kunci = $this->berkunci($operator);

        $this->device(['nama' => 'punya-sendiri', 'nomor' => '628111111111', 'dibuat_oleh' => $operator->id]);
        $this->device(['nama' => 'punya-orang', 'nomor' => '628222222222', 'dibuat_oleh' => User::factory()->create()->id]);

        $this->withHeader(CekApiKey::HEADER, $kunci)
            ->getJson('/api/nomor')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.nama', 'punya-sendiri')
            ->assertJsonPath('data.0.siap', true);
    }
}
