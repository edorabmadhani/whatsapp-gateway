<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kampanye bisa mengirim pesan selain teks.
 *
 * KENAPA KOLOM `pesan` TIDAK DIUBAH
 *
 * `kampanye.pesan` tetap menyimpan TEKS, persis seperti sebelumnya, dan tetap
 * jadi satu-satunya yang dibaca untuk kampanye teks. Alasannya bukan malas:
 * seluruh mesin kirim membaca kolom itu (KirimSatuPesanJob → PenyusunPesan),
 * begitu juga pratinjau spintax dan penghitung variasi. Mengubah bentuknya jadi
 * JSON akan memaksa semua itu berubah serentak, dan kampanye lama yang sedang
 * BERJALAN membaca kolom yang artinya berubah di tengah jalan.
 *
 * Jadi dua kolom baru ditambahkan di sampingnya:
 *
 *   jenis_pesan  — 'teks' | 'media' | 'stiker' | 'lokasi' | 'vcard' |
 *                  'polling' | 'tombol' | 'daftar'. Bakunya 'teks', sehingga
 *                  seluruh baris lama terbaca persis seperti sekarang.
 *   pesan_media  — muatan khusus jenisnya (URL media, koordinat, pilihan
 *                  polling, dst). NULL untuk jenis 'teks'.
 *
 * Untuk jenis non-teks, `pesan` diisi teks yang menyertainya — caption gambar,
 * badan pesan tombol — atau ringkasan sekali baca bila jenis itu memang tidak
 * punya teks (lokasi, vcard). Dengan begitu `wa_send_logs.isi` dan cuplikan
 * Inbox tetap punya sesuatu yang bisa dibaca manusia, bukan tanda hubung.
 *
 * PERINGATAN UNTUK YANG MEMASANG MESIN KIRIMNYA
 *
 * Selama KirimSatuPesanJob belum membaca `jenis_pesan`, kampanye berjenis
 * apa pun akan terkirim sebagai TEKS BIASA berisi ringkasan itu — ke seluruh
 * daftar sasaran. Karena itu antarmuka kampanye hanya menawarkan jenis yang
 * DIAKUI server lewat prop `jenisDidukung`; jangan mengirim daftar jenis lain
 * ke sana sebelum jobnya benar-benar bisa mengirimnya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kampanye', function (Blueprint $table) {
            $table->string('jenis_pesan', 16)->default('teks')->after('pesan');
            $table->json('pesan_media')->nullable()->after('jenis_pesan');
        });
    }

    public function down(): void
    {
        Schema::table('kampanye', function (Blueprint $table) {
            $table->dropColumn(['jenis_pesan', 'pesan_media']);
        });
    }
};
