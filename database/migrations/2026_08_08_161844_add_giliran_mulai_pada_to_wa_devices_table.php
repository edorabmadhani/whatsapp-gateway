<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penanda kapan GILIRAN nomor ini dimulai (mode kirim bergiliran).
 *
 * Tanpa kolom ini, "jatah giliran" terpaksa dihitung dari pemakaian HARIAN —
 * dan itu keliru dengan cara yang berbahaya karena diam: nomor yang sudah
 * memakai jatahnya sekali tidak pernah bisa kebagian giliran KEDUA di hari yang
 * sama. Dengan jatah 3 dan 5 nomor, seluruh kampanye berhenti sendiri setelah
 * 15 pesan dan menunggu ganti hari, tanpa pesan kesalahan apa pun.
 *
 * Diisi saat sebuah nomor mulai bertugas, dan dikosongkan lagi begitu
 * gilirannya habis — sehingga nomor itu boleh dipanggil lagi di putaran
 * berikutnya dengan hitungan yang bersih.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_devices', function (Blueprint $table) {
            $table->timestamp('giliran_mulai_pada')->nullable()->after('kirim_berikutnya_pada');
        });
    }

    public function down(): void
    {
        Schema::table('wa_devices', function (Blueprint $table) {
            $table->dropColumn('giliran_mulai_pada');
        });
    }
};
