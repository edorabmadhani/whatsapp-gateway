<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Isi awal `status_gerbang` — menutup ranjau deploy yang mematikan kolam pengirim.
 *
 * MASALAHNYA
 *
 * Setelah kolom `status_gerbang` ditambahkan, seluruh baris bernilai NULL sampai
 * proses Node menulisinya. Tapi `nomor:selaraskan` berjalan SETIAP MENIT, dan
 * rantainya begini:
 *
 *   semuaDevice()        -> status_gerbang NULL
 *   statusSemuaDevice()  -> (string) null = ''      <- BUKAN null lagi
 *   SelaraskanNomor      -> '' tidak cocok 'connected' -> default -> disconnected
 *
 * Penjaga "gerbang tidak mengembalikan device apa pun" tidak menyelamatkan:
 * arraynya berisi 37 entri, hanya nilainya yang kosong.
 *
 * Akibatnya, dalam 60 detik setelah DANWA menyala, SEMUA nomor ditandai
 * `disconnected` — termasuk yang sesinya benar-benar hidup. `Kampanye::
 * nomorPengirim()` menyaring `terhubung()`, jadi kolam pengirim kosong dan
 * seluruh kampanye berhenti tanpa satu pun pesan galat.
 *
 * KENAPA DIISI DI MIGRASI, BUKAN DI DAFTAR LANGKAH DEPLOY
 *
 * Prosedur manual yang kalau terlupa menghentikan seluruh armada bukan prosedur
 * yang pantas dipertahankan. Diisi di sini berarti tidak pernah ada jendela di
 * mana kolomnya NULL sementara penjadwal sudah berjalan.
 *
 * SUMBER NILAINYA
 *
 * Kolom `status` milik aplikasi adalah pengetahuan terbaik yang tersedia saat
 * migrasi: ia hasil sinkronisasi terakhir dari gerbang lama. Dipetakan balik ke
 * kosakata gerbang, dan begitu Node menyala ia akan menimpanya dengan pengamatan
 * yang sesungguhnya.
 *
 * `pending` sengaja dibiarkan NULL: nomor yang belum pernah ditautkan memang
 * belum pernah dilaporkan gerbang, dan `SelaraskanNomor` sudah punya cabang
 * khusus yang tidak menurunkan status `pending`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('wa_devices')
            ->whereNull('status_gerbang')
            ->where('status', 'connected')
            ->update(['status_gerbang' => 'Connected', 'status_gerbang_at' => now()]);

        DB::table('wa_devices')
            ->whereNull('status_gerbang')
            ->whereIn('status', ['disconnected', 'banned'])
            ->update(['status_gerbang' => 'Disconnect', 'status_gerbang_at' => now()]);
    }

    public function down(): void
    {
        // Sengaja tidak mengosongkan kembali: begitu gerbang menyala, kolom ini
        // memuat pengamatan sungguhan yang lebih baru daripada tebakan di atas.
        // Membalikkannya akan membuang informasi, bukan memulihkan keadaan.
    }
};
