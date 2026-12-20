<?php

namespace App\Services\Kontak;

use App\Models\DaftarKontak;
use App\Models\Kontak;
use App\Support\NomorIndonesia;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Mengubah berkas unggahan menjadi baris kontak.
 *
 * Berkas aslinya TIDAK dibuang setelah diproses — lihat alasannya di migrasi
 * `daftar_kontak`. Impor bisa diulang dari berkas yang sama kalau ternyata
 * aturan parsing perlu diperbaiki.
 */
class ImporKontak
{
    /** Ditulis per potongan supaya tidak menahan ribuan baris di memori. */
    private const UKURAN_POTONGAN = 500;

    public function __construct(private readonly PembacaBerkas $pembaca) {}

    /**
     * @return array{baris: int, masuk: int, duplikat: int, ditolak: int}
     */
    public function jalankan(DaftarKontak $daftar): array
    {
        $path = Storage::disk('local')->path($daftar->berkas_path);
        $ekstensi = pathinfo($daftar->berkas_nama_asli, PATHINFO_EXTENSION);

        $baris = 0;
        $duplikat = 0;
        $ditolak = 0;
        $masuk = 0;

        /** @var array<string, true> $sudahAda nomor yang sudah dipakai di daftar ini */
        $sudahAda = [];
        $potongan = [];

        foreach ($this->pembaca->baca($path, $ekstensi) as $data) {
            $baris++;

            $hasil = NomorIndonesia::normalisasi($data['nomor']);
            $nomorAsli = mb_substr(trim((string) $data['nomor']), 0, 40);

            if ($hasil['nomor'] === null) {
                $ditolak++;
                $potongan[] = [
                    'daftar_kontak_id' => $daftar->id,
                    'nama' => $this->potong($data['nama']),
                    'nomor' => 'X'.substr(md5($nomorAsli.$baris), 0, 18), // penanda unik, bukan nomor sungguhan
                    'nomor_asli' => $nomorAsli !== '' ? $nomorAsli : '(kosong)',
                    'status' => Kontak::STATUS_DITOLAK,
                    'catatan' => $hasil['alasan'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            } elseif (isset($sudahAda[$hasil['nomor']])) {
                // Duplikat tidak disimpan sebagai baris — cukup dihitung, supaya
                // daftar tidak menggelembung oleh data yang sama.
                $duplikat++;
            } else {
                $sudahAda[$hasil['nomor']] = true;
                $masuk++;
                $potongan[] = [
                    'daftar_kontak_id' => $daftar->id,
                    'nama' => $this->potong($data['nama']),
                    'nomor' => $hasil['nomor'],
                    'nomor_asli' => $nomorAsli,
                    'status' => Kontak::STATUS_BARU,
                    'catatan' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            if (count($potongan) >= self::UKURAN_POTONGAN) {
                $this->simpan($potongan);
                $potongan = [];
            }
        }

        if ($potongan !== []) {
            $this->simpan($potongan);
        }

        $daftar->update([
            'jumlah_baris' => $baris,
            'jumlah_kontak' => $masuk,
            'jumlah_duplikat' => $duplikat,
            'jumlah_ditolak' => $ditolak,
        ]);

        return ['baris' => $baris, 'masuk' => $masuk, 'duplikat' => $duplikat, 'ditolak' => $ditolak];
    }

    /**
     * @param  array<int, array<string, mixed>>  $potongan
     */
    private function simpan(array $potongan): void
    {
        DB::table('kontak')->insertOrIgnore($potongan);
    }

    private function potong(?string $nama): ?string
    {
        $nama = trim((string) $nama);

        return $nama === '' ? null : mb_substr($nama, 0, 255);
    }
}
