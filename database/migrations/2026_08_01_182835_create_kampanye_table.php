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
        Schema::create('kampanye', function (Blueprint $table) {
            $table->id();
            $table->string('nama');

            // Daftar sumbernya dicatat untuk telusur, tapi sasarannya di-SNAPSHOT
            // saat kampanye dibuat (lihat tabel `sasaran`). Kalau daftar kontak
            // berubah di tengah jalan, kampanye yang sedang berjalan tidak ikut
            // berubah — kalau tidak, tak ada yang bisa menjelaskan siapa saja
            // yang sebenarnya sudah dikirimi pesan.
            $table->foreignId('daftar_kontak_id')->nullable()->constrained('daftar_kontak')->nullOnDelete();

            $table->text('pesan');
            $table->string('footer')->nullable();

            // Jam kerja. Blast tengah malam adalah cara tercepat dilaporkan spam.
            $table->string('jam_mulai', 5)->default('09:00');
            $table->string('jam_selesai', 5)->default('17:00');

            // Jeda acak antar pesan. Interval tetap membuat pola pengiriman
            // terlihat seperti mesin.
            $table->unsignedInteger('jeda_min')->default(45);
            $table->unsignedInteger('jeda_maks')->default(120);

            // Batas kampanye ini sendiri, DI ATAS kuota tiap nomor. 0 = tanpa batas.
            $table->unsignedInteger('kuota_harian')->default(0);

            $table->timestamp('mulai_pada')->nullable();

            $table->string('status', 16)->default('draft'); // draft|berjalan|jeda|selesai|gagal
            $table->timestamp('selesai_pada')->nullable();

            $table->foreignId('dibuat_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('status');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('kampanye');
    }
};
