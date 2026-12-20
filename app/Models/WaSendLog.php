<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WaSendLog extends Model
{
    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_INVALID_NUMBER = 'invalid_number';

    public const STATUS_BANNED = 'banned';

    /** Dari mana kiriman ini berasal — padanan `send_by` milik MPWA. */
    public const ASAL_KAMPANYE = 'kampanye';

    public const ASAL_INBOX = 'inbox';

    public const ASAL_API = 'api';

    /**
     * Jenis pesan yang dikirim.
     *
     * Sampai API publik ada, satu-satunya jenis yang pernah tercatat adalah
     * teks — mesin kampanye dan balasan Inbox tidak mengirim yang lain. Nilai
     * di bawah menutup sisa keputusan #5 dari sisi PENCATATAN, bukan dari sisi
     * kirimnya: tanpa ini, satu-satunya cara membaca riwayat adalah menebak
     * jenis pesan dari isi `isi`, dan untuk media/lokasi/vcard isinya memang
     * bukan teks yang dikirim ke orang.
     *
     * Kolomnya `varchar(16)` (lihat migrasi 2026_08_09_180000) — semua nilai di
     * sini muat, dan nilai baru WAJIB ikut muat.
     */
    public const TIPE_TEKS = 'teks';

    public const TIPE_MEDIA = 'media';

    public const TIPE_STIKER = 'stiker';

    public const TIPE_LOKASI = 'lokasi';

    public const TIPE_VCARD = 'vcard';

    public const TIPE_POLLING = 'polling';

    public const TIPE_TOMBOL = 'tombol';

    public const TIPE_DAFTAR = 'daftar';

    public const TIPE_PRODUK = 'produk';

    public const TIPE_SALURAN = 'saluran';

    protected $fillable = [
        'wa_device_id',
        'isi',
        'tipe',
        'asal',
        'tujuan',
        'status',
        'pesan_error',
        'dikirim_at',
    ];

    protected function casts(): array
    {
        return [
            'dikirim_at' => 'datetime',
        ];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(WaDevice::class, 'wa_device_id');
    }

    public function scopeSukses(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_SENT);
    }

    public function scopeTanggal(Builder $query, string $tanggal): Builder
    {
        return $query->whereDate('dikirim_at', $tanggal);
    }

    public function scopeUntukNomor(Builder $query, string $tujuan): Builder
    {
        return $query->where('tujuan', $tujuan);
    }

    /**
     * Kiriman dari satu asal saja.
     *
     * Dipakai untuk menjawab "berapa banyak yang keluar lewat API hari ini" —
     * pertanyaan yang tidak bisa dijawab kolom lain mana pun, karena kuota
     * harian sengaja menghitung SEMUA asal jadi satu (nomor yang sama, jatah
     * yang sama, risiko banned yang sama).
     */
    public function scopeDariAsal(Builder $query, string $asal): Builder
    {
        return $query->where('asal', $asal);
    }
}
