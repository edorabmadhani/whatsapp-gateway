<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_devices', function (Blueprint $table) {
            // Nullable karena nomor yang sudah ada sebelum kolom ini tidak punya
            // pemilik, dan menebak-nebak pemiliknya lebih berbahaya daripada
            // membiarkannya kosong. Nomor tanpa pemilik hanya terlihat oleh
            // peran yang boleh melihat SEMUA nomor (Pemilik & Admin).
            //
            // nullOnDelete: menghapus akun tidak boleh ikut menghapus nomor
            // WhatsApp-nya — sesi di gerbang tetap hidup dan kampanye lain bisa
            // sedang memakainya.
            $table->foreignId('dibuat_oleh')->nullable()->after('meta')
                ->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('wa_devices', function (Blueprint $table) {
            $table->dropForeign(['dibuat_oleh']);
            $table->dropColumn('dibuat_oleh');
        });
    }
};
