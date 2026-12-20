<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Satu berkas yang diunggah untuk dikirim sebagai pesan non-teks.
 *
 * Barisnya ada BUKAN karena pengiriman membutuhkannya — gerbang hanya menerima
 * URL, dan URL itu sudah cukup berdiri sendiri. Yang dibutuhkan adalah
 * jawabannya nanti: berkas di folder publik itu siapa yang menaruh, kapan, dan
 * dari kategori mana. Tanpa tabel ini, isi `storage/app/public/media` adalah
 * tumpukan nama acak 40 karakter tanpa pemilik — tidak bisa diaudit, dan tidak
 * bisa dibersihkan tanpa menebak.
 */
class MediaPesan extends Model
{
    use SoftDeletes;

    protected $table = 'media_pesan';

    protected $fillable = [
        'kategori', 'path', 'url', 'nama_asli', 'mime', 'ukuran', 'diunggah_oleh',
    ];

    protected function casts(): array
    {
        return ['ukuran' => 'integer'];
    }

    public function pengunggah(): BelongsTo
    {
        return $this->belongsTo(User::class, 'diunggah_oleh');
    }
}
