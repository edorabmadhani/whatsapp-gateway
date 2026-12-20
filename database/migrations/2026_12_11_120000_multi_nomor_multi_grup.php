<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Arsitektur multi-nomor & multi-grup (perintah pemilik 2026-12-11,
 * spec: rencana-multi-nomor-danwa-2026-12-11.md Fase 0+1+2).
 *
 * Device menjadi dimensi kelas-satu: registry grup lintas nomor
 * (groups + device_groups), matriks kapabilitas per sel
 * (group_capabilities), config Richard per (device, grup), jadwal
 * laporan per device, roster selektif (group_members), capture
 * prospek metadata-saja (prospect_events).
 *
 * Non-destruktif: kolom baru nullable/default aman, backfill data lama
 * ke device WA-Asisten (id 1). Runtime membaca DB dengan fallback file
 * (dual-read) selama transisi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_devices', function (Blueprint $table) {
            if (! Schema::hasColumn('wa_devices', 'peran')) {
                // komunitas | prospek | pribadi
                $table->string('peran', 20)->default('komunitas');
            }
            if (! Schema::hasColumn('wa_devices', 'persona')) {
                $table->text('persona')->nullable();
            }
            if (! Schema::hasColumn('wa_devices', 'enabled')) {
                // Kill switch per nomor: mematikan OTOMASI device ini
                // (moderasi/Richard/laporan/sinkron/aksi panel), BUKAN
                // memutus socket WhatsApp-nya.
                $table->boolean('enabled')->default(true);
            }
            if (! Schema::hasColumn('wa_devices', 'batas_richard_per_jam')) {
                $table->unsignedInteger('batas_richard_per_jam')->default(15);
            }
        });

        if (! Schema::hasTable('groups')) {
            Schema::create('groups', function (Blueprint $table) {
                $table->id();
                $table->string('group_jid')->unique();
                $table->string('nama')->nullable();
                // own = grup milik komunitas; third_party_group = grup
                // pihak ketiga (prospek) — roster dilarang diekspor/
                // digabung ke basis komunitas.
                $table->string('source', 30)->default('third_party_group');
                // staging = belum diklasifikasikan pemilik; semua
                // kapabilitas OFF, read-only.
                $table->boolean('staging')->default(true);
                $table->unsignedInteger('jumlah_peserta')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('device_groups')) {
            Schema::create('device_groups', function (Blueprint $table) {
                $table->id();
                $table->foreignId('device_id')->constrained('wa_devices')->cascadeOnDelete();
                $table->string('group_jid');
                $table->boolean('is_admin')->default(false);
                $table->timestamp('joined_at')->nullable();
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamps();
                $table->unique(['device_id', 'group_jid']);
                $table->index('group_jid');
            });
        }

        if (! Schema::hasTable('group_capabilities')) {
            Schema::create('group_capabilities', function (Blueprint $table) {
                $table->id();
                $table->foreignId('device_id')->constrained('wa_devices')->cascadeOnDelete();
                $table->string('group_jid');
                // moderation | richard | report | member_sync | prospect_capture
                $table->string('capability', 30);
                $table->boolean('enabled')->default(false);
                $table->timestamps();
                $table->unique(['device_id', 'group_jid', 'capability']);
                $table->index(['group_jid', 'capability']);
            });
        }

        if (! Schema::hasTable('richard_config')) {
            Schema::create('richard_config', function (Blueprint $table) {
                $table->id();
                $table->foreignId('device_id')->constrained('wa_devices')->cascadeOnDelete();
                $table->string('group_jid');
                $table->boolean('aktif')->default(false);
                $table->text('persona')->nullable();
                $table->text('nada')->nullable();
                $table->timestamps();
                $table->unique(['device_id', 'group_jid']);
            });
        }

        if (! Schema::hasTable('jadwal_laporan')) {
            Schema::create('jadwal_laporan', function (Blueprint $table) {
                $table->id();
                $table->string('job_key')->unique();
                $table->foreignId('device_id')->nullable()->constrained('wa_devices')->nullOnDelete();
                $table->string('nama');
                $table->string('jadwal')->nullable();
                $table->string('tujuan')->nullable();
                $table->string('tujuan_jid')->nullable();
                $table->boolean('posting_otomatis')->default(false);
                $table->boolean('aktif')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('group_members')) {
            Schema::create('group_members', function (Blueprint $table) {
                $table->id();
                $table->foreignId('device_id')->constrained('wa_devices')->cascadeOnDelete();
                $table->string('group_jid');
                $table->string('participant_jid');
                $table->string('nomor')->nullable();
                $table->string('nama')->nullable();
                $table->string('source', 30)->default('own');
                $table->timestamp('first_seen_at')->nullable();
                $table->timestamp('last_seen_at')->nullable();
                $table->timestamps();
                $table->unique(['device_id', 'group_jid', 'participant_jid']);
            });
        }

        if (! Schema::hasTable('prospect_events')) {
            Schema::create('prospect_events', function (Blueprint $table) {
                $table->id();
                $table->foreignId('device_id')->constrained('wa_devices')->cascadeOnDelete();
                $table->string('group_jid');
                // Metadata saja, TANPA isi pesan/roster.
                $table->string('jenis', 30);
                $table->unsignedInteger('jumlah')->default(1);
                $table->timestamp('pada')->nullable();
                $table->timestamps();
                $table->index(['device_id', 'group_jid', 'pada']);
            });
        }

        Schema::table('log_moderasi', function (Blueprint $table) {
            if (! Schema::hasColumn('log_moderasi', 'device_id')) {
                $table->foreignId('device_id')->nullable()->constrained('wa_devices')->nullOnDelete();
            }
        });
        Schema::table('audit_panel', function (Blueprint $table) {
            if (! Schema::hasColumn('audit_panel', 'device_id')) {
                $table->foreignId('device_id')->nullable()->constrained('wa_devices')->nullOnDelete();
            }
        });

        // Backfill: seluruh log moderasi lama = WA-Asisten (id 1).
        DB::table('log_moderasi')->whereNull('device_id')->update(['device_id' => 1]);
    }

    public function down(): void
    {
        // Sengaja tidak destruktif: arsitektur multi-nomor tidak di-rollback
        // dengan menghapus registry/kapabilitas.
    }
};
