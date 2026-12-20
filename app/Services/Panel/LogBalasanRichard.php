<?php

namespace App\Services\Panel;

use App\Models\TandaiBalasan;
use App\Support\GrupKomunitas;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Log balasan Richard dari sumber yang terjangkau panel (jujur soal batas):
 *  - DB pesan keluar percakapan grup utama (id 4): balasan Richard + laporan
 *    terjadwal tercampur di sana; grup lain tidak direkam panel.
 *  - reply-events.jsonl: pesan Richard yang DIKUTIP anggota (quoted_text) —
 *    cuplikan balasan nyata dari semua grup, tapi hanya yang pernah dikutip.
 * State antrean/kuota mention-ai.py ada di host (~/hooks/state) dan TIDAK
 * terjangkau panel: pending diturunkan sebatas event pemicu 24 jam terakhir
 * dan dilabeli "belum terkonfirmasi terjawab", meter kuota dihitung dari
 * pesan keluar DB 60 menit terakhir (hanya grup utama).
 */
class LogBalasanRichard
{
    public function __construct(private KonfigurasiRichard $config) {}

    public function semua(): array
    {
        $ditandai = TandaiBalasan::query()->pluck('oleh', 'kunci')->all();
        $balasan = [];

        try {
            $keluar = DB::table('pesan')
                ->where('percakapan_id', 4)->where('arah', 'keluar')
                ->orderByDesc('id')->limit(100)->get(['id', 'isi', 'pada', 'sumber']);
            foreach ($keluar as $p) {
                $kunci = 'db-'.$p->id;
                $balasan[] = [
                    'kunci' => $kunci,
                    'waktu' => $p->pada ? Carbon::parse($p->pada)->toIso8601String() : null,
                    'grup' => GrupKomunitas::namaDari(GrupKomunitas::utama()),
                    'cuplikan' => mb_substr((string) $p->isi, 0, 300),
                    'sumber' => 'DB pesan keluar (grup utama; termasuk laporan terjadwal)',
                    'ditandai_buruk' => isset($ditandai[$kunci]),
                ];
            }
        } catch (\Throwable) {
        }

        foreach ($this->bacaJsonl(storage_path('reply-events.jsonl')) as $ev) {
            $kutip = trim((string) ($ev['quoted_text'] ?? ''));
            if ($kutip === '' || empty($ev['wa_id'])) {
                continue;
            }
            $kunci = 'ev-'.$ev['wa_id'];
            $balasan[] = [
                'kunci' => $kunci,
                'waktu' => isset($ev['ts']) ? Carbon::createFromTimestamp((int) $ev['ts'])->toIso8601String() : null,
                'grup' => GrupKomunitas::nama()[$ev['group'] ?? ''] ?? ($ev['group'] ?? '?'),
                'cuplikan' => mb_substr($kutip, 0, 300),
                'sumber' => 'dikutip anggota (reply-events.jsonl)',
                'ditandai_buruk' => isset($ditandai[$kunci]),
            ];
        }

        usort($balasan, fn ($a, $b) => strcmp((string) $b['waktu'], (string) $a['waktu']));
        $balasan = array_slice($balasan, 0, 100);

        // Meter kuota: pesan keluar DB 60 menit terakhir vs cap config.
        $cap = $this->config->baca()['batas']['per_jam'];
        $sejam = 0;
        try {
            $sejam = DB::table('pesan')->where('percakapan_id', 4)->where('arah', 'keluar')
                ->where('pada', '>=', now()->subMinutes(60))->count();
        } catch (\Throwable) {
        }

        // Pending turunan: event pemicu 24 jam terakhir (status terjawab
        // tidak bisa diturunkan dari panel — state ada di host).
        $pending = [];
        $batas = time() - 86400;
        foreach (['mention-events.jsonl' => 'mention', 'reply-events.jsonl' => 'reply', 'report-events.jsonl' => 'laporan'] as $berkas => $jenis) {
            foreach ($this->bacaJsonl(storage_path($berkas)) as $ev) {
                if (($ev['ts'] ?? 0) < $batas || ! array_key_exists($ev['group'] ?? '', GrupKomunitas::nama())) {
                    continue;
                }
                $pending[] = [
                    'jenis' => $jenis,
                    'waktu' => Carbon::createFromTimestamp((int) $ev['ts'])->toIso8601String(),
                    'grup' => GrupKomunitas::nama()[$ev['group']],
                    'pengirim' => (string) ($ev['sender_name'] ?? $ev['reporter_name'] ?? '?'),
                    'cuplikan' => KandidatBelajar::sensor(mb_substr((string) ($ev['text'] ?? ''), 0, 160)),
                ];
            }
        }
        usort($pending, fn ($a, $b) => strcmp($b['waktu'], $a['waktu']));

        return [
            'balasan' => $balasan,
            'kuota' => ['terpakai_sejam' => $sejam, 'cap' => $cap],
            'pending' => array_slice($pending, 0, 50),
        ];
    }

    /** @return list<array> */
    private function bacaJsonl(string $path): array
    {
        if (! is_file($path)) {
            return [];
        }
        $hasil = [];
        foreach (array_slice(file($path) ?: [], -400) as $baris) {
            $d = json_decode(trim($baris), true);
            if (is_array($d)) {
                $hasil[] = $d;
            }
        }

        return $hasil;
    }
}
