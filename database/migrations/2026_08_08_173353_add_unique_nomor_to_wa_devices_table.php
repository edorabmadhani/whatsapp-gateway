<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jaring pengaman terakhir: satu akun WhatsApp = satu nomor pengirim.
 *
 * Penjagaan di DeviceController::profil() berupa "cek dulu, baru tulis", dan
 * pola itu tidak kebal balapan: dua penautan yang selesai hampir bersamaan
 * bisa sama-sama lolos pemeriksaan lalu sama-sama menulis. Yang menutup celah
 * itu hanya database.
 *
 * NULL sengaja dibiarkan berulang — MySQL mengizinkan banyak NULL pada indeks
 * unik, dan device yang belum tertaut memang belum punya identitas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_devices', function (Blueprint $table) {
            $table->unique('nomor', 'wa_devices_nomor_unique');
        });
    }

    public function down(): void
    {
        Schema::table('wa_devices', function (Blueprint $table) {
            $table->dropUnique('wa_devices_nomor_unique');
        });
    }
};
