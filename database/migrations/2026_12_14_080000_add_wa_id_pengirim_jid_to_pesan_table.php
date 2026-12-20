<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Simpan ID pesan WhatsApp + JID pengirim di baris `pesan`.
 *
 * Perintah pemilik 2026-12-14 ("hapus semua chat orang ini, setelah itu
 * kick") mentok karena DANWA hanya menyimpan isi teks: hapus-untuk-semua
 * butuh key pesan (id + participant + remoteJid), dan key itu dulu dibuang
 * di webhook. Kolom ini menyimpan dua bagian key yang belum bisa diturunkan
 * dari data lain (remoteJid grup = percakapan.nomor + '@g.us').
 *
 * Nullable: baris lama tidak punya key dan memang tidak bisa dihapus lagi.
 * Dijaga hasColumn karena di VM kolomnya dipasang duluan lewat ALTER supaya
 * tidak perlu menunggu restart stack penuh.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pesan', function (Blueprint $table) {
            if (! Schema::hasColumn('pesan', 'wa_id')) {
                $table->string('wa_id', 64)->nullable()->after('media_url')->index();
            }
            if (! Schema::hasColumn('pesan', 'pengirim_jid')) {
                $table->string('pengirim_jid', 64)->nullable()->after('wa_id')->index();
            }
        });
    }

    public function down(): void
    {
        Schema::table('pesan', function (Blueprint $table) {
            $table->dropColumn(['wa_id', 'pengirim_jid']);
        });
    }
};
