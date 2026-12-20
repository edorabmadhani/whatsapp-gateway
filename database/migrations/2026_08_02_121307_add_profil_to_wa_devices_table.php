<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Identitas WhatsApp asli dari nomor yang tertaut.
 *
 * Kolom `nama` pada wa_devices adalah token device di gerbang (bebas dipilih
 * pengguna, mis. "Test-jalan"). Yang disimpan di sini adalah nomor dan nama
 * profil SEBENARNYA dari akun WhatsApp-nya — tanpa itu, tidak ada cara tahu
 * kartu mana milik nomor yang mana selain menebak dari namanya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_devices', function (Blueprint $table) {
            $table->string('nama_profil')->nullable()->after('nomor');
            $table->string('avatar', 1024)->nullable()->after('nama_profil');
        });
    }

    public function down(): void
    {
        Schema::table('wa_devices', function (Blueprint $table) {
            $table->dropColumn(['nama_profil', 'avatar']);
        });
    }
};
