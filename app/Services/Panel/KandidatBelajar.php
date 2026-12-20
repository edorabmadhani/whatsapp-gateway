<?php

namespace App\Services\Panel;

use App\Models\KeputusanBelajar;
use Illuminate\Support\Facades\DB;

/**
 * Kandidat auto-learning Tier B untuk halaman Persetujuan.
 *
 * Sumber antrean (jujur): moderasi-belajar.py mode `usulan` TIDAK menyimpan
 * antrean — ia mencetak JSON lalu menandai state host (tak terjangkau panel).
 * Jadi panel menambang sendiri dengan aturan yang sama dari rekaman DB grup
 * utama 7 hari terakhir, ditambah kandidat warisan yang belum diputuskan
 * (storage/kandidat-belajar-warisan.json, diisi builder P1a dari state
 * script: domotion.ai, s.id, frasa "nama dan").
 *
 * Keputusan disimpan di tabel keputusan_belajar; moderasi-belajar.py
 * membacanya (mode usulan/auto) supaya yang ditolak tidak diusulkan /
 * ditambahkan ulang.
 */
class KandidatBelajar
{
    private const DOMAIN_AMAN = [
        'youtube.com', 'youtu.be', 'github.com', 'google.com',
        'wikipedia.org', 'medium.com', 'instagram.com', 'facebook.com',
        'tiktok.com', 'x.com', 'twitter.com', 'linkedin.com', 'shopee.co.id',
        'tokopedia.com', 'forms.gle', 'chatgpt.com', 'claude.ai',
        'gemini.google.com', 'wa.me', 'whatsapp.com', 'googleusercontent.com',
    ];

    private const BATANG = ['gacor', 'slot', 'togel', 'judol', 'maxwin', 'toto', 'betting', 'casino', 'poker', 'judi', 'sbobet', 'baccarat', 'roulette', 'sicbo'];

    private const SINYAL = [
        'gacor', 'slot', 'togel', 'judol', 'maxwin', 'bonus', 'depo', 'bet',
        'rtp', 'pola', 'jp', 'withdraw', 'wd', 'cuan', ' scatter', 'rungkat',
        'bokep', 'porno', 'sange', 'ngentot', 'investasi', 'profit harian',
        'saldo gratis', 'giveaway', 'hadiah', 'klaim', 'daftar sekarang',
    ];

    public function __construct(private BankModerasi $bank) {}

    /**
     * @return array{kandidat:list<array>,riwayat:list<array>,tierA:list<array>}
     */
    public function semua(): array
    {
        $keputusan = KeputusanBelajar::query()->orderByDesc('updated_at')->get();
        $sudahDiputuskan = [];
        foreach ($keputusan as $k) {
            if ($k->keputusan === 'tunda' && $k->tunda_sampai && $k->tunda_sampai->isFuture()) {
                $sudahDiputuskan[$k->jenis.':'.$k->nilai] = true;
            } elseif (in_array($k->keputusan, ['setujui', 'tolak'], true)) {
                $sudahDiputuskan[$k->jenis.':'.$k->nilai] = true;
            }
        }

        $kandidat = [];
        foreach ($this->warisan() as $w) {
            $kunci = $w['jenis'].':'.$w['nilai'];
            if (! isset($sudahDiputuskan[$kunci]) && ! in_array($w['nilai'], $this->bank->nilai($w['jenis']), true)) {
                $kandidat[$kunci] = $w;
            }
        }
        foreach ($this->tambang() as $t) {
            $kunci = $t['jenis'].':'.$t['nilai'];
            if (! isset($sudahDiputuskan[$kunci]) && ! isset($kandidat[$kunci])) {
                $kandidat[$kunci] = $t;
            }
        }

        return [
            'kandidat' => array_values($kandidat),
            'riwayat' => $keputusan->map(fn ($k) => [
                'jenis' => $k->jenis,
                'nilai' => $k->nilai,
                'keputusan' => $k->keputusan,
                'oleh' => $k->oleh,
                'tunda_sampai' => $k->tunda_sampai?->toIso8601String(),
                'pada' => $k->updated_at?->toIso8601String(),
            ])->all(),
            'tierA' => $this->aktivitasTierA(),
        ];
    }

    /** Aktivitas Tier A: log jsonl (dicatat moderasi-belajar.py sejak P1a) + entri bank bersumber tier-a. */
    private function aktivitasTierA(): array
    {
        $hasil = [];
        $path = storage_path('belajar-tier-a.jsonl');
        if (is_file($path)) {
            foreach (array_slice(file($path) ?: [], -100) as $baris) {
                $d = json_decode(trim($baris), true);
                if (is_array($d) && isset($d['domain'])) {
                    $hasil[] = ['domain' => (string) $d['domain'], 'pada' => isset($d['ts']) ? date('c', (int) $d['ts']) : null, 'sumber' => 'log Tier A'];
                }
            }
        }
        $tercatat = array_column($hasil, 'domain');
        foreach ($this->bank->baca()['domain'] as $e) {
            if ($e['sumber'] === 'tier-a' && ! in_array($e['nilai'], $tercatat, true)) {
                $hasil[] = ['domain' => $e['nilai'], 'pada' => null, 'sumber' => 'bank (sumber tier-a)'];
            }
        }

        return array_reverse($hasil);
    }

    /** @return list<array> kandidat warisan belum diputuskan */
    private function warisan(): array
    {
        $path = storage_path('kandidat-belajar-warisan.json');
        $d = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $hasil = [];
        foreach (is_array($d) ? $d : [] as $w) {
            if (! isset($w['jenis'], $w['nilai'])) {
                continue;
            }
            $hasil[] = [
                'jenis' => (string) $w['jenis'],
                'nilai' => (string) $w['nilai'],
                'kemunculan' => $w['kemunculan'] ?? null,
                'pengirim_unik' => $w['pengirim_unik'] ?? null,
                'contoh' => isset($w['contoh']) ? self::sensor((string) $w['contoh']) : null,
                'sumber' => (string) ($w['sumber'] ?? 'usulan lama'),
            ];
        }

        return $hasil;
    }

    /** Tambang kandidat segar — cermin aturan mode `usulan` moderasi-belajar.py. */
    private function tambang(): array
    {
        try {
            $baris = DB::table('pesan')
                ->where('percakapan_id', 4)->where('arah', 'masuk')
                ->where('pada', '>=', now()->subDays(7))
                ->orderByDesc('id')->limit(4000)->pluck('isi');
        } catch (\Throwable) {
            return [];
        }

        $bankDomain = $this->bank->nilai('domain');
        $bankFrasa = $this->bank->nilai('frasa');
        $skorDomain = $contohDomain = $pengirimDomain = [];
        $hitungFrasa = $pengirimFrasa = $contohFrasa = [];

        foreach ($baris as $isi) {
            if (! preg_match('/^\[(.*) \((\d+)\)\] (.*)$/s', (string) $isi, $m)) {
                continue;
            }
            [, , $lid, $teks] = $m;
            $t = self::norm($teks);
            $domains = self::ekstrakDomain($teks);
            if ($domains === []) {
                continue;
            }
            $sinyal = 0;
            foreach (self::SINYAL as $s) {
                if (str_contains($t, $s)) {
                    $sinyal++;
                }
            }
            $pendek = count(preg_split('/\s+/', trim($teks)) ?: []) <= 6;
            foreach ($domains as $d) {
                if ($this->domainLolos($d, $bankDomain)) {
                    continue;
                }
                $skor = $sinyal * 2 + ($pendek ? 2 : 0);
                if ($skor <= 0) {
                    continue;
                }
                $skorDomain[$d] = ($skorDomain[$d] ?? 0) + $skor;
                $pengirimDomain[$d][$lid] = true;
                $contohDomain[$d] ??= mb_substr($teks, 0, 120);
            }
            if ($sinyal >= 1) {
                preg_match_all('/[a-z]{3,}/', $t, $mm);
                $kata = $mm[0];
                foreach ([2, 3, 4] as $n) {
                    for ($i = 0; $i + $n <= count($kata); $i++) {
                        $fr = implode(' ', array_slice($kata, $i, $n));
                        $diBank = false;
                        foreach ($bankFrasa as $fb) {
                            if (str_contains($fb, $fr) || str_contains($fr, $fb)) {
                                $diBank = true;
                                break;
                            }
                        }
                        if ($diBank) {
                            continue;
                        }
                        $hitungFrasa[$fr] = ($hitungFrasa[$fr] ?? 0) + 1;
                        $pengirimFrasa[$fr][$lid] = true;
                        $contohFrasa[$fr] ??= mb_substr($teks, 0, 120);
                    }
                }
            }
        }

        $hasil = [];
        foreach ($skorDomain as $d => $skor) {
            if ($skor >= 4 || count($pengirimDomain[$d]) >= 2) {
                $hasil[] = [
                    'jenis' => 'domain', 'nilai' => $d, 'kemunculan' => $skor,
                    'pengirim_unik' => count($pengirimDomain[$d]),
                    'contoh' => self::sensor($contohDomain[$d]), 'sumber' => 'tambang panel 7 hari',
                ];
            }
        }
        foreach ($hitungFrasa as $f => $jumlah) {
            if ($jumlah >= 3 && count($pengirimFrasa[$f]) >= 2) {
                $hasil[] = [
                    'jenis' => 'frasa', 'nilai' => $f, 'kemunculan' => $jumlah,
                    'pengirim_unik' => count($pengirimFrasa[$f]),
                    'contoh' => self::sensor($contohFrasa[$f]), 'sumber' => 'tambang panel 7 hari',
                ];
            }
        }
        usort($hasil, fn ($a, $b) => ($b['kemunculan'] ?? 0) <=> ($a['kemunculan'] ?? 0));

        return array_slice($hasil, 0, 20);
    }

    private function domainLolos(string $d, array $bankDomain): bool
    {
        foreach ([...self::DOMAIN_AMAN, ...(array) config('komunitas.domain_terpercaya', [])] as $a) {
            if ($d === $a || str_ends_with($d, '.'.$a)) {
                return true;
            }
        }
        foreach ($bankDomain as $b) {
            if ($d === $b || str_ends_with($d, '.'.$b)) {
                return true;
            }
        }
        $polos = preg_replace('/[^a-z]/', '', self::norm($d)) ?? '';
        foreach (self::BATANG as $b) {
            if (str_contains($polos, $b)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function ekstrakDomain(string $teks): array
    {
        preg_match_all('/(?:https?:\/\/|www\.)?([a-z0-9-]+\.[a-z]{2,}(?:\.[a-z]{2,})?)/i', mb_strtolower($teks), $mm);
        $hasil = [];
        foreach ($mm[1] as $d) {
            if (str_contains($d, '.') && ! ctype_digit(str_replace('.', '', $d))) {
                $hasil[] = $d;
            }
        }

        return $hasil;
    }

    private static function norm(string $t): string
    {
        return strtr(mb_strtolower($t), ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '7' => 't', '@' => 'a', '$' => 's']);
    }

    /** Sensor contoh: samarkan deret digit panjang (nomor) + potong. */
    public static function sensor(string $teks): string
    {
        $teks = preg_replace('/\d{8,}/', '•••', $teks) ?? $teks;

        return mb_strlen($teks) > 140 ? mb_substr($teks, 0, 140).'…' : $teks;
    }
}
