<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gelombang P1a UI DANWA (2026-12-11):
 *  - audit_panel       : jejak semua tulis konfigurasi panel (tersensor).
 *  - keputusan_belajar : keputusan Tier B (setujui/tolak/tunda) — dibaca
 *                        panel DAN moderasi-belajar.py supaya kandidat yang
 *                        sudah ditolak tidak diusulkan ulang cron.
 *  - tandai_balasan    : tanda "jawaban buruk" pada balasan Richard.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_panel', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('nama_user')->nullable();
            $table->string('aksi', 64);
            $table->string('objek')->nullable();
            $table->json('detail_json')->nullable();
            $table->string('ip', 64)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['aksi', 'created_at']);
        });

        Schema::create('keputusan_belajar', function (Blueprint $table) {
            $table->id();
            $table->string('jenis', 16); // domain|frasa
            $table->string('nilai', 191);
            $table->string('keputusan', 16); // setujui|tolak|tunda
            $table->string('oleh')->nullable();
            $table->timestamp('tunda_sampai')->nullable();
            $table->timestamps();
            $table->unique(['jenis', 'nilai']);
        });

        Schema::create('tandai_balasan', function (Blueprint $table) {
            $table->id();
            $table->string('kunci', 191)->unique(); // db-<pesan.id> | ev-<wa_id>
            $table->string('grup_jid', 64)->nullable();
            $table->string('cuplikan', 500)->nullable();
            $table->string('catatan')->nullable();
            $table->string('oleh')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tandai_balasan');
        Schema::dropIfExists('keputusan_belajar');
        Schema::dropIfExists('audit_panel');
    }
};
