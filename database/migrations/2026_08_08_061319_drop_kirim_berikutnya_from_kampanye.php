<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kampanye', function (Blueprint $table) {
            // Jeda antar pesan sekarang disimpan PER NOMOR
            // (`wa_devices.kirim_berikutnya_pada`) supaya semua nomor bisa
            // berjalan berbarengan. Kolom ini tidak dibaca siapa pun lagi —
            // hanya sempat ditulis ulang saat kampanye dijalankan.
            //
            // Dibuang, bukan dibiarkan: keadaan mati yang masih tersimpan itu
            // menyesatkan pembaca berikutnya, yang akan menyangka jeda masih
            // ditegakkan di tingkat kampanye.
            $table->dropColumn('kirim_berikutnya_pada');
        });
    }

    public function down(): void
    {
        Schema::table('kampanye', function (Blueprint $table) {
            $table->timestamp('kirim_berikutnya_pada')->nullable()->after('mulai_pada');
        });
    }
};
