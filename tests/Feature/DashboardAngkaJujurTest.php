<?php

namespace Tests\Feature;

use App\Models\DaftarKontak;
use App\Models\Kampanye;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Dua angka dashboard yang bisa berbohong justru saat keadaan paling gawat.
 *
 * Dashboard hanya berguna kalau angkanya bisa dipercaya tanpa diperiksa ulang.
 * Angka yang salah lebih buruk daripada tidak ada angka: orang berhenti
 * memeriksa begitu kartunya terlihat tenang.
 */
class DashboardAngkaJujurTest extends TestCase
{
    use RefreshDatabase;

    private function kampanye(string $status, string $nama): Kampanye
    {
        $daftar = DaftarKontak::firstOrCreate(
            ['nama' => 'daftar uji'],
            ['berkas_nama_asli' => 'uji.csv', 'berkas_path' => 'kontak/uji.csv', 'berkas_ukuran' => 10],
        );

        return Kampanye::create([
            'nama' => $nama,
            'daftar_kontak_id' => $daftar->id,
            'pesan' => 'halo',
            'jam_mulai' => '08:00',
            'jam_selesai' => '17:00',
            'jeda_min' => 45,
            'jeda_maks' => 120,
            'kuota_harian' => 0,
            'status' => $status,
        ]);
    }

    private function props(): array
    {
        return $this->actingAs(User::factory()->pemilik()->create())
            ->get('/dashboard')
            ->viewData('page')['props'] ?? [];
    }

    public function test_kampanye_berjalan_tidak_mentok_di_lima(): void
    {
        // Daftar di kartu memang dipotong 5 — itu benar, layarnya terbatas.
        // Tapi ANGKANYA harus tetap jujur, karena angka itulah yang dipakai
        // orang untuk memutuskan perlu membuka halaman Kampanye atau tidak.
        for ($i = 1; $i <= 7; $i++) {
            $this->kampanye(Kampanye::STATUS_BERJALAN, "kampanye-{$i}");
        }

        $kampanye = $this->props()['kampanye'] ?? [];

        $this->assertSame(7, $kampanye['berjalan'] ?? null,
            'Hitungan diambil dari koleksi yang sudah dipotong limit(5).');
        $this->assertCount(5, $kampanye['daftar'] ?? []);
    }

    public function test_kampanye_yang_dijeda_circuit_breaker_tetap_terhitung(): void
    {
        // Kasus yang paling penting: 5 kampanye berjalan MENDESAK keluar
        // kampanye yang dijeda dari daftar, karena urutannya mendahulukan yang
        // berjalan. Kalau angkanya juga dihitung dari daftar itu, kampanye yang
        // dijeda otomatis oleh circuit breaker hilang tanpa jejak — padahal
        // itulah satu-satunya alarm yang bikin kartu ini ada.
        for ($i = 1; $i <= 5; $i++) {
            $this->kampanye(Kampanye::STATUS_BERJALAN, "jalan-{$i}");
        }

        $dijeda = $this->kampanye(Kampanye::STATUS_JEDA, 'kena-breaker');
        $dijeda->update(['alasan_jeda' => 'Gagal 5 kali beruntun.']);

        $kampanye = $this->props()['kampanye'] ?? [];

        $this->assertSame(1, $kampanye['jeda'] ?? null,
            'Kampanye yang dijeda circuit breaker tidak boleh hilang dari hitungan.');
    }

    public function test_kapasitas_nol_membedakan_tanpa_batas_dari_armada_tumbang(): void
    {
        // Prop `ada_tanpa_batas` inilah yang membedakan "bebas tanpa batas"
        // dari "tidak ada satu pun nomor yang bisa mengirim". Tanpa prop itu
        // dikirim, layar tidak punya cara membedakannya dan memilih kalimat
        // yang menenangkan untuk keadaan yang justru paling gawat.
        $kuota = $this->props()['kuota'] ?? [];

        $this->assertArrayHasKey('ada_tanpa_batas', $kuota);
        $this->assertIsBool($kuota['ada_tanpa_batas']);
    }
}
