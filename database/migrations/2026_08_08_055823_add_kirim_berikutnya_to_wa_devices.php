<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_devices', function (Blueprint $table) {
            // Kapan nomor INI boleh mengirim lagi.
            //
            // Sebelumnya jeda disimpan per KAMPANYE, jadi seluruh nomor antre
            // bergiliran di satu jalur: dengan 10 nomor dan jeda 45 detik, tiap
            // nomor cuma kebagian sekali per 7,5 menit. Menambah nomor sama
            // sekali tidak menambah kecepatan.
            //
            // Ditaruh di NOMOR, bukan di pivot kampanye-nomor, karena yang
            // menentukan aman-tidaknya adalah laju nomor itu sendiri. Kalau
            // per-kampanye, dua kampanye yang memakai nomor sama bisa
            // menjadwalkannya di detik yang sama dan jedanya bocor.
            $table->timestamp('kirim_berikutnya_pada')->nullable()->after('terakhir_kirim_at');
        });
    }

    public function down(): void
    {
        Schema::table('wa_devices', function (Blueprint $table) {
            $table->dropColumn('kirim_berikutnya_pada');
        });
    }
};
