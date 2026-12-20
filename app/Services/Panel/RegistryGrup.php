<?php

namespace App\Services\Panel;

use App\Models\DeviceGroup;
use App\Models\Group;
use App\Models\GroupCapability;
use App\Models\RichardConfig;
use App\Models\User;
use App\Models\WaDevice;
use App\Services\Mpwa\MpwaClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Registry grup lintas nomor + matriks kapabilitas (multi-nomor Fase 1+2).
 *
 * ATURAN WAJIB (ditegakkan di sini, di server — UI hanya mencerminkan):
 *  1. Kapabilitas tidak pernah menyala otomatis — SATU pengecualian atas
 *     perintah pemilik 2026-12-11: 'listening' (rekam-saja, tanpa tindakan
 *     ke grup) lahir ON khusus device peran prospek, termasuk
 *     grup yang baru di-join. Kapabilitas lain tetap lahir OFF; baris yang
 *     sudah ada (termasuk listening yang dimatikan pemilik) tidak pernah
 *     diubah sinkron registry. MENYALAKAN kapabilitas apa pun lewat panel
 *     = aksi eksplisit Pemilik; Admin (panel_kelola) hanya boleh
 *     MEMATIKAN (arah aman).
 *  2. moderation tidak bisa ON bila device bukan admin di sel itu.
 *  3. member_sync tidak bisa ON untuk grup source=third_party_group.
 *  4. prospect_capture hanya Pemilik, metadata saja (tanpa isi/roster).
 *  5. Sel harus nyata: device tercatat mengikuti grup (device_groups).
 */
class RegistryGrup
{
    /** @return list<array<string,mixed>> device untuk selector/badge */
    public function devices(): array
    {
        try {
            return WaDevice::query()->orderBy('id')->get()
                ->map(fn (WaDevice $d) => self::ringkasDevice($d))->all();
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /** @return array<string,mixed> */
    public static function ringkasDevice(WaDevice $d): array
    {
        return [
            'id' => $d->id,
            'nama' => $d->nama,
            'label' => $d->label ?? $d->nama,
            'nomor' => $d->nomor,
            'peran' => $d->peran ?? 'komunitas',
            'status' => $d->status,
            'enabled' => ($d->enabled ?? true) !== false,
            'batas_richard_per_jam' => (int) ($d->batas_richard_per_jam ?? 15),
        ];
    }

    /**
     * Daftar registry lintas nomor. Bila $deviceId terisi, hanya grup yang
     * diikuti device itu (sel device lain tetap disertakan sebagai badge
     * konteks? TIDAK — filter berarti fokus satu device, matriks sel lain
     * disembunyikan supaya tidak salah klik atas nama device lain).
     *
     * @return list<array<string,mixed>>
     */
    public function daftar(?int $deviceId = null): array
    {
        try {
            $grup = Group::query()
                ->when($deviceId !== null, fn ($q) => $q->whereHas(
                    'deviceGroups',
                    fn ($w) => $w->where('device_id', $deviceId)
                ))
                ->orderByRaw("CASE WHEN source = 'own' THEN 0 ELSE 1 END")
                ->orderBy('nama')
                ->get();
            if ($grup->isEmpty()) {
                return [];
            }

            $jids = $grup->pluck('group_jid')->all();
            $sel = DeviceGroup::query()->with('device')
                ->whereIn('group_jid', $jids)
                ->when($deviceId !== null, fn ($q) => $q->where('device_id', $deviceId))
                ->get()->groupBy('group_jid');
            $kap = GroupCapability::query()
                ->whereIn('group_jid', $jids)
                ->when($deviceId !== null, fn ($q) => $q->where('device_id', $deviceId))
                ->get()
                ->groupBy(fn (GroupCapability $k) => $k->device_id.'|'.$k->group_jid);

            return $grup->map(function (Group $g) use ($sel, $kap) {
                $devices = ($sel[$g->group_jid] ?? collect())
                    ->sortBy('device_id')
                    ->map(function (DeviceGroup $dg) use ($g, $kap) {
                        $baris = $kap[$dg->device_id.'|'.$g->group_jid] ?? collect();
                        $kapabilitas = [];
                        foreach (GroupCapability::SEMUA as $cap) {
                            $kapabilitas[$cap] = (bool) ($baris->firstWhere('capability', $cap)?->enabled ?? false);
                        }

                        return [
                            'device_id' => $dg->device_id,
                            'device_nama' => $dg->device?->nama ?? ('#'.$dg->device_id),
                            'device_peran' => $dg->device?->peran ?? 'komunitas',
                            'device_enabled' => ($dg->device?->enabled ?? true) !== false,
                            'is_admin' => (bool) $dg->is_admin,
                            'last_seen_at' => $dg->last_seen_at?->toIso8601String(),
                            'kapabilitas' => $kapabilitas,
                        ];
                    })->values()->all();

                return [
                    'jid' => $g->group_jid,
                    'nama' => $g->nama ?? $g->group_jid,
                    'source' => $g->source,
                    'staging' => (bool) $g->staging,
                    'peserta' => $g->jumlah_peserta,
                    'devices' => $devices,
                ];
            })->values()->all();
        } catch (\Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * Toggle satu sel kapabilitas. Mengembalikan pesan galat, atau null
     * bila berhasil. Audit ditulis pemanggil (controller) sesudah sukses,
     * dengan device_id eksplisit.
     */
    public function toggleKapabilitas(User $pengguna, int $deviceId, string $jid, string $capability, bool $enabled): ?string
    {
        if (! in_array($capability, GroupCapability::SEMUA, true)) {
            return 'Kapabilitas tidak dikenal.';
        }
        $device = WaDevice::query()->find($deviceId);
        if (! $device) {
            return 'Device tidak ditemukan.';
        }
        $grup = Group::query()->where('group_jid', $jid)->first();
        if (! $grup) {
            return 'Grup tidak ada di registry — sinkronkan registry device dulu.';
        }
        $sel = DeviceGroup::query()
            ->where('device_id', $deviceId)->where('group_jid', $jid)->first();
        if (! $sel) {
            return "{$device->nama} tidak tercatat mengikuti grup ini — sinkronkan registry device itu dulu.";
        }

        if ($enabled) {
            // Menyalakan = Pemilik saja (termasuk prospect_capture).
            if (! $pengguna->adalahPemilik()) {
                return 'Menyalakan kapabilitas hanya boleh Pemilik. Admin hanya boleh mematikan.';
            }
            if ($capability === GroupCapability::MODERATION && ! $sel->is_admin) {
                return "Moderasi tidak bisa dinyalakan: {$device->nama} bukan admin di grup ini, jadi tidak bisa menghapus pesan orang lain. Jadikan admin dulu di WhatsApp, lalu sinkronkan registry.";
            }
            if ($capability === GroupCapability::MEMBER_SYNC && $grup->pihakKetiga()) {
                return 'Sinkron anggota tidak bisa dinyalakan untuk grup pihak ketiga — roster grup orang lain tidak boleh masuk basis komunitas/kontak.';
            }
        }

        DB::transaction(function () use ($deviceId, $jid, $capability, $enabled) {
            GroupCapability::query()->updateOrCreate(
                ['device_id' => $deviceId, 'group_jid' => $jid, 'capability' => $capability],
                ['enabled' => $enabled],
            );
            // Kapabilitas richard dan richard_config.aktif adalah dua sisi
            // gerbang yang sama — jaga tetap selaras supaya halaman
            // Asisten AI dan matriks tidak saling bertentangan.
            if ($capability === GroupCapability::RICHARD) {
                $cfg = RichardConfig::query()
                    ->where('device_id', $deviceId)->where('group_jid', $jid)->first();
                if ($cfg) {
                    $cfg->update(['aktif' => $enabled]);
                } elseif ($enabled) {
                    RichardConfig::query()->create([
                        'device_id' => $deviceId, 'group_jid' => $jid, 'aktif' => true,
                    ]);
                }
            }
        });

        return null;
    }

    /**
     * Klasifikasi grup staging oleh Pemilik: own | third_party_group.
     * Menandai pihak ketiga memaksa member_sync semua device OFF
     * (konsistensi guard 3). Mengembalikan pesan galat atau null.
     */
    public function klasifikasikan(User $pengguna, string $jid, string $source): ?string
    {
        if (! $pengguna->adalahPemilik()) {
            return 'Klasifikasi grup hanya boleh Pemilik.';
        }
        if (! in_array($source, ['own', 'third_party_group'], true)) {
            return 'Klasifikasi tidak dikenal.';
        }
        $grup = Group::query()->where('group_jid', $jid)->first();
        if (! $grup) {
            return 'Grup tidak ada di registry.';
        }
        DB::transaction(function () use ($grup, $jid, $source) {
            $grup->update(['source' => $source, 'staging' => false]);
            if ($source === 'third_party_group') {
                GroupCapability::query()
                    ->where('group_jid', $jid)
                    ->where('capability', GroupCapability::MEMBER_SYNC)
                    ->update(['enabled' => false]);
            }
        });

        return null;
    }

    /**
     * Sinkron registry satu device dari gateway — logika PERSIS
     * danwa-deploy/registry-grup.py: grup baru masuk staging=1
     * source=third_party_group, kapabilitas dibuat OFF (insert-ignore)
     * kecuali listening device prospek yang lahir ON, tidak pernah
     * menyalakan/mematikan baris yang sudah ada,
     * is_admin dari peserta yang phoneNumber-nya = nomor device dan
     * berstatus admin/superadmin.
     *
     * @return array{ok:bool,terlihat:int,baru:int,pesan:?string}
     */
    public function sinkronkan(WaDevice $device, MpwaClient $gerbang): array
    {
        $hasil = $gerbang->daftarGrup($device->nama);
        if (! ($hasil['ok'] ?? false)) {
            return ['ok' => false, 'terlihat' => 0, 'baru' => 0,
                'pesan' => $hasil['pesan'] ?? 'Gerbang tidak menjawab.'];
        }

        $baru = 0;
        $terlihat = 0;
        DB::transaction(function () use ($device, $hasil, &$baru, &$terlihat) {
            foreach ($hasil['grup'] ?? [] as $g) {
                $jid = (string) ($g['id'] ?? '');
                if ($jid === '' || ! str_ends_with($jid, '@g.us')) {
                    continue;
                }
                $terlihat++;
                $nama = isset($g['subject']) && $g['subject'] !== '' ? (string) $g['subject'] : null;
                $size = isset($g['size']) ? (int) $g['size'] : null;

                $ada = Group::query()->where('group_jid', $jid)->first();
                if (! $ada) {
                    Group::query()->create([
                        'group_jid' => $jid, 'nama' => $nama,
                        'source' => 'third_party_group', 'staging' => true,
                        'jumlah_peserta' => $size,
                    ]);
                    $baru++;
                } else {
                    $ada->update([
                        'nama' => $nama ?? $ada->nama,
                        'jumlah_peserta' => $size,
                    ]);
                }

                $isAdmin = false;
                foreach ($g['participants'] ?? [] as $p) {
                    if (! is_array($p)) {
                        continue;
                    }
                    $pn = str_replace('@s.whatsapp.net', '', (string) ($p['phoneNumber'] ?? ''));
                    if ($pn !== '' && $pn === (string) $device->nomor && ! empty($p['admin'])) {
                        $isAdmin = true;
                        break;
                    }
                }
                DeviceGroup::query()->updateOrCreate(
                    ['device_id' => $device->id, 'group_jid' => $jid],
                    ['is_admin' => $isAdmin, 'last_seen_at' => now()],
                );
                // joined_at hanya diisi saat baris lahir (cermin python:
                // ON DUPLICATE KEY tidak menyentuh joined_at).
                DeviceGroup::query()
                    ->where('device_id', $device->id)->where('group_jid', $jid)
                    ->whereNull('joined_at')->update(['joined_at' => now()]);

                foreach (GroupCapability::SEMUA as $cap) {
                    GroupCapability::query()->firstOrCreate(
                        ['device_id' => $device->id, 'group_jid' => $jid, 'capability' => $cap],
                        // Listening lahir ON hanya untuk device prospek
                        // (perintah pemilik 2026-12-11); firstOrCreate
                        // tidak menyentuh baris yang sudah ada.
                        ['enabled' => $cap === GroupCapability::LISTENING
                            && ($device->peran ?? 'komunitas') === 'prospek'],
                    );
                }
            }
        });

        Cache::forget('panel.daftar-grup.'.$device->id);
        Cache::forget('panel.daftar-grup');

        return ['ok' => true, 'terlihat' => $terlihat, 'baru' => $baru, 'pesan' => null];
    }

    /** Sensor nomor peserta grup pihak ketiga: 6282••••1957. */
    public static function sensorNomor(?string $nomor): ?string
    {
        $n = preg_replace('/\D/', '', (string) $nomor) ?? '';
        if ($n === '') {
            return null;
        }
        if (strlen($n) <= 8) {
            return substr($n, 0, 2).'••••';
        }

        return substr($n, 0, 4).'••••'.substr($n, -4);
    }
}
