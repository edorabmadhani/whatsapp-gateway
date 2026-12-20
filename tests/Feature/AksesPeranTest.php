<?php

namespace Tests\Feature;

use App\Enums\Aksi;
use App\Enums\Area;
use App\Enums\Peran;
use App\Models\User;
use App\Models\WaDevice;
use App\Services\Mpwa\MpwaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Mockery;
use Tests\TestCase;

/**
 * Bukti bahwa pembatasan peran benar-benar menutup, bukan cuma menyembunyikan.
 *
 * Menyembunyikan menu di sidebar tidak menutup apa pun — URL-nya masih bisa
 * diketik langsung dan endpoint JSON-nya masih bisa dipanggil dari konsol
 * peramban. Berkas ini menembak URL-nya langsung untuk tiap peran.
 */
class AksesPeranTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Matriks yang dijanjikan ke pengguna. Sengaja DITULIS ULANG di sini,
     * tidak dibaca dari Peran::area() — kalau tes membaca sumber yang sama
     * dengan kode yang diujinya, salah ketik di matriks akan lolos begitu saja
     * karena keduanya sama-sama salah.
     *
     * @return array<string, list<string>>
     */
    private function matriksHarapan(): array
    {
        return [
            'pemilik' => ['dashboard', 'nomor', 'kontak', 'inbox', 'grup', 'kampanye', 'moderasi', 'asisten-ai', 'laporan', 'riwayat', 'sinkronisasi', 'api-integrasi', 'kesehatan', 'pengguna', 'pengaturan'],
            // Admin memegang semua area panel baru kecuali api-integrasi (kunci, khusus Pemilik).
            'admin' => ['dashboard', 'nomor', 'kontak', 'inbox', 'grup', 'kampanye', 'moderasi', 'asisten-ai', 'laporan', 'riwayat', 'sinkronisasi', 'kesehatan', 'pengaturan'],
            'operator' => ['dashboard', 'kontak', 'kampanye', 'inbox', 'riwayat'],
            'agen' => ['dashboard', 'inbox'],
            'penaut' => ['nomor'],
        ];
    }

    /**
     * Aksi berbahaya di dalam area. Ditulis ulang juga, alasan yang sama.
     *
     * @return array<string, list<string>>
     */
    private function aksiHarapan(): array
    {
        return [
            'pemilik' => ['nomor_kelola', 'nomor_semua', 'panel_kelola'],
            'admin' => ['nomor_kelola', 'nomor_semua', 'panel_kelola'],
            'operator' => [],
            'agen' => [],
            'penaut' => [],
        ];
    }

    public function test_matriks_kode_sama_dengan_yang_dijanjikan(): void
    {
        foreach ($this->matriksHarapan() as $peran => $areaBoleh) {
            $nyata = array_map(fn (Area $a) => $a->value, Peran::from($peran)->area());

            sort($nyata);
            sort($areaBoleh);

            $this->assertSame($areaBoleh, $nyata, "Matriks peran {$peran} tidak sesuai yang dijanjikan.");
        }
    }

    public function test_matriks_aksi_sama_dengan_yang_dijanjikan(): void
    {
        foreach ($this->aksiHarapan() as $peran => $aksiBoleh) {
            $nyata = array_map(fn (Aksi $a) => $a->value, Peran::from($peran)->aksi());

            sort($nyata);
            sort($aksiBoleh);

            $this->assertSame($aksiBoleh, $nyata, "Matriks aksi peran {$peran} tidak sesuai yang dijanjikan.");
        }
    }

    /**
     * Peran Penaut: boleh MENAMBAH nomor, tidak boleh membongkar yang sudah ada.
     * Inilah alasan lapis Aksi ada — akses areanya sama, kuasanya berbeda.
     */
    public function test_penaut_bisa_menambah_tapi_tidak_membongkar_nomor(): void
    {
        $penaut = User::factory()->penaut()->create();

        // Nomor ini sengaja MILIK dia sendiri, supaya yang diuji di sini murni
        // lapis Aksi (boleh lihat, tidak boleh bongkar). Nomor milik orang lain
        // mentok lebih awal di 404 — itu diuji di PemisahanNomorPenautTest.
        $device = WaDevice::create([
            'nama' => 'dandy-01', 'status' => WaDevice::STATUS_DISCONNECTED,
            'aktif' => true, 'kuota_harian' => 50, 'dibuat_oleh' => $penaut->id,
        ]);

        // store() mendaftarkan device ke gerbang lewat jaringan; di sini yang
        // diuji izinnya, bukan gerbangnya.
        $palsu = Mockery::mock(MpwaClient::class);
        $palsu->shouldReceive('generateQr')->andReturn(['ok' => true, 'qr' => null, 'terhubung' => false, 'pesan' => null, 'mentah' => []]);
        $this->app->instance(MpwaClient::class, $palsu);

        // Boleh: masuk halaman, menambah, dan seluruh alur penautan.
        $this->actingAs($penaut)->get('/nomor')->assertOk();
        $this->actingAs($penaut)->postJson('/nomor/normalisasi-nomor', ['nomor' => '081200001234'])->assertOk();
        $this->actingAs($penaut)->post('/nomor', ['nama' => 'nomor-baru'])->assertRedirect();

        // Tidak boleh: membongkar nomor yang sudah ada.
        $this->actingAs($penaut)->put("/nomor/{$device->id}", [
            'kuota_harian' => 999, 'aktif' => false, 'warmup' => true,
        ])->assertForbidden();

        $this->actingAs($penaut)->post("/nomor/{$device->id}/logout")->assertForbidden();
        $this->actingAs($penaut)->delete("/nomor/{$device->id}")->assertForbidden();

        // Dan tidak ada satu pun yang tembus diam-diam.
        $device->refresh();
        $this->assertSame(true, (bool) $device->aktif, 'Pengaturan nomor berubah padahal Penaut ditolak.');
        $this->assertDatabaseHas('wa_devices', ['id' => $device->id]);
    }

    public function test_peran_yang_boleh_kelola_nomor_tetap_bisa(): void
    {
        foreach (['pemilik', 'admin'] as $peran) {
            $device = WaDevice::create([
                'nama' => "d-{$peran}", 'status' => WaDevice::STATUS_DISCONNECTED,
                'aktif' => true, 'kuota_harian' => 10,
            ]);

            $this->actingAs(User::factory()->create(['peran' => Peran::from($peran)]))
                ->put("/nomor/{$device->id}", ['kuota_harian' => 40, 'aktif' => true, 'warmup' => false])
                ->assertRedirect();

            $this->assertSame(40, $device->fresh()->kuota_harian);
        }
    }

    /**
     * Penaut sengaja tidak punya Dashboard. Kalau pendaratan setelah login tetap
     * dipaksa ke /dashboard, dia mendarat di 403 tiap kali masuk.
     */
    public function test_pendaratan_setelah_login_selalu_area_yang_boleh(): void
    {
        $this->assertSame('/nomor', User::factory()->penaut()->create()->berandaUrl());

        foreach (['pemilik', 'admin', 'operator', 'agen'] as $peran) {
            $this->assertSame('/dashboard',
                User::factory()->create(['peran' => Peran::from($peran)])->berandaUrl());
        }
    }

    public function test_setiap_peran_hanya_bisa_membuka_areanya(): void
    {
        foreach ($this->matriksHarapan() as $peran => $areaBoleh) {
            $user = User::factory()->create(['peran' => Peran::from($peran)]);

            foreach (Area::cases() as $area) {
                $balasan = $this->actingAs($user)->get($area->url());

                if (in_array($area->value, $areaBoleh, strict: true)) {
                    $balasan->assertOk("Peran {$peran} seharusnya bisa membuka {$area->url()}");
                } else {
                    $balasan->assertForbidden("BOCOR: peran {$peran} bisa membuka {$area->url()}");
                }
            }
        }
    }

    /**
     * Endpoint JSON di dalam area adalah lubang yang paling gampang terlewat:
     * tidak ada menunya, jadi tidak kelihatan saat menguji lewat antarmuka —
     * padahal isinya data yang sama.
     */
    public function test_endpoint_json_di_dalam_area_ikut_tertutup(): void
    {
        $agen = User::factory()->agen()->create();

        // Agen tidak boleh menyentuh area nomor maupun kontak.
        $this->actingAs($agen)->getJson('/nomor')->assertForbidden();
        $this->actingAs($agen)->getJson('/kontak')->assertForbidden();
        $this->actingAs($agen)->postJson('/nomor/normalisasi-nomor', ['nomor' => '08123'])->assertForbidden();

        // Tapi endpoint JSON inbox — areanya sendiri — tetap terbuka.
        $this->actingAs($agen)->getJson('/inbox/daftar')->assertOk();
    }

    /**
     * Socket.io gerbang tidak punya autentikasi sendiri: siapa pun yang lolos
     * ke sana bisa memicu LogoutDevice dan menghapus kredensial nomor mana pun.
     * Rute ini penjaganya, jadi harus seketat menu Nomor WhatsApp.
     */
    public function test_gerbang_socket_hanya_untuk_yang_boleh_pegang_nomor(): void
    {
        $this->actingAs(User::factory()->pemilik()->create())->get('/gerbang/auth')->assertNoContent();
        $this->actingAs(User::factory()->admin()->create())->get('/gerbang/auth')->assertNoContent();

        $this->actingAs(User::factory()->operator()->create())->get('/gerbang/auth')->assertForbidden();
        $this->actingAs(User::factory()->agen()->create())->get('/gerbang/auth')->assertForbidden();
    }

    public function test_tamu_tetap_dilempar_ke_login(): void
    {
        foreach (Area::cases() as $area) {
            $this->get($area->url())->assertRedirect('/login');
        }
    }

    /**
     * Penjaga drift. Rute baru yang lupa dipasangi `akses:` akan membuat tes ini
     * gagal — bukan diam-diam terbuka untuk semua peran sampai ada yang sadar.
     */
    public function test_semua_rute_login_punya_penjaga_area(): void
    {
        // Rute pengelolaan akun sendiri: setiap pengguna berhak mengurus profil,
        // sandi, dan tampilannya masing-masing, apa pun perannya.
        $akunSendiri = [
            'settings', 'settings/profile', 'settings/password', 'settings/appearance',
            'logout', 'confirm-password', 'verify-email', 'email/verification-notification',
            'verify-email/{id}/{hash}',
        ];

        $tanpaPenjaga = [];

        foreach (Route::getRoutes() as $rute) {
            $middleware = $rute->gatherMiddleware();

            if (! in_array('auth', $middleware, strict: true)) {
                continue; // rute publik: login, webhook gerbang, dll.
            }

            if (in_array($rute->uri(), $akunSendiri, strict: true)) {
                continue;
            }

            $punyaPenjaga = collect($middleware)
                ->contains(fn ($m) => is_string($m) && str_starts_with($m, 'akses:'));

            if (! $punyaPenjaga) {
                $tanpaPenjaga[] = $rute->methods()[0].' '.$rute->uri();
            }
        }

        $this->assertSame([], $tanpaPenjaga,
            "Rute ini butuh login tapi tidak dijaga peran mana pun — tambahkan ->middleware('akses:<area>') "
            ."atau daftarkan sebagai rute akun sendiri:\n".implode("\n", $tanpaPenjaga));
    }

    public function test_menu_yang_dikirim_ke_sidebar_persis_area_yang_boleh(): void
    {
        // Sidebar menggambar dari prop ini. Kalau isinya lebih banyak daripada
        // yang boleh, pengguna melihat menu yang begitu diklik langsung ditolak.
        foreach ($this->matriksHarapan() as $peran => $areaBoleh) {
            $user = User::factory()->create(['peran' => Peran::from($peran)]);

            $kunci = array_column($user->menu(), 'kunci');

            sort($kunci);
            sort($areaBoleh);

            $this->assertSame($areaBoleh, $kunci, "Menu peran {$peran} tidak sama dengan area yang boleh dibukanya.");
        }
    }
}
