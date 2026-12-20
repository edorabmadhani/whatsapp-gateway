<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Skrip balasan otomatis bertingkat untuk satu kampanye.
 *
 * `urutan` = balasan ke berapa dari lawan bicara yang memicunya:
 *   urutan 1 → dikirim saat dia MEMBALAS pesan kampanye
 *   urutan 2 → dikirim saat dia membalas lagi
 *   dan seterusnya
 *
 * Pemicunya jumlah balasan, BUKAN kata kunci — jadi tiap orang berjalan di
 * jalur yang sama tanpa perlu menebak isi balasannya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('balasan_otomatis', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kampanye_id')->constrained('kampanye')->cascadeOnDelete();
            $table->unsignedTinyInteger('urutan');
            $table->text('isi');
            $table->boolean('aktif')->default(true);
            $table->timestamps();

            $table->unique(['kampanye_id', 'urutan']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('balasan_otomatis');
    }
};
