<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('daftar_kontak', function (Blueprint $table) {
            $table->id();
            $table->string('nama');

            // BERKAS ASLI SELALU DISIMPAN. Hasil parsing bisa salah — kolom yang
            // keliru, format nomor tak terduga, baris kepala yang beda. Selama
            // berkas mentahnya ada, impor bisa diulang tanpa minta ulang ke
            // pemilik data. Disimpan di disk privat, tidak bisa diakses publik.
            $table->string('berkas_nama_asli');
            $table->string('berkas_path');
            $table->unsignedBigInteger('berkas_ukuran');
            $table->string('berkas_mime', 100)->nullable();
            $table->char('berkas_hash', 64)->nullable(); // sha256, untuk deteksi unggahan kembar

            $table->unsignedInteger('jumlah_baris')->default(0);      // baris terbaca di berkas
            $table->unsignedInteger('jumlah_kontak')->default(0);     // masuk ke tabel kontak
            $table->unsignedInteger('jumlah_duplikat')->default(0);   // dibuang karena kembar
            $table->unsignedInteger('jumlah_ditolak')->default(0);    // format nomor tidak sah

            $table->string('status_validasi', 20)->default('belum'); // belum|berjalan|selesai
            $table->timestamp('divalidasi_at')->nullable();

            $table->foreignId('diunggah_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('status_validasi');
            $table->index('berkas_hash');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('daftar_kontak');
    }
};
