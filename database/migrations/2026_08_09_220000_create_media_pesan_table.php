<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jejak unggahan media pesan.
 *
 * Berkasnya sendiri mendarat di `storage/app/public/media/...` dengan nama acak
 * 40 karakter — sengaja tidak bisa ditebak, karena gerbang menuntut URL yang
 * bisa dibaca tanpa sesi login. Harga dari keputusan itu: begitu berkas ada di
 * sana, tidak ada apa pun di berkasnya yang menyebut siapa pemiliknya.
 *
 * Tabel ini yang menjawabnya. Bukan untuk pengiriman (gerbang cuma butuh URL),
 * melainkan untuk dua hal yang baru terasa perlu belakangan: audit ("siapa yang
 * menaruh berkas ini di folder publik?") dan pembersihan berkala ("mana yang
 * sudah lewat 90 hari?").
 *
 * `deleted_at` ada supaya menghapus catatan tidak otomatis berarti berkasnya
 * ikut hilang — penghapusan berkas publik tidak bisa dibatalkan, dan pesan yang
 * sudah terkirim masih menunjuk URL yang sama.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_pesan', function (Blueprint $table) {
            $table->id();
            $table->string('kategori', 16);
            $table->string('path', 255);
            // `text`, bukan string: URL-nya ikut APP_URL yang bisa panjang, dan
            // batas 255 pernah menjadi sumber pemotongan diam-diam di tempat lain.
            $table->text('url');
            $table->string('nama_asli', 190);
            $table->string('mime', 120);
            $table->unsignedBigInteger('ukuran');
            $table->foreignId('diunggah_oleh')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            // Dua pertanyaan yang akan ditanyakan: "unggahan terbaru kategori
            // ini" (pemilih media) dan "apa saja yang lawas" (pembersihan).
            $table->index(['kategori', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_pesan');
    }
};
