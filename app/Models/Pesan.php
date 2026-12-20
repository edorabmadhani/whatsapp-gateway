<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Pesan extends Model
{
    protected $table = 'pesan';

    public const MASUK = 'masuk';

    public const KELUAR = 'keluar';

    public const SUMBER_KAMPANYE = 'kampanye';

    public const SUMBER_OTOMATIS = 'otomatis';

    public const SUMBER_MANUAL = 'manual';

    public const SUMBER_MASUK = 'masuk';

    /**
     * Pesan KELUAR yang diketik pemilik nomor langsung dari perangkatnya
     * (HP / WhatsApp Web lain) — bukan lewat sistem. Diteruskan gerbang dengan
     * penanda `dari_saya`; tanpa pencatatan ini, percakapan di sistem
     * kehilangan separuh dialog dan tampak "tidak sinkron" dengan HP.
     */
    public const SUMBER_HP = 'hp';

    protected $fillable = ['percakapan_id', 'arah', 'isi', 'tipe', 'media_url', 'wa_id', 'pengirim_jid', 'sumber', 'kampanye_id', 'pada'];

    protected function casts(): array
    {
        return ['pada' => 'datetime'];
    }

    public function percakapan(): BelongsTo
    {
        return $this->belongsTo(Percakapan::class, 'percakapan_id');
    }
}
