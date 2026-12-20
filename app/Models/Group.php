<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Registry grup lintas nomor (multi-nomor Fase 1).
 * source: own (grup komunitas) | third_party_group (grup pihak ketiga —
 * roster dilarang diekspor/digabung ke basis komunitas).
 * staging: belum diklasifikasikan pemilik; semua kapabilitas OFF.
 */
class Group extends Model
{
    protected $table = 'groups';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['staging' => 'boolean', 'jumlah_peserta' => 'integer'];
    }

    public function deviceGroups(): HasMany
    {
        return $this->hasMany(DeviceGroup::class, 'group_jid', 'group_jid');
    }

    public function capabilities(): HasMany
    {
        return $this->hasMany(GroupCapability::class, 'group_jid', 'group_jid');
    }

    public function pihakKetiga(): bool
    {
        return $this->source === 'third_party_group';
    }
}
