<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Riwayat Inbox ikut menyimpan URL media yang dikirim.
 *
 * `pesan.tipe` sudah ada sejak awal (bakunya 'text') tapi selama ini tidak
 * pernah diisi apa pun selain baku itu. Begitu balasan Inbox bisa berupa
 * gambar atau dokumen, tipe saja tidak cukup: thread menampilkan `isi`, dan
 * untuk kiriman gambar `isi` cuma berisi caption — kalau captionnya kosong,
 * gelembungnya kosong dan tidak ada jejak bahwa sesuatu pernah terkirim.
 *
 * Yang disimpan hanya URL-nya, bukan salinan berkas: berkasnya sudah ada di
 * `media_pesan` beserta pemilik dan ukurannya. Kolom ini semata supaya thread
 * bisa menampilkan kembali apa yang dilihat penerima.
 *
 * Nullable, dan tidak ada satu pun baris lama yang perlu diisi ulang — pesan
 * teks memang tidak punya media.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pesan', function (Blueprint $table) {
            $table->text('media_url')->nullable()->after('tipe');
        });
    }

    public function down(): void
    {
        Schema::table('pesan', function (Blueprint $table) {
            $table->dropColumn('media_url');
        });
    }
};
