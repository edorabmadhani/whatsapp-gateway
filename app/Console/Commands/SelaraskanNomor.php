<?php

namespace App\Console\Commands;

use App\Models\WaDevice;
use App\Services\Mpwa\MpwaClient;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Selaraskan status nomor dengan keadaan sebenarnya di gerbang.
 *
 * Tanpa ini, status di aplikasi hanya berubah saat dialog scan dibuka. Nomor
 * yang putus di gerbang tetap tertulis "Tersambung" di sini selamanya — dan
 * itu berbahaya, bukan sekadar tampilan salah: PemilihNomor menyaring kandidat
 * berdasarkan status LOKAL, jadi ia akan terus memilih nomor mati, seluruh
 * kirimannya gagal, dan circuit breaker menjeda kampanye tanpa sebab yang
 * jelas.
 *
 * Satu panggilan `/info-devices` mengembalikan semua device sekaligus, jadi
 * biayanya tetap satu permintaan per menit berapa pun jumlah nomornya —
 * penting karena gerbang membatasi 60 permintaan/menit per IP.
 */
class SelaraskanNomor extends Command
{
    protected $signature = 'nomor:selaraskan';

    protected $description = 'Samakan status nomor dengan keadaan di gerbang MPWA';

    public function handle(MpwaClient $mpwa): int
    {
        $lokal = WaDevice::all();

        if ($lokal->isEmpty()) {
            return self::SUCCESS;
        }

        $diGerbang = $mpwa->statusSemuaDevice();

        if ($diGerbang === []) {
            $this->warn('Gerbang tidak mengembalikan device apa pun — status dibiarkan.');

            return self::SUCCESS;
        }

        $berubah = 0;

        foreach ($lokal as $device) {
            // Device yang hilang dari gerbang dianggap terputus, bukan dibiarkan
            // apa adanya — kalau tidak, nomor yang dihapus di gerbang tetap
            // terpilih sebagai pengirim di sini.
            $status = $diGerbang[$device->nama] ?? null;

            // Gerbang BELUM PERNAH melapor tentang nomor ini — berbeda dari
            // "gerbang bilang tidak tersambung". Di DANWA keadaan itu muncul
            // sebagai `status_gerbang` NULL, yang tiba di sini sebagai string
            // kosong.
            //
            // Menyamakannya dengan "terputus" pernah nyaris fatal: tepat setelah
            // kolom itu ditambahkan, seluruh armada akan ditandai terputus dalam
            // satu tik penjadwal, kolam pengirim jadi kosong, dan semua kampanye
            // berhenti tanpa pesan galat. Migrasi 2026_08_09_160000 menutup
            // jendela itu; penjaga ini lapis keduanya.
            if ($status !== null && trim($status) === '') {
                continue;
            }

            $baru = match (true) {
                $status === null => WaDevice::STATUS_DISCONNECTED,
                Str::lower($status) === 'connected' => WaDevice::STATUS_CONNECTED,
                default => WaDevice::STATUS_DISCONNECTED,
            };

            // Device yang belum pernah ditautkan tetap "pending", bukan
            // "disconnected" — dua hal itu berbeda artinya bagi pengguna.
            if ($device->status === WaDevice::STATUS_PENDING && $baru === WaDevice::STATUS_DISCONNECTED) {
                continue;
            }

            if ($device->status !== $baru) {
                // Disimpan sebelum update — kalau dibaca sesudahnya, keduanya
                // menampilkan nilai baru dan lognya jadi tidak berguna.
                $lama = $device->status;

                $device->update([
                    'status' => $baru,
                    'terakhir_terhubung_at' => $baru === WaDevice::STATUS_CONNECTED
                        ? now()
                        : $device->terakhir_terhubung_at,
                ]);

                $this->line("  {$device->nama}: {$lama} → {$baru}");
                $berubah++;
            }
        }

        if ($berubah > 0) {
            $this->info("{$berubah} nomor diselaraskan.");
        }

        return self::SUCCESS;
    }
}
