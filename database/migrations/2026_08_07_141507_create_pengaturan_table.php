<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Pengaturan yang boleh diubah pengguna dari antarmuka, terpisah dari
        // config/whatsapp.php yang hanya bisa diubah lewat berkas di server.
        // Nilai di sini MENIMPA nilai config; kalau kuncinya belum pernah
        // disimpan, yang berlaku tetap nilai config — jadi perilaku lama tidak
        // berubah sampai ada yang benar-benar menyetelnya.
        Schema::create('pengaturan', function (Blueprint $table) {
            $table->string('kunci', 100)->primary();
            $table->text('nilai')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pengaturan');
    }
};
