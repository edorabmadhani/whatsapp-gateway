<?php

namespace App\Services\Panel;

use App\Models\GroupCapability;
use App\Models\WaDevice;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Pembaca status nyata stack DANWA untuk halaman Kesehatan Sistem.
 *
 * Semua probe READ-ONLY dan jujur: bila sesuatu tidak terjangkau dari panel
 * (mis. metrik tunnel di host lain), statusnya dikatakan apa adanya, bukan
 * ditebak hijau. Tidak ada probe yang menyentuh sesi WhatsApp — status
 * WA-Asisten dibaca dari berkas status yang ditulis gateway.
 */
class KesehatanSistem
{
    /** Layanan aplikasi di bawah service-loop.sh (pidfile /run/danwa). */
    private const LAYANAN = [
        'gateway' => ['label' => 'Gateway WhatsApp', 'port' => 13715],
        'queue' => ['label' => 'Queue (pekerja antrean)', 'port' => null],
        'proxy' => ['label' => 'Proxy depan', 'port' => 8080],
        'panel' => ['label' => 'Panel web', 'port' => 8081],
    ];

    /** Modul kill switch: berkas storage/panel-killswitch.json, default AKTIF. */
    public const MODUL_KILL_SWITCH = [
        'moderasi' => 'Moderasi grup otomatis',
        'asisten-ai' => 'Richard (mention-AI)',
        'laporan' => 'Laporan terjadwal',
        'sinkronisasi' => 'Sinkronisasi anggota',
    ];

    public function layanan(): array
    {
        $hasil = [];
        foreach (self::LAYANAN as $nama => $cfg) {
            $pidfile = "/run/danwa/{$nama}.child.pid";
            $pid = is_readable($pidfile) ? (int) trim((string) file_get_contents($pidfile)) : 0;
            $hidupPid = $pid > 0 && is_dir("/proc/{$pid}");
            $portTerbuka = $cfg['port'] !== null ? $this->portTerbuka($cfg['port']) : null;

            $hasil[] = [
                'nama' => $nama,
                'label' => $cfg['label'],
                'port' => $cfg['port'],
                'pid' => $pid > 0 ? $pid : null,
                // Hidup = pidfile menunjuk proses nyata; port jadi bukti kedua.
                'hidup' => $hidupPid || $portTerbuka === true,
                'port_terbuka' => $portTerbuka,
                'sejak' => $hidupPid && is_file($pidfile)
                    ? Carbon::createFromTimestamp((int) filemtime($pidfile))->toIso8601String()
                    : null,
            ];
        }

        return $hasil;
    }

    public function database(): array
    {
        try {
            DB::select('select 1');
            $versi = null;
            try {
                $versi = DB::connection()->getPdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);
            } catch (\Throwable) {
            }

            return ['hidup' => true, 'versi' => $versi, 'pesan' => null];
        } catch (\Throwable $e) {
            return ['hidup' => false, 'versi' => null, 'pesan' => mb_substr($e->getMessage(), 0, 200)];
        }
    }

    /**
     * Tunnel Cloudflare: metrik cloudflared di 127.0.0.1:20241 (sehost dengan
     * panel di dalam chroot? cloudflared jalan di chroot yang sama, jadi
     * biasanya terjangkau). Socket mentah, BUKAN Http client — env proxy
     * egress tidak boleh ikut campur untuk alamat lokal.
     */
    public function tunnel(): array
    {
        $mentah = $this->httpLokal(20241, '/metrics');
        if ($mentah === null) {
            return [
                'terjangkau' => false,
                'koneksi' => null,
                'pesan' => 'Metrik cloudflared tidak terjangkau dari panel (127.0.0.1:20241).',
            ];
        }

        $koneksi = null;
        if (preg_match('/^cloudflared_tunnel_ha_connections\s+(\d+(?:\.\d+)?)/m', $mentah, $m)) {
            $koneksi = (int) $m[1];
        }

        return [
            'terjangkau' => true,
            'koneksi' => $koneksi,
            'pesan' => $koneksi === null ? 'Metrik terbaca, tapi ha_connections tidak ditemukan.' : null,
        ];
    }

    /** Status WA-Asisten dari berkas yang ditulis gateway; tanpa menyentuh sesi. */
    public function waAsisten(): array
    {
        return $this->statusDevice('WA-Asisten');
    }

    /** Status satu device dari berkas wa-status/<nama>.json gateway. */
    public function statusDevice(string $nama): array
    {
        // Nama device dari DB; cegah path traversal lewat nama aneh.
        $aman = preg_replace('/[^A-Za-z0-9_-]/', '', $nama) ?? '';
        $path = storage_path('wa-status/'.$aman.'.json');
        if (! is_file($path)) {
            return ['ada' => false, 'state' => null, 'sejak' => null, 'macet' => false, 'catatan' => 'Berkas status belum ada.'];
        }

        $d = json_decode((string) file_get_contents($path), true);
        if (! is_array($d)) {
            return ['ada' => false, 'state' => null, 'sejak' => null, 'macet' => false, 'catatan' => 'Berkas status tidak terbaca.'];
        }

        $state = (string) ($d['state'] ?? 'tidak diketahui');
        $sejak = $d['state_since'] ?? $d['since'] ?? null;
        $macet = false;
        if ($state !== 'connected' && $sejak) {
            try {
                $macet = Carbon::parse($sejak)->lt(now()->subMinutes(30));
            } catch (\Throwable) {
            }
        }

        return [
            'ada' => true,
            'state' => $state,
            'sejak' => $sejak,
            'macet' => $macet,
            'catatan' => (string) ($d['note'] ?? ''),
        ];
    }

    /**
     * Kartu per device (multi-nomor): status koneksi (berkas wa-status
     * gateway, jatuh ke kolom status DB), peran, kill switch otomasi
     * per nomor (wa_devices.enabled), jejak registry/kapabilitas.
     *
     * @return list<array<string,mixed>>
     */
    public function perDevice(): array
    {
        try {
            $devices = WaDevice::query()->orderBy('id')->get();
        } catch (\Throwable $e) {
            report($e);

            return [];
        }

        return $devices->map(function (WaDevice $d) {
            $berkas = $this->statusDevice($d->nama);
            $grup = 0;
            $admin = 0;
            $kapAktif = 0;
            try {
                $grup = $d->deviceGroups()->count();
                $admin = $d->deviceGroups()->where('is_admin', true)->count();
                $kapAktif = GroupCapability::query()
                    ->where('device_id', $d->id)->where('enabled', true)->count();
            } catch (\Throwable) {
            }

            return [
                'id' => $d->id,
                'nama' => $d->nama,
                'label' => $d->label ?? $d->nama,
                'nomor' => $d->nomor,
                'peran' => $d->peran ?? 'komunitas',
                'status_db' => $d->status,
                'state' => $berkas['ada'] ? $berkas['state'] : $d->status,
                'state_sumber' => $berkas['ada'] ? 'berkas wa-status gateway' : 'kolom status DB',
                'sejak' => $berkas['sejak'],
                'macet' => $berkas['macet'],
                'enabled' => ($d->enabled ?? true) !== false,
                'batas_richard_per_jam' => (int) ($d->batas_richard_per_jam ?? 15),
                'jumlah_grup' => $grup,
                'jumlah_admin' => $admin,
                'kapabilitas_aktif' => $kapAktif,
            ];
        })->all();
    }

    /**
     * Kill switch per modul. Sumber: berkas storage/panel-killswitch.json
     * berbentuk {"moderasi": true, ...} (true = modul AKTIF). Berkas belum
     * ada = semua AKTIF. Menulisnya lewat KillSwitch (P1a, aksi:panel_kelola).
     */
    public function killSwitch(): array
    {
        $path = storage_path('panel-killswitch.json');
        $isi = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $isi = is_array($isi) ? $isi : [];

        $hasil = [];
        foreach (self::MODUL_KILL_SWITCH as $kunci => $label) {
            $hasil[] = [
                'kunci' => $kunci,
                'label' => $label,
                'aktif' => array_key_exists($kunci, $isi) ? (bool) $isi[$kunci] : true,
            ];
        }

        return ['modul' => $hasil, 'berkas_ada' => is_file($path)];
    }

    /**
     * Tail log panel + laravel, tersensor, maks 200 baris.
     *
     * @return list<array{sumber:string,baris:string}>
     */
    public function tailLog(?string $level = null, int $maks = 200): array
    {
        $hasil = [];
        foreach (['panel.log', 'laravel.log'] as $berkas) {
            $path = storage_path("logs/{$berkas}");
            if (! is_file($path)) {
                continue;
            }
            foreach ($this->barisTerakhir($path, 400) as $baris) {
                if ($level && stripos($baris, $level) === false) {
                    continue;
                }
                $hasil[] = ['sumber' => $berkas, 'baris' => self::sensorLog($baris)];
            }
        }

        return array_slice($hasil, -$maks);
    }

    /** Sensor pola rahasia umum dari baris log sebelum tampil di panel. */
    public static function sensorLog(string $baris): string
    {
        $baris = preg_replace(
            '/\b(token|secret|password|api[_-]?key|authorization|cookie)\b\s*[:=]\s*\S+/i',
            '$1=•••',
            $baris
        ) ?? $baris;
        $baris = preg_replace('/\bBearer\s+\S+/i', 'Bearer •••', $baris) ?? $baris;
        // Deret heksadesimal/base64 panjang mirip kunci.
        $baris = preg_replace('/\b[A-Za-z0-9_\-]{40,}\b/', '•••', $baris) ?? $baris;

        return mb_strlen($baris) > 400 ? mb_substr($baris, 0, 400).'…' : $baris;
    }

    private function portTerbuka(int $port): bool
    {
        $s = @fsockopen('127.0.0.1', $port, $errno, $errstr, 1.0);
        if ($s === false) {
            return false;
        }
        fclose($s);

        return true;
    }

    private function httpLokal(int $port, string $path): ?string
    {
        $s = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 2.0);
        if ($s === false) {
            return null;
        }
        stream_set_timeout($s, 2);
        fwrite($s, "GET {$path} HTTP/1.0\r\nHost: 127.0.0.1\r\n\r\n");
        $isi = stream_get_contents($s);
        fclose($s);

        return $isi === false || $isi === '' ? null : $isi;
    }

    /** @return list<string> */
    private function barisTerakhir(string $path, int $maks): array
    {
        $ukuran = (int) filesize($path);
        $baca = min($ukuran, 256 * 1024);
        $f = fopen($path, 'rb');
        if ($f === false) {
            return [];
        }
        fseek($f, $ukuran - $baca);
        $isi = (string) stream_get_contents($f);
        fclose($f);

        $baris = array_values(array_filter(explode("\n", $isi), fn ($b) => trim($b) !== ''));

        return array_slice($baris, -$maks);
    }
}
