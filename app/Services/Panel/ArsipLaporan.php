<?php

namespace App\Services\Panel;

use App\Support\GrupKomunitas;
use Illuminate\Support\Facades\DB;

/**
 * Arsip laporan terkirim + draf fallback + pratinjau dry-run (P1b).
 *
 * Sumber arsip, apa adanya:
 *  1. storage/laporan-arsip.jsonl — ditulis skrip pengirim host
 *     (gerbang_panel.catat_arsip) sesudah gateway mengonfirmasi kirim.
 *     Mekanisme ini baru sejak P1b, jadi arsip lama tidak ada di sini.
 *  2. Tabel pesan panel — pesan KELUAR ke percakapan grup utama, atau
 *     pesan keluar berisi penanda "SUDAH TERBIT". Saat P1b dibangun
 *     jumlahnya 0: pesan keluar asisten ke grup memang tidak terekam
 *     webhook (hanya pesan masuk grup yang diteruskan).
 * Arsip berkas reports/ di host TIDAK terjangkau panel (di luar chroot)
 * dan tidak disalin ke sini supaya tidak ada dua sumber yang menyimpang.
 *
 * Draf fallback: storage/draf-laporan/*.md|*.txt bila ada; belum ada
 * mekanisme yang menulisnya, jadi biasanya kosong — ditampilkan jujur.
 */
class ArsipLaporan
{
    /** @return list<array<string,mixed>> terbaru dulu */
    public function arsip(int $batas = 50): array
    {
        $hasil = [];

        $path = storage_path('laporan-arsip.jsonl');
        if (is_file($path)) {
            foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $baris) {
                $d = json_decode($baris, true);
                if (! is_array($d) || empty($d['teks'])) {
                    continue;
                }
                $hasil[] = [
                    'id' => 'arsip-'.($d['id'] ?? substr(sha1($baris), 0, 16)),
                    'waktu' => isset($d['ts']) ? date('c', (int) $d['ts']) : null,
                    'job' => $d['job'] ?? '',
                    'tujuan_jid' => $d['tujuan_jid'] ?? GrupKomunitas::utama(),
                    'tujuan' => GrupKomunitas::nama()[$d['tujuan_jid'] ?? ''] ?? ($d['tujuan_jid'] ?? ''),
                    'isi' => (string) $d['teks'],
                    'sumber' => 'arsip skrip pengirim ('.($d['sumber'] ?? 'host').')',
                ];
            }
        }

        try {
            $db = DB::table('pesan')
                ->join('percakapan', 'percakapan.id', '=', 'pesan.percakapan_id')
                ->where('pesan.arah', 'keluar')
                ->where(function ($q) {
                    $q->where('percakapan.nomor', preg_replace('/@g\.us$/', '', GrupKomunitas::utama()))
                        ->orWhere('pesan.isi', 'like', '%SUDAH TERBIT%');
                })
                ->orderByDesc('pesan.id')
                ->limit($batas)
                ->get(['pesan.id', 'pesan.isi', 'pesan.pada']);
            foreach ($db as $r) {
                $hasil[] = [
                    'id' => 'db-'.$r->id,
                    'waktu' => $r->pada ? date('c', strtotime((string) $r->pada)) : null,
                    'job' => '',
                    'tujuan_jid' => GrupKomunitas::utama(),
                    'tujuan' => GrupKomunitas::namaDari(GrupKomunitas::utama()),
                    'isi' => (string) $r->isi,
                    'sumber' => 'tabel pesan panel',
                ];
            }
        } catch (\Throwable $e) {
            report($e);
        }

        usort($hasil, fn ($a, $b) => strcmp((string) $b['waktu'], (string) $a['waktu']));

        return array_slice($hasil, 0, $batas);
    }

    /** @return list<array<string,mixed>> */
    public function draf(): array
    {
        $dir = storage_path('draf-laporan');
        if (! is_dir($dir)) {
            return [];
        }
        $hasil = [];
        foreach (glob($dir.'/*.{md,txt}', GLOB_BRACE) ?: [] as $f) {
            $hasil[] = [
                'id' => 'draf-'.basename($f),
                'waktu' => date('c', (int) filemtime($f)),
                'job' => '',
                'tujuan_jid' => GrupKomunitas::utama(),
                'tujuan' => GrupKomunitas::namaDari(GrupKomunitas::utama()),
                'isi' => (string) file_get_contents($f),
                'sumber' => 'berkas draf storage/draf-laporan/'.basename($f),
            ];
        }
        usort($hasil, fn ($a, $b) => strcmp((string) $b['waktu'], (string) $a['waktu']));

        return $hasil;
    }

    public function cari(string $id): ?array
    {
        foreach ([...$this->arsip(200), ...$this->draf()] as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Pratinjau dry-run: data mentah terstruktur dari DB panel, TANPA
     * mengirim apa pun. Komposisi akhir laporan asli dibuat agen cron;
     * ini bahan datanya, bukan laporan jadi.
     *
     * @return array{judul:string,baris:list<string>}
     */
    public function pratinjau(string $jobId): array
    {
        if ($jobId === 'moderasi-belajar') {
            $sejak = now()->subDay();
            $perKategori = DB::table('log_moderasi')->where('waktu', '>=', $sejak)
                ->selectRaw('kategori, tindakan, COUNT(*) c')->groupBy('kategori', 'tindakan')->get();
            $baris = ['Log moderasi 24 jam terakhir: '.$perKategori->sum('c').' kejadian.'];
            foreach ($perKategori as $r) {
                $baris[] = "- {$r->kategori} / {$r->tindakan}: {$r->c}";
            }
            if ($perKategori->isEmpty()) {
                $baris[] = '- tidak ada kejadian tercatat';
            }

            return ['judul' => 'Pratinjau moderasi-belajar (data mentah)', 'baris' => $baris];
        }

        if (str_starts_with($jobId, 'sinkron-')) {
            $s = (new StatusSinkronisasi)->baca();
            if (! $s['ada']) {
                return ['judul' => 'Pratinjau sinkronisasi (data mentah)',
                    'baris' => ['Belum ada sinkronisasi-status.json — skrip host belum pernah menulis status.']];
            }
            $d = $s['data'];

            return ['judul' => 'Pratinjau sinkronisasi (status terakhir)', 'baris' => [
                'Status terakhir: '.($d['status'] ?? '?').' pada '.($d['waktu'] ?? '?'),
                'Peserta grup utama: '.($d['peserta'] ?? 0).', terdaftar di grup: '.($d['terdaftar_di_grup'] ?? 0)
                    .', unreg: '.($d['unreg_di_grup'] ?? 0).', total terdaftar web: '.($d['terdaftar_total'] ?? 0),
                'Run terakhir: dibuat '.($d['dibuat'] ?? 0).', dihapus '.($d['dihapus'] ?? 0).', gagal '.($d['gagal'] ?? 0),
            ]];
        }

        // Laporan grup: ringkasan pesan grup utama 24 jam dari tabel pesan.
        // `pada` tersimpan wall-clock WIB; now() panel juga WIB.
        $sejak = now()->subDay();
        $pesan = DB::table('pesan')
            ->join('percakapan', 'percakapan.id', '=', 'pesan.percakapan_id')
            ->where('percakapan.nomor', preg_replace('/@g\.us$/', '', GrupKomunitas::utama()))
            ->where('pesan.pada', '>=', $sejak)
            ->orderBy('pesan.pada')
            ->get(['pesan.isi', 'pesan.pada', 'pesan.arah']);

        $pengirim = [];
        $perJam = [];
        foreach ($pesan as $p) {
            if (preg_match('/^\[(.+) \((\d+)\)\]/', (string) $p->isi, $m)) {
                $pengirim[$m[1]] = ($pengirim[$m[1]] ?? 0) + 1;
            }
            $jam = substr((string) $p->pada, 11, 2).':00';
            $perJam[$jam] = ($perJam[$jam] ?? 0) + 1;
        }
        arsort($pengirim);
        arsort($perJam);

        $baris = [
            'Periode: '.$sejak->format('d M Y H:i').' – '.now()->format('d M Y H:i').' WIB (grup utama)',
            'Pesan terekam: '.$pesan->count().' dari '.count($pengirim).' pengirim bernama',
            'Pengirim teraktif: '.(collect(array_slice($pengirim, 0, 5, true))
                ->map(fn ($c, $n) => "{$n} ({$c})")->implode(', ') ?: '—'),
            'Jam tersibuk: '.(collect(array_slice($perJam, 0, 3, true))
                ->map(fn ($c, $j) => "{$j} ({$c} pesan)")->implode(', ') ?: '—'),
            'Pesan terakhir terekam: '.($pesan->last()?->pada ?? '—'),
        ];

        return ['judul' => 'Pratinjau data laporan (mentah, bukan laporan jadi)', 'baris' => $baris];
    }
}
