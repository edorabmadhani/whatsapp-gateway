<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Kontak extends Model
{
    protected $table = 'kontak';

    public const STATUS_BARU = 'baru';

    public const STATUS_VALID = 'valid';

    public const STATUS_TIDAK_VALID = 'tidak_valid';

    public const STATUS_DITOLAK = 'ditolak';

    /**
     * Sengaja dipakai TANPA pernah dicek ke WhatsApp.
     *
     * Bukan sinonim `valid`, dan sengaja tidak digabung: `valid` berarti
     * "sudah dipastikan ada di WhatsApp", sedangkan ini berarti "kita belum
     * tahu, dan memutuskan tetap mengirim". Kalau keduanya disamakan, tidak ada
     * lagi cara membedakan daftar yang sudah diperiksa dari yang belum.
     */
    public const STATUS_TANPA_CEK = 'tanpa_cek';

    /** Berapa kali gerbang boleh gagal memastikan satu nomor sebelum menyerah. */
    public const MAKS_PERCOBAAN = 3;

    protected $fillable = [
        'daftar_kontak_id',
        'nama',
        'nomor',
        'nomor_asli',
        'status',
        'percobaan',
        'catatan',
        'dicek_at',
    ];

    protected function casts(): array
    {
        return [
            'dicek_at' => 'datetime',
        ];
    }

    public function daftar(): BelongsTo
    {
        return $this->belongsTo(DaftarKontak::class, 'daftar_kontak_id');
    }

    /** Status yang boleh dijadikan sasaran kampanye. */
    public const SIAP_KIRIM = [self::STATUS_VALID, self::STATUS_TANPA_CEK];

    public function scopeSiapKirim(Builder $query): Builder
    {
        return $query->whereIn('status', self::SIAP_KIRIM);
    }

    /**
     * Nomor yang masih layak dicoba dicek.
     *
     * Batas percobaan penting: tanpa itu, satu nomor yang tak pernah bisa
     * dipastikan membuat job validasi mengantre dirinya sendiri selamanya.
     */
    public function scopeBelumDicek(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_BARU)
            ->where('percobaan', '<', self::MAKS_PERCOBAAN);
    }
}
