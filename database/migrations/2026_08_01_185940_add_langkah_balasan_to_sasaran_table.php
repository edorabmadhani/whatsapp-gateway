<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sasaran', function (Blueprint $table) {
            // Sudah berapa kali orang ini membalas — sekaligus penunjuk balasan
            // otomatis mana yang harus dikirim berikutnya. Disimpan per sasaran
            // supaya tiap orang berjalan di langkahnya masing-masing.
            $table->unsignedTinyInteger('langkah_balasan')->default(0)->after('percobaan');
            $table->timestamp('balasan_terakhir_pada')->nullable()->after('langkah_balasan');
        });
    }

    public function down(): void
    {
        Schema::table('sasaran', function (Blueprint $table) {
            $table->dropColumn(['langkah_balasan', 'balasan_terakhir_pada']);
        });
    }
};
