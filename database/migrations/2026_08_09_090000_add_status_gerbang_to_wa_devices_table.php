<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Laporan mentah gerbang, di kolomnya sendiri — terpisah dari keputusan aplikasi.
 *
 * KENAPA DUA KOLOM, BUKAN SATU
 *
 * Gerbang dan aplikasi memakai KOSAKATA yang berbeda untuk hal yang sama:
 * gerbang menulis 'Connected'/'Disconnect', aplikasi mengenal
 * 'pending'/'connected'/'disconnected'/'banned'. Menyatukannya ke satu kolom
 * terdengar rapi, tapi gagalnya diam-diam dan gejalanya BERBEDA antara produksi
 * dan pengujian:
 *
 *   - Di MySQL, kolasi utf8mb4_unicode_ci membuat 'Connected' = 'connected'
 *     bernilai BENAR, jadi perbandingan tingkat SQL (WaDevice::scopeTerhubung)
 *     tetap lolos.
 *   - Di PHP, `===` peka huruf besar-kecil, jadi WaDevice::terhubung() menolak
 *     device yang sama. Akibatnya KirimSatuPesanJob membuang nomor yang BARU
 *     SAJA dipilih penjadwal: kampanye tidak berhenti, ia jalan pincang lewat
 *     jalur cadangan — jauh lebih sulit didiagnosis daripada berhenti total.
 *   - Di SQLite (yang dipakai suite tes) tidak ada kolasi penyelamat itu, jadi
 *     tes akan menunjukkan gejala yang berbeda dari produksi.
 *
 * Dan 'Disconnect' vs 'disconnected' bukan sekadar beda huruf besar — itu kata
 * yang berbeda, jadi kolasi tidak menolong sama sekali.
 *
 * Dengan kolom terpisah, seluruh kelas kesalahan ini menjadi MUSTAHIL, bukan
 * sekadar dihindari dengan kehati-hatian: kosakata gerbang tidak pernah berbagi
 * kolom dengan kosakata aplikasi, sehingga tidak ada satu pun jalur di mana
 * salah satu pihak bisa menuliskan kata yang salah ke kolom yang salah.
 *
 * PEMBAGIAN KEPEMILIKAN
 *   status_gerbang     -> ditulis gerbang, DIBACA aplikasi. Klaim, bukan vonis.
 *   status             -> tetap milik aplikasi sepenuhnya. Vonis.
 *
 * Pemisahan ini juga yang menjaga rancangan PemeriksaNomor tetap sah: ia
 * memakai klaim gerbang sebagai langkah pertama LALU membuktikannya dengan
 * percobaan nyata. Selama klaim dan vonis tinggal di kolom berbeda dengan
 * pemilik berbeda, membacanya dari basis data lokal tidak membuatnya berhenti
 * jadi klaim independen.
 *
 * CATATAN PENTING TENTANG NULL
 * NULL berarti "gerbang belum pernah melapor tentang nomor ini". Saat ini TIDAK
 * ADA kode yang memperlakukan null sebagai "belum tahu" — PemeriksaNomor dan
 * SelaraskanNomor dua-duanya membacanya sebagai MATI. Siapa pun yang kelak
 * membaca kolom ini harus memutuskan secara sadar apa arti null baginya.
 *
 * Aditif murni: belum ada yang menulis maupun membaca kolom ini. Sengaja hanya
 * addColumn + index, tanpa MODIFY COLUMN atau SQL mentah, supaya tetap jalan di
 * SQLite in-memory yang dipakai suite tes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_devices', function (Blueprint $table) {
            $table->string('status_gerbang', 32)->nullable()->after('status');
            $table->timestamp('status_gerbang_at')->nullable()->after('status_gerbang');
            $table->index('status_gerbang');
        });
    }

    public function down(): void
    {
        Schema::table('wa_devices', function (Blueprint $table) {
            $table->dropIndex(['status_gerbang']);
            $table->dropColumn(['status_gerbang', 'status_gerbang_at']);
        });
    }
};
