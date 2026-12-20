<?php

namespace App\Jobs;

use App\Models\DaftarKontak;
use App\Models\Kontak;
use App\Models\WaDevice;
use App\Services\Kirim\PemeriksaNomor;
use App\Services\Kirim\VonisNomor;
use App\Services\Mpwa\MpwaClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Mengecek satu batch kontak ke WhatsApp lewat `/check-number`.
 *
 * KENAPA BER-BATCH DAN LEWAT ANTREAN:
 * Satu kontak = satu panggilan ke gerbang. Daftar 1.000 kontak berarti 1.000
 * panggilan — mustahil dilakukan saat unggah tanpa membuat request web
 * menggantung dan timeout. Job ini mengerjakan sepotong, lalu mengantre
 * potongan berikutnya, sehingga pekerjaan sepanjang apa pun tetap jalan.
 *
 * Gerbang MPWA membatasi 60 permintaan per menit PER IP untuk seluruh
 * endpoint-nya. Batch dibuat kecil dan diberi jeda supaya pengecekan ini tidak
 * memakan seluruh jatah dan mengganggu pengiriman pesan yang sedang berjalan.
 */
class ValidasiKontakJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    /**
     * @param  int  $putaranKosong  Berapa putaran beruntun yang belum menghasilkan
     *                              apa pun. Dibawa antar-putaran karena job ini
     *                              mengantre dirinya sendiri — tidak ada tempat
     *                              lain untuk menyimpannya.
     */
    public function __construct(
        private readonly int $daftarId,
        private readonly int $putaranKosong = 0,
    ) {}

    public function handle(MpwaClient $mpwa, PemeriksaNomor $pemeriksa): void
    {
        $daftar = DaftarKontak::find($this->daftarId);

        if (! $daftar) {
            return;
        }

        // Pengecekan butuh satu nomor tersambung sebagai "penanya", dan nomor itu
        // harus punya IDENTITAS (kolom `nomor`) — tanpa identitas, PemeriksaNomor
        // tidak punya sasaran aman untuk membuktikan sesinya hidup, vonisnya tak
        // pernah AKTIF, dan validasi akan mandek selamanya.
        $device = WaDevice::query()->aktif()->terhubung()->whereNotNull('nomor')->first();

        if (! $device) {
            // Ada nomor tersambung tapi identitasnya belum diketahui? Itu bukan
            // kegagalan permanen — cukup tunda, jangan memvonis kontak apa pun.
            $adaTanpaIdentitas = WaDevice::query()->aktif()->terhubung()->exists();

            if ($adaTanpaIdentitas) {
                Log::warning("Validasi daftar {$this->daftarId} ditunda: nomor tersambung belum punya identitas untuk diuji.");
                $this->tundaKarenaPengecekTakTerbukti(DaftarKontak::find($this->daftarId));

                return;
            }
        }

        if (! $device) {
            $daftar->update(['status_validasi' => DaftarKontak::VALIDASI_BELUM]);
            Log::warning("Validasi daftar {$daftar->id} dihentikan: tidak ada nomor tersambung.");

            return;
        }

        $batch = $daftar->kontak()->belumDicek()
            ->limit(max(1, (int) config('whatsapp.validasi.ukuran_batch', 10)))
            ->get();

        if ($batch->isEmpty()) {
            $daftar->update([
                'status_validasi' => DaftarKontak::VALIDASI_SELESAI,
                'divalidasi_at' => now(),
            ]);

            return;
        }

        // Nomor PENGECEK harus TERBUKTI hidup dulu sebelum jawabannya dipercaya.
        //
        // `$device` di atas dipilih hanya dari status di database, dan status itu
        // terbukti bisa berbohong (lihat PemeriksaNomor). Kalau sesi pengecek
        // sebenarnya mati, `cekNomor` menjawab `false` untuk nomor yang
        // sebenarnya ADA — dan di bawah ini vonisnya PERMANEN (`tidak_valid`),
        // sehingga kontak sah terbuang dari semua kampanye tanpa bisa dicoba
        // lagi. Persis kelas kesalahan yang sudah ditutup di jalur kirim; di
        // sini sempat tertinggal.
        if ($pemeriksa->periksa($device)->vonis !== VonisNomor::AKTIF) {
            $this->tundaKarenaPengecekTakTerbukti($daftar);

            return;
        }

        $adaKemajuan = false;

        foreach ($batch as $kontak) {
            $ada = $mpwa->cekNomor($device->nama, $kontak->nomor);

            if ($ada === null) {
                // Tidak bisa dipastikan (gerbang error / timeout). TIDAK ditandai
                // tidak valid — menandai salah berarti kontak sah ikut terbuang.
                // Tapi percobaannya dihitung, supaya nomor yang selamanya gagal
                // tidak membuat job ini mengantre dirinya sendiri tanpa henti.
                $kontak->increment('percobaan');

                if ($kontak->percobaan >= Kontak::MAKS_PERCOBAAN) {
                    $kontak->update(['catatan' => 'Tidak bisa dipastikan setelah '.Kontak::MAKS_PERCOBAAN.' percobaan.']);
                    $adaKemajuan = true; // keluar dari antrean lewat batas percobaan
                }

                continue;
            }

            $adaKemajuan = true;

            $kontak->update([
                'status' => $ada ? Kontak::STATUS_VALID : Kontak::STATUS_TIDAK_VALID,
                'catatan' => $ada ? null : 'Nomor tidak terdaftar di WhatsApp.',
                'dicek_at' => now(),
            ]);
        }

        $jeda = max(1, (int) config('whatsapp.validasi.jeda_detik', 20));

        if (! $adaKemajuan) {
            // SATU putaran gagal itu WAJAR: gerbang membatasi 60 permintaan per
            // menit untuk semua endpoint sekaligus, jadi saat kampanye sedang
            // ramai mengirim, jatah untuk pengecekan bisa habis sesaat.
            //
            // Versi pertama langsung menyerah di sini, dan itulah sebabnya
            // validasi 475 kontak berhenti sendiri di angka ~226 tanpa satu pun
            // kontak kehabisan percobaan. Sekarang ia mundur sejenak lalu
            // mencoba lagi, dan baru menyerah setelah beberapa putaran beruntun
            // benar-benar tidak menghasilkan apa-apa.
            $kosong = $this->putaranKosong + 1;
            $maks = max(1, (int) config('whatsapp.validasi.maks_putaran_kosong', 5));

            if ($kosong >= $maks) {
                $daftar->update(['status_validasi' => DaftarKontak::VALIDASI_BELUM]);
                Log::warning("Validasi daftar {$daftar->id} dihentikan setelah {$kosong} putaran beruntun tanpa hasil.");

                return;
            }

            // Mundur makin lama tiap kegagalan beruntun, supaya tidak ikut
            // memperparah kemacetan yang sedang terjadi di gerbang.
            self::dispatch($this->daftarId, $kosong)->delay(now()->addSeconds($jeda * $kosong));

            return;
        }

        // Ada kemajuan: hitungan putaran kosong direset, lanjut ke potongan
        // berikutnya dengan laju normal.
        self::dispatch($this->daftarId)->delay(now()->addSeconds($jeda));
    }

    /**
     * Pengecek tidak terbukti hidup — tunda, jangan memvonis apa pun.
     *
     * Diperlakukan sama seperti putaran tanpa kemajuan: mundur lalu coba lagi,
     * dan menyerah hanya setelah beberapa putaran beruntun. Tidak ada kontak
     * yang ditandai apa pun, karena satu-satunya alat ukurnya sedang tidak bisa
     * dipercaya.
     */
    private function tundaKarenaPengecekTakTerbukti(DaftarKontak $daftar): void
    {
        $jeda = max(1, (int) config('whatsapp.validasi.jeda_detik', 20));
        $kosong = $this->putaranKosong + 1;
        $maks = max(1, (int) config('whatsapp.validasi.maks_putaran_kosong', 5));

        if ($kosong >= $maks) {
            $daftar->update(['status_validasi' => DaftarKontak::VALIDASI_BELUM]);
            Log::warning("Validasi daftar {$daftar->id} dihentikan: nomor pengecek tidak terbukti hidup setelah {$kosong} putaran.");

            return;
        }

        self::dispatch($this->daftarId, $kosong)->delay(now()->addSeconds($jeda * $kosong));
    }

    public function failed(\Throwable $e): void
    {
        Log::error("ValidasiKontakJob gagal untuk daftar {$this->daftarId}: ".$e->getMessage());

        DaftarKontak::where('id', $this->daftarId)
            ->update(['status_validasi' => DaftarKontak::VALIDASI_BELUM]);
    }
}
