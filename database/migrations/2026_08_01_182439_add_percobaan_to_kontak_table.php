<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Berapa kali nomor ini sudah dicoba dicek ke WhatsApp tanpa hasil pasti.
 *
 * Tanpa penghitung ini, satu nomor yang selalu gagal dipastikan (gerbang
 * timeout, jaringan putus) membuat job validasi mengantre dirinya sendiri
 * selamanya — memanggil gerbang tiap 5 detik tanpa pernah selesai.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('kontak', function (Blueprint $table) {
            $table->unsignedTinyInteger('percobaan')->default(0)->after('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('kontak', function (Blueprint $table) {
            $table->dropColumn('percobaan');
        });
    }
};
