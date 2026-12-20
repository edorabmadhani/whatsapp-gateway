<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sasaran kampanye — SALINAN kontak pada saat kampanye dibuat.
 *
 * Nomor dan nama disalin, bukan sekadar direferensikan, supaya riwayat
 * pengiriman tetap bisa dijelaskan meski kontaknya kemudian diubah atau
 * daftarnya dihapus.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('sasaran', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kampanye_id')->constrained('kampanye')->cascadeOnDelete();
            $table->foreignId('kontak_id')->nullable()->constrained('kontak')->nullOnDelete();

            $table->string('nama')->nullable();
            $table->string('nomor', 20);

            // menunggu | terkirim | gagal | dilewati
            $table->string('status', 16)->default('menunggu');
            $table->foreignId('wa_device_id')->nullable()->constrained('wa_devices')->nullOnDelete();
            $table->text('pesan_terkirim')->nullable(); // hasil akhir setelah spintax & {nama}
            $table->string('alasan')->nullable();
            $table->unsignedTinyInteger('percobaan')->default(0);
            $table->timestamp('dikirim_pada')->nullable();

            $table->timestamps();

            $table->unique(['kampanye_id', 'nomor']);
            $table->index(['kampanye_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sasaran');
    }
};
