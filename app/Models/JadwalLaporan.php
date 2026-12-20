<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Jadwal laporan per device — sumber utama, laporan-config.json fallback. */
class JadwalLaporan extends Model
{
    protected $table = 'jadwal_laporan';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['posting_otomatis' => 'boolean', 'aktif' => 'boolean'];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(WaDevice::class, 'device_id');
    }
}
