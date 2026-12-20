<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SUMBER KEBENARAN kuota harian. Penghitung di tabel `wa_devices` sengaja TIDAK
 * dipakai untuk keputusan throttle — kolom semacam itu meleset kalau proses mati
 * di tengah jalan atau tanggal bergeser. Menghitung dari log selalu akurat.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('wa_send_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('wa_device_id')->constrained('wa_devices')->cascadeOnDelete();
            $table->string('tujuan', 32);
            $table->string('status', 16)->default('sent'); // sent|failed|invalid_number|banned
            $table->text('pesan_error')->nullable();
            $table->timestamp('dikirim_at')->useCurrent();
            $table->timestamps();

            $table->index('tujuan');
            $table->index(['wa_device_id', 'dikirim_at']);
            $table->index(['status', 'dikirim_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('wa_send_logs');
    }
};
