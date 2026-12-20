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
        Schema::create('wa_devices', function (Blueprint $table) {
            $table->id();

            // `nama` = token device di MPWA. Semua endpoint gerbang memakai nilai ini
            // sebagai `sender`/`device`, jadi harus unik dan JANGAN diubah setelah
            // nomor ditautkan — mengubahnya memutus sesi WhatsApp-nya.
            $table->string('nama')->unique();
            $table->string('label')->nullable();
            $table->string('nomor')->nullable();

            $table->string('status', 32)->default('pending'); // pending|connected|disconnected|banned
            $table->boolean('aktif')->default(true);

            // Kuota harian manual. 0 = tanpa batas. Diabaikan selama warmup menyala.
            $table->unsignedInteger('kuota_harian')->default(0);
            $table->date('warmup_mulai')->nullable();

            $table->timestamp('terakhir_kirim_at')->nullable();
            $table->timestamp('terakhir_terhubung_at')->nullable();

            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('aktif');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('wa_devices');
    }
};
