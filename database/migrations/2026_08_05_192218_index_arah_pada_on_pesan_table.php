<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pesan', function (Blueprint $table) {
            // Endpoint lonceng menanyakan "kapan pesan MASUK terbaru?" tiap 10
            // detik, untuk SETIAP tab yang terbuka. Tanpa indeks ini, tiap
            // pertanyaan itu memindai seluruh tabel pesan — dan tabel itulah
            // yang tumbuh paling cepat di sistem ini.
            $table->index(['arah', 'pada'], 'pesan_arah_pada_index');
        });
    }

    public function down(): void
    {
        Schema::table('pesan', function (Blueprint $table) {
            $table->dropIndex('pesan_arah_pada_index');
        });
    }
};
