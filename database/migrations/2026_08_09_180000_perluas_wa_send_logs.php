<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `wa_send_logs` menyimpan APA yang dikirim, bukan cuma ke mana dan berhasil/tidak.
 *
 * KENAPA INI PRASYARAT CUTOVER, BUKAN FITUR
 *
 * Hari ini ada dua pencatat pengiriman yang berjalan bersamaan:
 *   wa_send_logs        (aplikasi) — device, tujuan, status, pesan_error
 *   message_histories   (MPWA)     — type, message, payload, send_by, status
 *
 * Begitu `WA_GERBANG_LANGSUNG=true`, MpwaClient menembak `/backend-*` langsung
 * dan PHP MPWA keluar dari alur — `message_histories` berhenti bertambah dan
 * TIDAK ADA penggantinya. Yang hilang bukan kolom kosong: 339 baris di
 * produksi, dan **210 di antaranya berstatus gagal (62%)**.
 *
 * Tanpa kolom di bawah, sesudah cutover pertanyaan "kenapa 62% gagal" menjadi
 * tidak terjawab — `pesan_error` memang ada, tapi tidak ada cara tahu pesan
 * APA yang sedang dikirim saat gagal.
 *
 * KENAPA `isi` PERLU DISIMPAN, PADAHAL PESANNYA SUDAH ADA DI `kampanye`
 *
 * Karena yang tersimpan di `kampanye.pesan` adalah CETAKANNYA, bukan hasilnya.
 * `PenyusunPesan` mengurai spintax `{a|b|c}` dan penanda `{nama}`/`{nomor}`
 * pada saat kirim, jadi setiap penerima menerima teks yang berbeda — dan teks
 * yang benar-benar terkirim itu hari ini tidak tercatat di mana pun.
 *
 * Untuk balasan Inbox teksnya memang ada di tabel `pesan`, tapi menyimpannya di
 * sini juga membuat satu tabel bisa menjawab "apa yang dikirim nomor ini hari
 * ini" tanpa menggabung tiga tabel dengan aturan berbeda.
 *
 * KOLOM
 *   isi   — teks yang BENAR-BENAR terkirim (nullable: kiriman lama tidak punya)
 *   tipe  — 'teks' hari ini. Disiapkan untuk keputusan #5 (10 tipe pesan);
 *           tanpa kolom ini, kuota dan riwayat tidak bisa membedakan jenis.
 *   asal  — 'kampanye' | 'inbox' | 'api'. Padanan `send_by` milik MPWA, dan
 *           satu-satunya cara memisahkan pengiriman otomatis dari yang manual.
 *
 * Aditif murni, hanya addColumn — tetap jalan di SQLite in-memory milik tes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_send_logs', function (Blueprint $table) {
            $table->text('isi')->nullable()->after('tujuan');
            $table->string('tipe', 16)->default('teks')->after('isi');
            $table->string('asal', 16)->default('kampanye')->after('tipe');
            $table->index(['asal', 'dikirim_at']);
        });
    }

    public function down(): void
    {
        Schema::table('wa_send_logs', function (Blueprint $table) {
            $table->dropIndex(['asal', 'dikirim_at']);
            $table->dropColumn(['isi', 'tipe', 'asal']);
        });
    }
};
