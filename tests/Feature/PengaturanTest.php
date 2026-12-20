<?php

namespace Tests\Feature;

use App\Models\Pengaturan;
use App\Models\User;
use App\Models\WaDevice;
use App\Services\Mpwa\MpwaClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * Halaman Pengaturan: batas kirim untuk SEMUA nomor sekaligus.
 *
 * Dibuat karena menyetel belasan nomor satu per satu lewat dialog "Atur" itu
 * melelahkan dan gampang tidak konsisten — satu nomor terlewat lalu diam-diam
 * mengirim jauh di atas ambang aman.
 */
class PengaturanTest extends TestCase
{
    use RefreshDatabase;

    private function nomor(string $nama, int $kuota, ?string $warmupMulai = null): WaDevice
    {
        return WaDevice::create([
            'nama' => $nama,
            'status' => WaDevice::STATUS_CONNECTED,
            'aktif' => true,
            'kuota_harian' => $kuota,
            'warmup_mulai' => $warmupMulai,
        ]);
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    public function test_menyimpan_pengaturan_tidak_langsung_mengubah_nomor_yang_ada(): void
    {
        // Menyimpan hanya menetapkan BAKU untuk nomor baru. Mengubah nomor yang
        // sedang dipakai kampanye harus jadi tindakan sadar, bukan efek samping.
        $d = $this->nomor('lama', 100);

        $this->actingAs($this->admin())->post('/pengaturan', [
            'kuota_harian_baku' => 50,
            'warmup_otomatis' => true,
            'warmup_target' => 50,
            'mode_kirim' => 'bergiliran',
            'jatah_giliran' => 0,
        ])->assertSessionHas('success');

        $this->assertSame(50, Pengaturan::kuotaBaku());
        $this->assertSame(100, $d->fresh()->kuota_harian, 'Nomor lama tidak boleh ikut berubah saat menyimpan.');
    }

    public function test_nomor_baru_memakai_baku_dari_pengaturan(): void
    {
        Pengaturan::simpanBanyak([
            Pengaturan::KUOTA_BAKU => 30,
            Pengaturan::WARMUP_OTOMATIS => false,
        ]);

        $palsu = Mockery::mock(MpwaClient::class);
        $palsu->shouldReceive('generateQr')->andReturn(['ok' => true, 'qr' => null, 'terhubung' => false, 'pesan' => null, 'mentah' => []]);
        $this->app->instance(MpwaClient::class, $palsu);

        $this->actingAs($this->admin())->post('/nomor', ['nama' => 'baru'])->assertRedirect();

        $baru = WaDevice::where('nama', 'baru')->first();

        $this->assertSame(30, $baru->kuota_harian);
        $this->assertNull($baru->warmup_mulai, 'Pemanasan otomatis dimatikan, jadi tidak boleh menyala.');
    }

    public function test_terapkan_menyamakan_kuota_semua_nomor(): void
    {
        $a = $this->nomor('a', 100);
        $b = $this->nomor('b', 0);
        Pengaturan::simpanBanyak([Pengaturan::KUOTA_BAKU => 50]);

        $this->actingAs($this->admin())->post('/pengaturan/terapkan', [
            'samakan_kuota' => true,
            'nyalakan_warmup' => false,
        ])->assertSessionHas('success');

        $this->assertSame(50, $a->fresh()->kuota_harian);
        $this->assertSame(50, $b->fresh()->kuota_harian);
    }

    /**
     * Pengaman terpenting di sini: menyalakan ulang pemanasan pada nomor yang
     * SEDANG berjalan akan mengembalikannya ke hari ke-1 dan MENURUNKAN
     * batasnya drastis — kebalikan dari yang diinginkan orang yang menekan
     * tombol "terapkan".
     */
    public function test_terapkan_tidak_mengulang_pemanasan_nomor_yang_sedang_berjalan(): void
    {
        $sedangHangat = $this->nomor('hangat', 0, now()->subDays(10)->toDateString());
        $belumPernah = $this->nomor('dingin', 0);

        $hariSebelumnya = $sedangHangat->statusWarmup()['hari'];

        $this->actingAs($this->admin())->post('/pengaturan/terapkan', [
            'samakan_kuota' => false,
            'nyalakan_warmup' => true,
        ])->assertSessionHas('success');

        $this->assertSame($hariSebelumnya, $sedangHangat->fresh()->statusWarmup()['hari'],
            'Pemanasan yang sedang berjalan tidak boleh direset ke hari ke-1.');

        $this->assertNotNull($belumPernah->fresh()->warmup_mulai,
            'Nomor yang belum pernah dipanaskan harus mulai hari ini.');
    }

    public function test_target_pemanasan_menekan_batas_harian_nyata(): void
    {
        // Bukti pengaturan ini benar-benar dipakai perhitungan kuota, bukan
        // sekadar tersimpan di tabel.
        $d = $this->nomor('uji', 0, now()->subDays(30)->toDateString()); // pemanasan selesai

        $this->assertSame(50, $d->kuotaEfektif());

        Pengaturan::simpanBanyak([Pengaturan::WARMUP_TARGET => 20]);

        $this->assertSame(20, $d->fresh()->kuotaEfektif());
    }

    public function test_operator_tidak_bisa_membuka_maupun_menyimpan(): void
    {
        // Isinya batas kirim seluruh sistem — bukan wewenang Operator.
        $operator = User::factory()->operator()->create();

        $this->actingAs($operator)->get('/pengaturan')->assertForbidden();
        $this->actingAs($operator)->post('/pengaturan', [
            'kuota_harian_baku' => 999, 'warmup_otomatis' => false, 'warmup_target' => 999,
        ])->assertForbidden();
        $this->actingAs($operator)->post('/pengaturan/terapkan', [
            'samakan_kuota' => true, 'nyalakan_warmup' => false,
        ])->assertForbidden();
    }

    public function test_menolak_angka_di_luar_akal(): void
    {
        $this->actingAs($this->admin())->post('/pengaturan', [
            'kuota_harian_baku' => 5000,
            'warmup_otomatis' => true,
            'warmup_target' => 50,
        ])->assertSessionHasErrors('kuota_harian_baku');
    }

    /**
     * Dilaporkan user 7 Agu 2026: "kok gak berganti ya bro?" — ia menyetel
     * target 1000, tapi jadwal tetap mentok 50.
     *
     * Sebabnya `min($jadwal, $target)`: target hanya bisa MENURUNKAN, tak
     * pernah menaikkan. Angka yang diketik seolah tidak berpengaruh sama sekali.
     */
    public function test_target_di_atas_bawaan_benar_benar_menaikkan_batas(): void
    {
        $d = $this->nomor('uji', 0, now()->subDays(30)->toDateString()); // pemanasan selesai

        Pengaturan::simpanBanyak([Pengaturan::WARMUP_TARGET => 200]);

        $this->assertSame(200, $d->fresh()->kuotaEfektif(),
            'Target di atas 50 harus benar-benar berlaku, bukan dipangkas balik ke 50.');
    }

    public function test_seluruh_tanjakan_ikut_diskalakan_ke_target(): void
    {
        // Bentuk tanjakannya dipertahankan: hari pertama tetap sepersepuluh
        // dari puncak (5 dari 50), jadi pada target 200 ia menjadi 20.
        $this->assertSame(20, WaDevice::batasWarmup(1, 200));
        $this->assertSame(200, WaDevice::batasWarmup(18, 200));
    }

    public function test_target_lebih_kecil_tetap_menekan_seperti_dulu(): void
    {
        $this->assertSame(2, WaDevice::batasWarmup(1, 20));
        $this->assertSame(20, WaDevice::batasWarmup(18, 20));
    }

    public function test_target_bawaan_tidak_mengubah_perilaku_lama(): void
    {
        // Pengaman terhadap perbaikan ini sendiri: pada target 50, angkanya
        // harus persis sama dengan jadwal di config.
        $this->assertSame(5, WaDevice::batasWarmup(1, 50));
        $this->assertSame(10, WaDevice::batasWarmup(3, 50));
        $this->assertSame(50, WaDevice::batasWarmup(18, 50));
    }

    public function test_pemanasan_menimpa_kuota_manual(): void
    {
        // Inilah yang membuat user mengira setelannya tidak tersimpan: kuota
        // 500 tersimpan benar, tapi yang BERLAKU 5 karena pemanasan hari ke-1.
        $d = $this->nomor('baru', 500, now()->toDateString());

        $this->assertSame(500, $d->kuota_harian);
        $this->assertSame(5, $d->kuotaEfektif());
    }

    /**
     * Hari pemanasan <= 0 harus dijepit ke hari PERTAMA, bukan batas penuh.
     *
     * `$jadwal[$hari - 1]` dengan hari 0 menghasilkan indeks -1 yang tidak ada,
     * lalu jatuh ke `?? end($jadwal)` = BATAS PENUH — kebalikan dari yang benar.
     * Nomor yang `warmup_mulai`-nya bertanggal masa depan akan langsung boleh
     * mengirim volume penuh alih-alih dipanaskan pelan.
     */
    public function test_hari_warmup_nol_atau_negatif_dijepit_ke_hari_pertama(): void
    {
        $hariPertama = WaDevice::batasWarmup(1, 50);

        $this->assertSame($hariPertama, WaDevice::batasWarmup(0, 50));
        $this->assertSame($hariPertama, WaDevice::batasWarmup(-5, 50));
        $this->assertNotSame(50, WaDevice::batasWarmup(0, 50),
            'Hari 0 tidak boleh mendapat batas penuh.');
    }

    /**
     * BUG (audit): kuota manual diabaikan SELAMANYA setelah warmup selesai.
     *
     * `warmup_mulai` tak pernah dibersihkan otomatis, jadi nomor yang sudah lama
     * selesai dipanaskan terus memakai target global — rem darurat (menurunkan
     * kuota satu nomor mencurigakan) diam-diam tidak berpengaruh.
     */
    public function test_kuota_manual_berlaku_lagi_setelah_warmup_selesai(): void
    {
        $d = $this->nomor('matang', 20, now()->subDays(60)->toDateString()); // warmup jauh selesai

        $this->assertFalse($d->statusWarmup()['aktif']);
        $this->assertSame(20, $d->kuotaEfektif(),
            'Setelah pemanasan selesai, kuota manual harus berlaku lagi.');
    }

    public function test_kuota_manual_bisa_menekan_lebih_rendah_saat_warmup_aktif(): void
    {
        // Pemanasan itu plafon keselamatan, bukan lantai — admin harus tetap
        // bisa mengerem lebih pelan dari jadwal.
        $d = $this->nomor('rem', 2, now()->toDateString()); // hari 1 = 5/hari

        $this->assertTrue($d->statusWarmup()['aktif']);
        $this->assertSame(2, $d->kuotaEfektif());
    }
}
