<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Akun yang hanya masuk lewat Google tidak punya kata sandi.
 *
 * Tanpa ini, membuat akun tanpa sandi selalu gagal dengan pelanggaran NOT NULL
 * — termasuk lewat `php artisan wa:user` tanpa `--sandi`, yang sejak awal
 * memang dirancang untuk akun Google-saja tapi tak pernah benar-benar bisa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('password')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('password')->nullable(false)->change();
        });
    }
};
