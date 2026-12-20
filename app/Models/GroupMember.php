<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Roster selektif per sel (hanya sel member_sync grup own).
 * Nomor peserta grup pihak ketiga tidak pernah masuk/diekspor dari sini.
 */
class GroupMember extends Model
{
    protected $table = 'group_members';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['first_seen_at' => 'datetime', 'last_seen_at' => 'datetime'];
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
