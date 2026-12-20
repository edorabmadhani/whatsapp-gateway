<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Log moderasi grup: salinan terstruktur dari storage/moderation-log.jsonl.
 *
 * Berkas jsonl tetap sumber aslinya (ditulis gateway); tabel ini hanya
 * cermin yang bisa disaring/dihitung untuk halaman Moderasi. `hash` adalah
 * sha256 baris jsonl mentah — kunci idempotensi importer, jadi baris yang
 * sama tidak pernah masuk dua kali walau importer jalan berulang.
 *
 * Cuplikan disimpan SUDAH TERSENSOR (nomor telepon & kata pemicu disamarkan
 * sebagian saat impor) supaya isi spam utuh tidak ikut tersebar ke panel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_moderasi', function (Blueprint $table) {
            $table->id();
            $table->char('hash', 64)->unique();
            $table->timestamp('waktu');
            $table->string('grup_jid', 64);
            $table->string('grup_nama')->nullable();
            $table->string('pengirim', 64)->nullable();
            $table->string('pengirim_nama')->nullable();
            $table->string('kategori', 32);
            $table->string('tindakan', 32);
            $table->string('pemicu')->nullable();
            $table->string('cuplikan', 500)->nullable();
            $table->string('sumber', 32)->nullable();
            // Satu-satunya tulis P0: tandai false-positive + audit sederhana.
            $table->boolean('false_positive')->default(false);
            $table->string('ditandai_oleh')->nullable();
            $table->timestamp('ditandai_pada')->nullable();
            $table->timestamps();

            $table->index(['waktu']);
            $table->index(['kategori', 'waktu']);
            $table->index(['grup_jid', 'waktu']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('log_moderasi');
    }
};
