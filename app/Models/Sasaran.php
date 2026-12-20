<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Sasaran extends Model
{
    protected $table = 'sasaran';

    public const STATUS_MENUNGGU = 'menunggu';

    public const STATUS_TERKIRIM = 'terkirim';

    public const STATUS_GAGAL = 'gagal';

    public const STATUS_DILEWATI = 'dilewati';

    protected $fillable = [
        'kampanye_id', 'kontak_id', 'nama', 'nomor', 'status',
        'wa_device_id', 'pesan_terkirim', 'alasan', 'percobaan', 'dikirim_pada',
        'langkah_balasan', 'balasan_terakhir_pada', 'dijadwalkan_pada',
    ];

    protected function casts(): array
    {
        return [
            'dikirim_pada' => 'datetime',
            'balasan_terakhir_pada' => 'datetime',
            'dijadwalkan_pada' => 'datetime',
        ];
    }

    public function kampanye(): BelongsTo
    {
        return $this->belongsTo(Kampanye::class, 'kampanye_id');
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(WaDevice::class, 'wa_device_id');
    }
}
