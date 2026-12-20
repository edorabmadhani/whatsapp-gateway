<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Percakapan extends Model
{
    protected $table = 'percakapan';

    protected $fillable = [
        'wa_device_id', 'nomor', 'nama', 'cuplikan_terakhir',
        'pesan_terakhir_pada', 'belum_dibaca', 'kampanye_id',
    ];

    protected function casts(): array
    {
        return ['pesan_terakhir_pada' => 'datetime'];
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(WaDevice::class, 'wa_device_id');
    }

    public function kampanye(): BelongsTo
    {
        return $this->belongsTo(Kampanye::class, 'kampanye_id');
    }

    public function pesan(): HasMany
    {
        return $this->hasMany(Pesan::class, 'percakapan_id');
    }

    /** Catat pesan sekaligus perbarui ringkasan percakapan dalam satu langkah. */
    public function catat(
        string $arah,
        string $isi,
        string $sumber = 'manual',
        ?int $kampanyeId = null,
        string $tipe = 'teks',
        ?string $mediaUrl = null,
        ?string $waId = null,
        ?string $pengirimJid = null,
    ): Pesan {
        $pesan = $this->pesan()->create([
            'arah' => $arah,
            'isi' => $isi,
            // Key pesan WhatsApp (id + participant) supaya pesan bisa
            // dihapus-untuk-semua belakangan; null untuk baris lama/manual.
            'wa_id' => $waId,
            'pengirim_jid' => $pengirimJid,
            // Nilainya sama dengan konstanta WaSendLog::TIPE_* dan dengan
            // `jenis` di antarmuka — satu kosakata untuk tiga tempat.
            'tipe' => $tipe,
            'media_url' => $mediaUrl,
            'sumber' => $sumber,
            'kampanye_id' => $kampanyeId,
            'pada' => now(),
        ]);

        // Percakapan yang baru dibuat lewat firstOrCreate() belum memuat nilai
        // baku kolom ini di memori — isinya null, bukan 0. Menuliskannya apa
        // adanya melanggar NOT NULL, jadi selalu dinormalkan dulu.
        $belumDibaca = (int) ($this->belum_dibaca ?? 0);

        $this->forceFill([
            'cuplikan_terakhir' => mb_substr($isi, 0, 200),
            'pesan_terakhir_pada' => now(),
            'belum_dibaca' => $arah === Pesan::MASUK ? $belumDibaca + 1 : $belumDibaca,
        ])->save();

        return $pesan;
    }
}
