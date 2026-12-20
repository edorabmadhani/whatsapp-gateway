<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\WaDevice;
use App\Services\Mpwa\MpwaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Mockery;
use Tests\TestCase;

/**
 * Penaut yang satu tidak boleh tahu-menahu soal nomor Penaut yang lain.
 *
 * Menyaring daftar saja tidak cukup: kalau ID-nya masih bisa ditembak langsung
 * (`PUT /nomor/8`, `POST /nomor/8/logout`), pemisahannya cuma kosmetik. Berkas
 * ini menguji dua-duanya.
 */
class PemisahanNomorPenautTest extends TestCase
{
    use RefreshDatabase;

    private function nomor(string $nama, ?User $pemilik): WaDevice
    {
        return WaDevice::create([
            'nama' => $nama,
            'status' => WaDevice::STATUS_DISCONNECTED,
            'aktif' => true,
            'kuota_harian' => 20,
            'dibuat_oleh' => $pemilik?->id,
        ]);
    }

    public function test_penaut_hanya_melihat_nomor_yang_dia_tautkan(): void
    {
        $satu = User::factory()->penaut()->create();
        $dua = User::factory()->penaut()->create();

        $this->nomor('punya-satu', $satu);
        $this->nomor('punya-dua', $dua);
        $this->nomor('nomor-lama', null); // dari sebelum kolom pemilik ada

        $this->actingAs($satu)->get('/nomor')->assertInertia(
            fn (AssertableInertia $page) => $page
                ->has('devices', 1)
                ->where('devices.0.nama', 'punya-satu')
        );
    }

    public function test_pemilik_dan_admin_tetap_melihat_seluruh_kolam(): void
    {
        // Mereka yang menjalankan kampanye butuh seluruh nomor, termasuk yang
        // ditautkan Penaut dan yang tidak punya pemilik.
        $penaut = User::factory()->penaut()->create();
        $this->nomor('punya-penaut', $penaut);
        $this->nomor('nomor-lama', null);

        foreach (['pemilik', 'admin'] as $peran) {
            $this->actingAs(User::factory()->{$peran}()->create())
                ->get('/nomor')
                ->assertInertia(fn (AssertableInertia $page) => $page->has('devices', 2));
        }
    }

    /**
     * Inti dari "gak bocor": menembak ID milik orang lain harus mentok, di
     * SETIAP rute yang mengikat nomor — bukan cuma di daftarnya.
     */
    public function test_penaut_tidak_bisa_menembak_id_nomor_orang_lain(): void
    {
        $satu = User::factory()->penaut()->create();
        $dua = User::factory()->penaut()->create();
        $punyaDua = $this->nomor('punya-dua', $dua);

        // 404, bukan 403 — 403 akan mengakui nomor itu ada.
        $this->actingAs($satu)->get("/nomor/{$punyaDua->id}/status")->assertNotFound();
        $this->actingAs($satu)->post("/nomor/{$punyaDua->id}/siapkan")->assertNotFound();
        $this->actingAs($satu)->post("/nomor/{$punyaDua->id}/qr")->assertNotFound();
        $this->actingAs($satu)->post("/nomor/{$punyaDua->id}/profil", ['nomor' => '628123'])->assertNotFound();

        // Juga 404, bukan 403 — dan itu urutan yang benar. Penerjemahan
        // `{device}` jadi model terjadi SEBELUM penjaga aksi sempat jalan, jadi
        // nomor milik orang lain memang "tidak ada" bagi dia. Lapis Aksi baru
        // bicara untuk nomor yang memang boleh ia lihat (lihat uji di bawah).
        $this->actingAs($satu)->put("/nomor/{$punyaDua->id}", [
            'kuota_harian' => 999, 'aktif' => false, 'warmup' => true,
        ])->assertNotFound();
        $this->actingAs($satu)->delete("/nomor/{$punyaDua->id}")->assertNotFound();

        $this->assertSame(20, $punyaDua->fresh()->kuota_harian);
        $this->assertDatabaseHas('wa_devices', ['id' => $punyaDua->id]);
    }

    /**
     * Dua lapis yang berbeda, dan keduanya harus tetap berdiri sendiri:
     * nomor orang lain → 404 (tidak terlihat), nomor sendiri → 403 (terlihat,
     * tapi Penaut tetap tidak boleh membongkar).
     */
    public function test_nomor_sendiri_pun_tidak_bisa_dibongkar_penaut(): void
    {
        $penaut = User::factory()->penaut()->create();
        $punyaDia = $this->nomor('punya-dia', $penaut);

        $this->actingAs($penaut)->get("/nomor/{$punyaDia->id}/status")->assertOk();

        $this->actingAs($penaut)->put("/nomor/{$punyaDia->id}", [
            'kuota_harian' => 999, 'aktif' => false, 'warmup' => true,
        ])->assertForbidden();
        $this->actingAs($penaut)->post("/nomor/{$punyaDia->id}/logout")->assertForbidden();
        $this->actingAs($penaut)->delete("/nomor/{$punyaDia->id}")->assertForbidden();

        $this->assertSame(20, $punyaDia->fresh()->kuota_harian);
    }

    public function test_nomor_lama_tanpa_pemilik_tersembunyi_dari_penaut(): void
    {
        // Kalau nomor tanpa pemilik dianggap milik semua orang, pemisahannya
        // bocor untuk setiap nomor yang ada sebelum kolom ini lahir.
        $penaut = User::factory()->penaut()->create();
        $lama = $this->nomor('nomor-lama', null);

        $this->actingAs($penaut)->get("/nomor/{$lama->id}/status")->assertNotFound();
    }

    public function test_nomor_yang_baru_ditambah_tercatat_atas_nama_penambahnya(): void
    {
        $penaut = User::factory()->penaut()->create();

        $palsu = Mockery::mock(MpwaClient::class);
        $palsu->shouldReceive('generateQr')->andReturn(
            ['ok' => true, 'qr' => null, 'terhubung' => false, 'pesan' => null, 'mentah' => []]
        );
        $this->app->instance(MpwaClient::class, $palsu);

        $this->actingAs($penaut)->post('/nomor', ['nama' => 'nomor-penaut'])->assertRedirect();

        $this->assertSame($penaut->id, WaDevice::where('nama', 'nomor-penaut')->first()->dibuat_oleh);

        // Dan langsung terlihat olehnya sendiri — kalau tidak, nomor yang baru
        // saja ia tambahkan lenyap dari daftarnya.
        $this->actingAs($penaut)->get('/nomor')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('devices', 1));
    }

    /**
     * Mesin kirim memakai SELURUH kolam nomor, bukan hanya milik seseorang —
     * kampanye tidak punya "pengguna yang sedang login".
     */
    public function test_pemisahan_ini_tidak_mempersempit_kolam_kampanye(): void
    {
        $penaut = User::factory()->penaut()->create();
        $a = $this->nomor('kolam-a', $penaut);
        $b = $this->nomor('kolam-b', null);

        $a->update(['status' => WaDevice::STATUS_CONNECTED]);
        $b->update(['status' => WaDevice::STATUS_CONNECTED]);

        $this->assertSame(2, WaDevice::query()->aktif()->terhubung()->count());
    }
}
