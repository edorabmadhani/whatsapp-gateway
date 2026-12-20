<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Matriks kapabilitas per sel (device × grup × kapabilitas).
 * Baris selalu lahir OFF (registry); menyalakan hanya aksi eksplisit
 * pemilik lewat panel + audit. Guard ditegakkan RegistryGrup.
 */
class GroupCapability extends Model
{
    public const MODERATION = 'moderation';

    public const RICHARD = 'richard';

    public const REPORT = 'report';

    public const MEMBER_SYNC = 'member_sync';

    public const PROSPECT_CAPTURE = 'prospect_capture';

    /**
     * Listening rekam-saja (perintah pemilik 2026-12-11): pesan grup
     * direkam ke percakapan/pesan TANPA tindakan apa pun ke grup (tidak
     * membalas, tidak moderasi, tidak menandai dibaca). Satu-satunya
     * kapabilitas yang lahir ON, dan hanya untuk device peran prospek
     * — termasuk grup yang baru di-join. Pemilik bisa mematikan
     * per sel lewat panel; baris OFF tidak pernah dinyalakan lagi oleh
     * sinkron registry/auto-provision.
     */
    public const LISTENING = 'listening';

    /** @var list<string> */
    public const SEMUA = [
        self::MODERATION,
        self::RICHARD,
        self::REPORT,
        self::MEMBER_SYNC,
        self::PROSPECT_CAPTURE,
        self::LISTENING,
    ];

    /** @var array<string,string> */
    public const LABEL = [
        self::MODERATION => 'Moderasi',
        self::RICHARD => 'Richard (mention-AI)',
        self::REPORT => 'Laporan terjadwal',
        self::MEMBER_SYNC => 'Sinkron anggota',
        self::PROSPECT_CAPTURE => 'Prospect capture (metadata saja)',
        self::LISTENING => 'Listening (rekam saja)',
    ];

    protected $table = 'group_capabilities';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['enabled' => 'boolean'];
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
