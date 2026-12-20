<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

class DaftarKontak extends Model
{
    protected $table = 'daftar_kontak';

    public const VALIDASI_BELUM = 'belum';

    public const VALIDASI_BERJALAN = 'berjalan';

    public const VALIDASI_SELESAI = 'selesai';

    protected $fillable = [
        'nama',
        'berkas_nama_asli',
        'berkas_path',
        'berkas_ukuran',
        'berkas_mime',
        'berkas_hash',
        'jumlah_baris',
        'jumlah_kontak',
        'jumlah_duplikat',
        'jumlah_ditolak',
        'status_validasi',
        'divalidasi_at',
        'diunggah_oleh',
    ];

    protected function casts(): array
    {
        return [
            'divalidasi_at' => 'datetime',
        ];
    }

    public function kontak(): HasMany
    {
        return $this->hasMany(Kontak::class, 'daftar_kontak_id');
    }

    public function pengunggah(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diunggah_oleh');
    }

    /** Berapa kontak yang siap dikirimi pesan. */
    public function jumlahSiapKirim(): int
    {
        return $this->kontak()->where('status', Kontak::STATUS_VALID)->count();
    }

    public function jumlahBelumDicek(): int
    {
        return $this->kontak()->where('status', Kontak::STATUS_BARU)->count();
    }

    /**
     * Hapus berkas asli saat daftar dihapus — kalau tidak, berkasnya menumpuk
     * di disk tanpa ada yang merujuk.
     */
    protected static function booted(): void
    {
        static::deleting(function (self $daftar) {
            if ($daftar->berkas_path && Storage::disk('local')->exists($daftar->berkas_path)) {
                Storage::disk('local')->delete($daftar->berkas_path);
            }
        });
    }
}
