<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sasaran', function (Blueprint $table) {
            // Kapan sasaran ini SUDAH dititipkan ke antrean (dengan penundaan),
            // bukan kapan ia terkirim.
            //
            // Diperlukan sejak satu tik menjadwalkan banyak pesan sekaligus:
            // pesan yang dijadwalkan 40 detik lagi masih berstatus "menunggu"
            // ketika tik BERIKUTNYA berjalan semenit kemudian. Tanpa penanda
            // ini, tik itu akan menjadwalkannya lagi — orang yang sama menerima
            // pesan yang sama berkali-kali.
            $table->timestamp('dijadwalkan_pada')->nullable()->after('status');

            $table->index(['kampanye_id', 'status', 'dijadwalkan_pada'], 'sasaran_antrean_index');
        });
    }

    public function down(): void
    {
        Schema::table('sasaran', function (Blueprint $table) {
            $table->dropIndex('sasaran_antrean_index');
            $table->dropColumn('dijadwalkan_pada');
        });
    }
};
