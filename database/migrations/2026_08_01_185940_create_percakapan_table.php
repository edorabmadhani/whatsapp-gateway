<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Satu percakapan = satu nomor lawan bicara pada satu device.
 *
 * Berbeda dengan inbox Telegram yang bisa menarik riwayat kapan saja, WhatsApp
 * lewat MPWA hanya mengirim pesan masuk sekali lewat webhook. Kalau tidak
 * disimpan di sini, percakapannya hilang selamanya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('percakapan', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wa_device_id')->constrained('wa_devices')->cascadeOnDelete();
            $table->string('nomor', 20);
            $table->string('nama')->nullable();

            $table->text('cuplikan_terakhir')->nullable();
            $table->timestamp('pesan_terakhir_pada')->nullable();
            $table->unsignedInteger('belum_dibaca')->default(0);

            // Kampanye yang memulai percakapan ini, kalau ada. Dipakai corong
            // balasan otomatis untuk tahu skrip mana yang berlaku.
            $table->foreignId('kampanye_id')->nullable()->constrained('kampanye')->nullOnDelete();

            $table->timestamps();

            $table->unique(['wa_device_id', 'nomor']);
            $table->index('pesan_terakhir_pada');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('percakapan');
    }
};
