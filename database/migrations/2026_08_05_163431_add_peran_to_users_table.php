<?php

use App\Enums\Peran;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Default AGEN (paling terbatas) supaya baris yang lahir lewat
            // jalur tak terduga tidak diam-diam berkuasa penuh.
            $table->string('peran', 20)->default(Peran::AGEN->value)->after('email');
        });

        // Akun yang SUDAH ADA selama ini memang berkuasa penuh — sebelum kolom
        // ini ada, setiap akun yang bisa login bisa membuka semua menu.
        // Menurunkannya jadi Agen di sini akan mengunci pemiliknya keluar dari
        // sistemnya sendiri.
        DB::table('users')->update(['peran' => Peran::PEMILIK->value]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('peran');
        });
    }
};
