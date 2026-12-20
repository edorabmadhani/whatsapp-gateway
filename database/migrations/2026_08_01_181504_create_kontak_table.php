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
        Schema::create('kontak', function (Blueprint $table) {
            $table->id();
            $table->foreignId('daftar_kontak_id')->constrained('daftar_kontak')->cascadeOnDelete();

            $table->string('nama')->nullable();
            $table->string('nomor', 20);        // hasil normalisasi: 628xxxxxxxxx
            $table->string('nomor_asli', 40);   // apa adanya dari berkas, untuk telusur balik

            // baru        = belum dicek ke WhatsApp
            // valid       = terdaftar di WhatsApp
            // tidak_valid = dicek, tidak terdaftar
            // ditolak     = format nomornya sudah salah sejak awal, tak perlu dicek
            $table->string('status', 16)->default('baru');
            $table->string('catatan')->nullable();
            $table->timestamp('dicek_at')->nullable();

            $table->timestamps();

            // Satu nomor cukup sekali per daftar. Duplikat dibuang saat impor,
            // tapi indeks ini yang benar-benar menjamin.
            $table->unique(['daftar_kontak_id', 'nomor']);
            $table->index(['daftar_kontak_id', 'status']);
            $table->index('nomor');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('kontak');
    }
};
