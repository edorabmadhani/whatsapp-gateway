<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Config Richard per (device, grup) — sumber utama, file JSON fallback beku. */
class RichardConfig extends Model
{
    protected $table = 'richard_config';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['aktif' => 'boolean'];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(WaDevice::class, 'device_id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class, 'group_jid', 'group_jid');
    }
}
