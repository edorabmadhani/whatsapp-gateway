<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Isi awal `wa_devices.webhook` — menutup kematian SENYAP pada arah pesan masuk.
 *
 * MASALAHNYA
 *
 * Migrasi 2026_08_09_150000 menambahkan kolom `webhook` tanpa mengisinya. Di
 * gerbang lama seluruh 37 nomor punya webhook; sesudah migrasi, nol.
 *
 * Kegagalannya JAUH lebih senyap daripada ranjau `status_gerbang` yang sudah
 * ditutup, karena tidak ada satu pun penjaga yang menyala:
 *
 *   getUrlWebhook  -> baris ADA, kolomnya kosong -> mengembalikan `null`
 *                     (BUKAN `false`, jadi penjaga "webhook tidak terbaca" diam)
 *   incomingMessage -> penjaga "device tidak terbaca" juga diam, barisnya ada
 *                   -> `webhookUrl != null` bernilai false
 *                   -> webhook TIDAK PERNAH dipanggil
 *                   -> cabang bot AI semuanya mati di DANWA
 *                   -> `if (!replyContent) return;` — pesan dikonsumsi, dibuang
 *
 * Gejalanya: semua nomor tampak SEHAT (status Connected, kampanye keluar jalan
 * normal, log gerbang bersih), tapi Inbox tidak pernah bertambah satu percakapan
 * pun dan corong balasan berjenjang tidak pernah menyala untuk siapa pun.
 * Operator akan membacanya sebagai "kok sepi", bukan sebagai kerusakan.
 *
 * Tidak ada jalur pemulihan otomatis: satu-satunya penulis kolom ini adalah
 * `MpwaClient::generateQr()`, yang hanya dipanggil saat menambah nomor BARU atau
 * saat dialog scan dibuka. Nomor lama yang dipulihkan lewat salinan folder
 * `credentials/` tidak pernah melewati keduanya.
 *
 * KENAPA TIDAK MENYALIN DARI TABEL `devices` LAMA
 *
 * Tabel itu ada di database yang berbeda dan tidak terjangkau dari migrasi
 * Laravel. Untungnya tidak perlu: URL-nya DETERMINISTIK dan bisa dirakit ulang
 * persis dari aturan yang sama dengan `DeviceController::urlWebhook()`.
 *
 * Dirakit dari `config('app.url')`, bukan helper `url()`, supaya hasilnya tidak
 * bergantung pada konteks permintaan HTTP saat migrasi dijalankan lewat CLI.
 *
 * Idempoten: hanya menyentuh baris yang `webhook`-nya masih NULL.
 */
return new class extends Migration
{
    public function up(): void
    {
        $rahasia = (string) config('services.mpwa.webhook_secret');

        if ($rahasia === '') {
            // Tanpa rahasia, URL yang terbentuk akan DITOLAK 403 oleh
            // WebhookWaController — lebih buruk daripada kosong, karena
            // penolakannya terlihat seperti webhook yang salah dipasang.
            // Lebih baik berhenti dengan keras di sini.
            echo PHP_EOL;
            echo '  !! MPWA_WEBHOOK_SECRET kosong — kolom webhook TIDAK diisi.'.PHP_EOL;
            echo '     Isi rahasianya di .env lalu jalankan ulang migrasi ini,'.PHP_EOL;
            echo '     kalau tidak SELURUH pesan masuk akan dibuang diam-diam.'.PHP_EOL;
            echo PHP_EOL;

            return;
        }

        $akar = rtrim((string) config('app.url'), '/');

        foreach (DB::table('wa_devices')->whereNull('webhook')->pluck('nama', 'id') as $id => $nama) {
            DB::table('wa_devices')->where('id', $id)->update([
                'webhook' => $akar.'/api/webhook/wa?'.http_build_query([
                    'rahasia' => $rahasia,
                    'device' => $nama,
                ]),
            ]);
        }
    }

    public function down(): void
    {
        // Sengaja tidak dikosongkan: kolom ini bisa saja sudah diperbarui
        // `generateQr` dengan nilai yang lebih benar sesudah migrasi berjalan.
    }
};
