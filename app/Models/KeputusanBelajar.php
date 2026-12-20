<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Keputusan persetujuan auto-learning Tier B (lihat migrasi P1a). */
class KeputusanBelajar extends Model
{
    protected $table = 'keputusan_belajar';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['tunda_sampai' => 'datetime'];
    }
}
