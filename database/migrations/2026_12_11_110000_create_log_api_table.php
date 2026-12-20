<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Log pemakaian API publik (P1b): satu baris per permintaan yang lolos
 * CekApiKey. Kunci API TIDAK PERNAH dicatat — hanya user pemiliknya,
 * endpoint (nama rute), metode, status balasan, dan IP.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('log_api', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('endpoint', 64);
            $table->string('metode', 8);
            $table->unsignedSmallInteger('status');
            $table->string('ip', 64)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['created_at']);
            $table->index(['endpoint', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('log_api');
    }
};
