<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pesan', function (Blueprint $table) {
            $table->id();
            $table->foreignId('percakapan_id')->constrained('percakapan')->cascadeOnDelete();

            $table->string('arah', 8); // masuk | keluar
            $table->text('isi');
            $table->string('tipe', 20)->default('text');

            // Dari mana pesan keluar ini berasal: kampanye, balasan otomatis,
            // atau diketik manual dari inbox. Penting untuk menjelaskan riwayat.
            $table->string('sumber', 20)->default('manual'); // kampanye|otomatis|manual|masuk
            $table->foreignId('kampanye_id')->nullable()->constrained('kampanye')->nullOnDelete();

            $table->timestamp('pada')->useCurrent();
            $table->timestamps();

            $table->index(['percakapan_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pesan');
    }
};
