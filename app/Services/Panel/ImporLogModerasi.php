<?php

namespace App\Services\Panel;

use App\Models\LogModerasi;
use App\Support\GrupKomunitas;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Importer moderation-log.jsonl → tabel log_moderasi.
 *
 * Format baris asli (diverifikasi 2026-12-11):
 *   {"ts":epoch,"group":jid,"sender_lid":"...","sender_name":"...",
 *    "kategori":"judol|porno|laporan|...","alasan":"pemicu","text":"...",
 *    "aksi":"dihapus|dilewati-admin","sumber":"laporan-admin"?}
 *
 * Idempotent lewat hash baris mentah. Throttled: hanya membaca berkas bila
 * mtime berubah sejak impor terakhir (cache), jadi membuka halaman berulang
 * tidak memindai berkas terus-menerus.
 */
class ImporLogModerasi
{
    private const KUNCI_MTIME = 'panel.impor-log-moderasi.mtime';

    /** Kata pemicu yang disamarkan sebagian di cuplikan (tampil sebagian). */
    private const KATA_SAMAR = [
        'gacor', 'slot', 'judol', 'maxwin', 'bokep', 'porno', 'togel', 'casino',
        'scatter', 'depo', 'rtp', 'pragmatic', 'zeus', 'sbobet', 'judi',
    ];

    /** @return int jumlah baris baru yang masuk */
    public function jalankan(bool $paksa = false): int
    {
        $path = storage_path('moderation-log.jsonl');

        if (! is_file($path) || ! Schema::hasTable('log_moderasi')) {
            return 0;
        }

        $mtime = (int) filemtime($path);
        if (! $paksa && (int) Cache::get(self::KUNCI_MTIME, 0) === $mtime) {
            return 0;
        }

        $baris = [];
        $sekarang = now();
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $mentah) {
            $d = json_decode($mentah, true);
            if (! is_array($d) || ! isset($d['ts'], $d['group'])) {
                continue;
            }
            $jid = (string) $d['group'];
            $baris[] = [
                'hash' => hash('sha256', trim($mentah)),
                'waktu' => Carbon::createFromTimestamp((int) $d['ts'])->toDateTimeString(),
                'grup_jid' => $jid,
                'grup_nama' => GrupKomunitas::nama()[$jid] ?? null,
                'pengirim' => isset($d['sender_lid']) ? (string) $d['sender_lid'] : null,
                'pengirim_nama' => ($d['sender_name'] ?? '') !== '' ? (string) $d['sender_name'] : null,
                'kategori' => (string) ($d['kategori'] ?? 'lainnya'),
                'tindakan' => (string) ($d['aksi'] ?? '-'),
                'pemicu' => isset($d['alasan']) ? mb_substr((string) $d['alasan'], 0, 255) : null,
                'cuplikan' => self::sensor((string) ($d['text'] ?? '')),
                'sumber' => isset($d['sumber']) ? (string) $d['sumber'] : null,
                'created_at' => $sekarang,
                'updated_at' => $sekarang,
            ];
        }

        $masuk = 0;
        foreach (array_chunk($baris, 200) as $potong) {
            $masuk += LogModerasi::query()->insertOrIgnore($potong);
        }

        Cache::put(self::KUNCI_MTIME, $mtime, now()->addDay());

        return $masuk;
    }

    /**
     * Sensor cuplikan: nomor telepon & deret angka panjang disamarkan tengah,
     * URL tinggal domainnya, kata pemicu tampil sebagian, lalu dipotong.
     * Tujuannya panel cukup untuk menilai konteks tanpa menyebar isi spam.
     */
    public static function sensor(string $teks): string
    {
        $teks = preg_replace_callback(
            '#https?://([^\s/]+)[^\s]*#i',
            fn ($m) => $m[1].'/…',
            $teks
        ) ?? $teks;

        $teks = preg_replace_callback(
            '/\+?\d[\d\s\-]{8,}\d/',
            function ($m) {
                $angka = preg_replace('/\D/', '', $m[0]) ?? '';
                if (strlen($angka) < 10) {
                    return $m[0];
                }

                return substr($angka, 0, 4).'•••'.substr($angka, -2);
            },
            $teks
        ) ?? $teks;

        foreach (self::KATA_SAMAR as $kata) {
            $teks = preg_replace_callback(
                '/'.preg_quote($kata, '/').'/i',
                fn ($m) => mb_substr($m[0], 0, 1).str_repeat('•', max(2, mb_strlen($m[0]) - 1)),
                $teks
            ) ?? $teks;
        }

        $teks = trim(preg_replace('/\s+/', ' ', $teks) ?? $teks);

        return mb_strlen($teks) > 160 ? mb_substr($teks, 0, 160).'…' : $teks;
    }
}
