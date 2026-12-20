<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kolam nomor pengirim untuk satu kampanye.
 *
 * Inilah inti sistem multi-akun: satu kampanye memakai BEBERAPA nomor, dan
 * pengirim dipilih bergiliran berdasarkan siapa yang paling sedikit mengirim
 * hari ini. Nomor yang putus otomatis terlewat.
 *
 * Kalau kosong, kampanye memakai semua nomor aktif yang tersambung.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('kampanye_wa_device', function (Blueprint $table) {
            $table->foreignId('kampanye_id')->constrained('kampanye')->cascadeOnDelete();
            $table->foreignId('wa_device_id')->constrained('wa_devices')->cascadeOnDelete();
            $table->unique(['kampanye_id', 'wa_device_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('kampanye_wa_device');
    }
};
