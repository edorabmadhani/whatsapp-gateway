<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Keanggotaan satu device di satu grup (sel registry). */
class DeviceGroup extends Model
{
    protected $table = 'device_groups';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_admin' => 'boolean',
            'joined_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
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
