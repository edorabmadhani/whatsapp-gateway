<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kolom operasional gerbang pindah ke `wa_devices` — DANWA jadi satu tabel nomor.
 *
 * Inilah yang membuat `gateway/` benar-benar bisa jalan. Sebelum ini, ketujuh
 * query Node menunjuk tabel `devices` yang TIDAK ADA di database aplikasi, jadi
 * gerbang yang sudah diserap ke repo ini adalah kode mati.
 *
 * YANG DIBAWA — hanya yang benar-benar dibaca kode gerbang:
 *   webhook*        : URL webhook + 4 saklar perilakunya
 *   reply_when      : kapan bot bawaan boleh menjawab (Group/Personal/All)
 *   set_available   : kehadiran online device
 *   reject_call     : tolak panggilan masuk
 *   reject_message  : pesan balasan saat panggilan ditolak
 *   delay           : jeda bawaan gerbang
 *   can_read_message: tandai pesan terbaca
 *   message_sent    : penghitung kiriman milik gerbang (36/37 baris terisi di
 *                     produksi, maks 51 — BUKAN kolom mati, jangan dibuang)
 *
 * YANG SENGAJA TIDAK DIBAWA — seluruh kolom bot AI: chatgpt_api, gemini_api,
 * claude_api, dalle_api, groq_api, deepseek_api, bexa_* (14 kolom),
 * system_instructions, llm_models, typebot, bot_typing.
 *
 * Alasannya bukan selera:
 *   1. Semuanya 0/37 terisi di produksi — fitur bot AI bawaan MPWA tidak dipakai.
 *   2. Sebagian adalah KUNCI API. Kolom yang tidak ada tidak bisa bocor; `$hidden`
 *      adalah pertahanan yang bisa dilupakan orang berikutnya.
 *   3. Kode gerbang AMAN tanpa kolom itu. Penjaganya di
 *      server/controllers/incomingMessage.js berbunyi
 *      `typebot == 1 && (bexa_api_key != null || chatgpt_api != null || ...)`,
 *      dan `undefined != null` bernilai FALSE di JavaScript — jadi seluruh
 *      cabang bot AI dilewati, persis seperti perilakunya sekarang di produksi
 *      (di mana kolom-kolom itu memang semuanya null).
 *
 * Kalau kelak bot AI dihidupkan, tempatnya tabel terpisah dengan controllernya
 * sendiri — jangan pernah di baris yang sama dengan nomor pengirim, yang ikut
 * terserialisasi ke halaman yang boleh dibuka peran Operator.
 *
 * `user_id` juga TIDAK dibawa: DANWA satu pemilik (keputusan user), dan satu-
 * satunya pembacanya di gerbang mengalir ke tabel `chat_sessions` yang memang
 * dipensiunkan.
 *
 * Aditif murni, hanya addColumn — tetap jalan di SQLite in-memory milik suite tes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_devices', function (Blueprint $table) {
            $table->string('webhook')->nullable()->after('status_gerbang_at');
            $table->boolean('webhook_read')->default(false)->after('webhook');
            $table->boolean('webhook_reject_call')->default(false)->after('webhook_read');
            $table->boolean('webhook_typing')->default(false)->after('webhook_reject_call');
            $table->boolean('webhook_full')->default(false)->after('webhook_typing');

            $table->string('reply_when', 16)->default('Personal')->after('webhook_full');
            $table->boolean('set_available')->default(false)->after('reply_when');
            $table->boolean('reject_call')->default(false)->after('set_available');
            $table->text('reject_message')->nullable()->after('reject_call');
            $table->boolean('can_read_message')->default(false)->after('reject_message');
            $table->integer('delay')->default(0)->after('can_read_message');

            $table->unsignedBigInteger('message_sent')->default(0)->after('delay');
        });
    }

    public function down(): void
    {
        Schema::table('wa_devices', function (Blueprint $table) {
            $table->dropColumn([
                'webhook', 'webhook_read', 'webhook_reject_call', 'webhook_typing',
                'webhook_full', 'reply_when', 'set_available', 'reject_call',
                'reject_message', 'can_read_message', 'delay', 'message_sent',
            ]);
        });
    }
};
