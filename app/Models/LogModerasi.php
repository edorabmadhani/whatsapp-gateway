<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Satu baris log moderasi grup (cermin moderation-log.jsonl, lihat migrasi). */
class LogModerasi extends Model
{
    protected $table = 'log_moderasi';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'waktu' => 'datetime',
            'false_positive' => 'boolean',
            'ditandai_pada' => 'datetime',
        ];
    }

    /** Device pelaku moderasi (backfill lama = WA-Asisten id 1). */
    public function device(): BelongsTo
    {
        return $this->belongsTo(WaDevice::class, 'device_id');
    }
}
