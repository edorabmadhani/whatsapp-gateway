<?php

namespace App\Services\Panel;

use App\Models\Group;
use App\Models\GroupCapability;
use App\Models\RichardConfig;
use App\Models\User;
use App\Models\WaDevice;
use App\Support\GrupKomunitas;
use Illuminate\Support\Facades\DB;

/**
 * Konfigurasi Richard (mention-AI) per device × grup.
 *
 * DUAL-READ (multi-nomor 2026-12-11): sumber utama tabel richard_config
 * (+ wa_devices.batas_richard_per_jam). Bila DB kosong/tidak terbaca,
 * jatuh ke storage/richard-config.json warisan (sel WA-Asisten × 5 grup
 * Richard lama). MENULIS selalu ke DB; berkas JSON dibiarkan sebagai
 * fallback beku dan tidak lagi diubah panel — termasuk batas per_wake
 * yang hanya ada di berkas (tampil read-only di UI).
 *
 * Persona/nada: teks persona yang hidup selama ini ada di prompt hook
 * runtime; config menyertakannya agar worker membacanya — sampai prompt
 * hook diubah membaca field itu, mengubah persona di panel belum tentu
 * mengubah gaya balasan (dinyatakan jujur di UI).
 */
class KonfigurasiRichard
{
    public const PERSONA_DEFAULT = 'Richard, teman curhat komunitas. Sapa penanya dengan nama depan saja, tanpa @. Kata ganti orang pertama "aku" (tidak pernah "gue/gua/lu"). Jawab singkat, hangat, apa adanya; jangan terdengar seperti AI korporat.';

    // Nada bawaan per grup (JID => instruksi). Kosong: atur per grup di panel.
    private const NADA_DEFAULT = [];

    public function path(): string
    {
        return storage_path('richard-config.json');
    }

    /**
     * @return array{sumber:string,sel:list<array<string,mixed>>,batas:array{per_wake:int},berkas_ada:bool}
     */
    public function baca(): array
    {
        $batasBerkas = $this->bacaBerkas();

        try {
            $baris = RichardConfig::query()->with(['device', 'group'])
                ->orderBy('device_id')->orderBy('group_jid')->get();
        } catch (\Throwable $e) {
            report($e);
            $baris = collect();
        }

        if ($baris->isNotEmpty()) {
            // Sel kapabilitas richard ON tanpa baris config tetap tampil
            // (persona default) supaya tidak ada gerbang menyala yang
            // tak terlihat di halaman ini.
            $kunciAda = $baris->map(fn (RichardConfig $r) => $r->device_id.'|'.$r->group_jid)->all();
            try {
                $kapOn = GroupCapability::query()->with(['device', 'group'])
                    ->where('capability', GroupCapability::RICHARD)
                    ->where('enabled', true)->get()
                    ->reject(fn (GroupCapability $k) => in_array($k->device_id.'|'.$k->group_jid, $kunciAda, true));
            } catch (\Throwable) {
                $kapOn = collect();
            }

            $sel = $baris->map(fn (RichardConfig $r) => $this->selDari(
                (int) $r->device_id,
                $r->device,
                $r->group_jid,
                $r->group,
                (bool) $r->aktif,
                (string) ($r->persona ?? self::PERSONA_DEFAULT),
                (string) ($r->nada ?? (self::NADA_DEFAULT[$r->group_jid] ?? '')),
            ))->all();
            foreach ($kapOn as $k) {
                $sel[] = $this->selDari(
                    (int) $k->device_id, $k->device, $k->group_jid, $k->group,
                    true, self::PERSONA_DEFAULT, self::NADA_DEFAULT[$k->group_jid] ?? '',
                );
            }
            usort($sel, fn ($a, $b) => [$a['device_id'], $a['grup_nama']] <=> [$b['device_id'], $b['grup_nama']]);

            return [
                'sumber' => 'db',
                'sel' => $sel,
                'batas' => ['per_wake' => $batasBerkas['batas']['per_wake']],
                'berkas_ada' => is_file($this->path()),
            ];
        }

        // Fallback berkas beku: sel warisan WA-Asisten × grup Richard lama.
        $device = null;
        try {
            $device = WaDevice::query()->where('nama', GrupKomunitas::tokenAsisten())->first();
        } catch (\Throwable) {
        }
        $sel = [];
        foreach ($batasBerkas['grup'] as $jid => $g) {
            $sel[] = [
                'device_id' => $device?->id ?? 1,
                'device_nama' => $device?->nama ?? GrupKomunitas::tokenAsisten(),
                'device_peran' => $device?->peran ?? 'komunitas',
                'batas_per_jam' => (int) ($device?->batas_richard_per_jam ?? $batasBerkas['batas']['per_jam']),
                'group_jid' => $jid,
                'grup_nama' => $g['nama'],
                'source' => 'own',
                'staging' => false,
                'aktif' => $g['aktif'],
                'persona' => $g['persona'],
                'nada' => $g['nada'],
            ];
        }

        return [
            'sumber' => 'file',
            'sel' => $sel,
            'batas' => ['per_wake' => $batasBerkas['batas']['per_wake']],
            'berkas_ada' => is_file($this->path()),
        ];
    }

    /** @return array<string,mixed> */
    private function selDari(int $deviceId, ?WaDevice $device, string $jid, ?Group $grup, bool $aktif, string $persona, string $nada): array
    {
        return [
            'device_id' => $deviceId,
            'device_nama' => $device?->nama ?? ('#'.$deviceId),
            'device_peran' => $device?->peran ?? 'komunitas',
            'batas_per_jam' => (int) ($device?->batas_richard_per_jam ?? 15),
            'group_jid' => $jid,
            'grup_nama' => $grup?->nama ?? GrupKomunitas::nama()[$jid] ?? $jid,
            'source' => $grup?->source ?? 'own',
            'staging' => (bool) ($grup?->staging ?? false),
            'aktif' => $aktif,
            'persona' => $persona,
            'nada' => $nada,
        ];
    }

    /** Bacaan berkas warisan (fallback beku). */
    private function bacaBerkas(): array
    {
        $mentah = is_file($this->path()) ? json_decode((string) file_get_contents($this->path()), true) : null;
        $mentah = is_array($mentah) ? $mentah : [];

        $grup = [];
        foreach (GrupKomunitas::richard() as $jid) {
            $g = is_array($mentah['grup'][$jid] ?? null) ? $mentah['grup'][$jid] : [];
            $grup[$jid] = [
                'nama' => GrupKomunitas::nama()[$jid] ?? $jid,
                'aktif' => ($g['aktif'] ?? true) !== false,
                'persona' => (string) ($g['persona'] ?? self::PERSONA_DEFAULT),
                'nada' => (string) ($g['nada'] ?? (self::NADA_DEFAULT[$jid] ?? '')),
            ];
        }

        return [
            'grup' => $grup,
            'batas' => [
                'per_wake' => $this->jepit((int) ($mentah['batas']['per_wake'] ?? 3), 1, 10),
                'per_jam' => $this->jepit((int) ($mentah['batas']['per_jam'] ?? 15), 1, 60),
            ],
        ];
    }

    /**
     * Tulis config per sel ke DB (berkas JSON tidak disentuh).
     * Menyalakan sel yang sebelumnya mati = menyalakan kapabilitas
     * richard → hanya Pemilik (guard matriks yang sama). Sel yang
     * device-nya tidak mengikuti grup ditolak.
     *
     * @param  list<array{device_id:int,group_jid:string,aktif:bool,persona:?string,nada:?string}>  $sel
     * @param  array<int,int>  $batasPerJam  device_id => cap/jam
     * @return ?string pesan galat, null bila berhasil
     */
    public function tulis(User $pengguna, array $sel, array $batasPerJam): ?string
    {
        foreach ($sel as $s) {
            $ikut = DB::table('device_groups')
                ->where('device_id', $s['device_id'])
                ->where('group_jid', $s['group_jid'])->exists();
            // Sel warisan fallback berkas: registry bisa saja belum
            // memuatnya; izinkan hanya untuk grup Richard lama device
            // komunitas, selain itu wajib tercatat di registry.
            if (! $ikut && ! in_array($s['group_jid'], GrupKomunitas::richard(), true)) {
                return "Device #{$s['device_id']} tidak tercatat mengikuti grup {$s['group_jid']} — sinkronkan registry dulu. Tidak ada yang disimpan.";
            }
            if ($s['aktif'] && ! $pengguna->adalahPemilik()) {
                $sebelumnya = RichardConfig::query()
                    ->where('device_id', $s['device_id'])
                    ->where('group_jid', $s['group_jid'])->value('aktif');
                $kapSebelumnya = GroupCapability::query()
                    ->where('device_id', $s['device_id'])
                    ->where('group_jid', $s['group_jid'])
                    ->where('capability', GroupCapability::RICHARD)->value('enabled');
                if (! $sebelumnya && ! $kapSebelumnya) {
                    return 'Menyalakan Richard di sel baru hanya boleh Pemilik. Tidak ada yang disimpan.';
                }
            }
        }

        DB::transaction(function () use ($sel, $batasPerJam) {
            foreach ($sel as $s) {
                RichardConfig::query()->updateOrCreate(
                    ['device_id' => $s['device_id'], 'group_jid' => $s['group_jid']],
                    [
                        'aktif' => (bool) $s['aktif'],
                        'persona' => $s['persona'] !== null && $s['persona'] !== '' ? $s['persona'] : null,
                        'nada' => $s['nada'] !== null && $s['nada'] !== '' ? $s['nada'] : null,
                    ],
                );
                // Selaraskan gerbang kapabilitas dengan config.
                GroupCapability::query()->updateOrCreate(
                    ['device_id' => $s['device_id'], 'group_jid' => $s['group_jid'],
                        'capability' => GroupCapability::RICHARD],
                    ['enabled' => (bool) $s['aktif']],
                );
            }
            foreach ($batasPerJam as $deviceId => $cap) {
                WaDevice::query()->where('id', $deviceId)
                    ->update(['batas_richard_per_jam' => $this->jepit((int) $cap, 1, 60)]);
            }
        });

        return null;
    }

    /** Dry-run: konteks yang akan dipakai satu sel, tanpa mengirim apa pun. */
    public function dryRun(int $deviceId, string $jid): string
    {
        $cfg = $this->baca();
        $s = collect($cfg['sel'])->first(
            fn ($x) => $x['device_id'] === $deviceId && $x['group_jid'] === $jid
        );
        if ($s === null) {
            return 'Sel device × grup tidak dikenal.';
        }

        return implode("\n", [
            '=== DRY-RUN RICHARD (tidak ada yang dikirim) ===',
            'Device: '.$s['device_nama'].' (peran '.$s['device_peran'].')',
            'Grup: '.$s['grup_nama'].' ('.$jid.')',
            'Sumber config: '.($cfg['sumber'] === 'db' ? 'DB richard_config' : 'fallback berkas richard-config.json (DB kosong)'),
            'Status sel: '.($s['aktif'] ? 'AKTIF — mention/reply dijawab' : 'NONAKTIF — mention-ai.py melewati sel ini'),
            'Batas: maks '.$cfg['batas']['per_wake'].' balasan per wake (berkas beku), '.$s['batas_per_jam'].' balasan per jam untuk device ini (DB)',
            '',
            'Persona:',
            $s['persona'],
            '',
            'Nada khusus grup:',
            $s['nada'] !== '' ? $s['nada'] : '(tidak ada — nada umum persona)',
            '',
            'Catatan jujur: persona/nada disertakan mention-ai.py di output check (field persona/nada per item).',
            'Prompt hook runtime yang menyusun balasan akhir mungkin masih memakai teks persona hardcode-nya sendiri;',
            'bila begitu, perubahan di sini baru berlaku setelah prompt hook membaca field tersebut.',
        ]);
    }

    private function jepit(int $v, int $min, int $maks): int
    {
        return max($min, min($maks, $v));
    }
}
