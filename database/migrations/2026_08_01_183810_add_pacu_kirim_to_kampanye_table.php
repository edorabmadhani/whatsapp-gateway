<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('kampanye', function (Blueprint $table) {
            // Waktu paling awal pesan berikutnya boleh dikirim. Diisi ulang tiap
            // kirim dengan jeda acak. Menyimpannya di database — bukan menahan
            // proses dengan sleep() — membuat pacuan tetap benar meski server
            // di-restart atau penjadwalnya terlambat.
            $table->timestamp('kirim_berikutnya_pada')->nullable()->after('mulai_pada');

            // Circuit breaker: gagal beruntun tanpa satu pun sukses.
            $table->unsignedSmallInteger('gagal_beruntun')->default(0)->after('status');
            $table->string('alasan_jeda')->nullable()->after('gagal_beruntun');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('kampanye', function (Blueprint $table) {
            $table->dropColumn(['kirim_berikutnya_pada', 'gagal_beruntun', 'alasan_jeda']);
        });
    }
};
