<?php

namespace App\Services\Panel;

use App\Models\JadwalLaporan;
use App\Support\GrupKomunitas;

/**
 * Definisi job terjadwal + toggle aktif (P1b).
 *
 * DUAL-READ (multi-nomor 2026-12-11): sumber utama tabel jadwal_laporan
 * (per device); definisi bawaan di bawah melengkapi field yang tidak ada
 * di DB (jenis/skrip/ditegakkan) dan menjadi fallback utuh bila tabel
 * kosong/tidak terbaca. Toggle menulis ke DB bila baris job ada di sana,
 * selain itu ke berkas laporan-config.json seperti sebelumnya.
 *
 * SUMBER KEBENARAN JADWAL adalah cron runtime Muse — panel TIDAK bisa
 * membaca apalagi mengubah jamnya. Berkas storage/laporan-config.json
 * hanya menyimpan definisi job (untuk ditampilkan) + toggle aktif yang
 * benar-benar ditegakkan skrip host lewat gerbang_panel.py sebelum
 * posting. Jam di sini informasi; mengubah jam = lewat chat/cron.
 * Rem darurat semua laporan = kill switch 'laporan' di Kesehatan Sistem.
 */
class KonfigurasiLaporan
{
    public function path(): string
    {
        return storage_path('laporan-config.json');
    }

    /**
     * Definisi bawaan = jadwal yang berjalan sekarang (2026-12-11).
     * 'ditegakkan' false hanya untuk sinkron-kontak: cron 04:00 dijalankan
     * agen Muse langsung ke Google Contacts, belum ada skrip host tunggal
     * yang bisa membaca toggle — toggle-nya dinonaktifkan di UI, jujur.
     *
     * @return list<array<string,mixed>>
     */
    public static function bawaan(): array
    {
        $utama = GrupKomunitas::utama();
        $calon = GrupKomunitas::calon();

        return [
            ['id' => 'laporan-harian', 'nama' => 'Laporan harian grup utama', 'jadwal' => 'Setiap hari 06:00 WIB',
                'tujuan_jid' => $utama, 'tujuan' => GrupKomunitas::namaDari($utama), 'posting_otomatis' => true,
                'jenis' => 'laporan', 'skrip' => 'mention-ai.py kirim', 'ditegakkan' => true],
            ['id' => 'rekap-siang', 'nama' => 'Rekap siang grup utama', 'jadwal' => 'Setiap hari 12:00 WIB',
                'tujuan_jid' => $utama, 'tujuan' => GrupKomunitas::namaDari($utama), 'posting_otomatis' => true,
                'jenis' => 'laporan', 'skrip' => 'mention-ai.py kirim', 'ditegakkan' => true],
            ['id' => 'pengurus-pagi', 'nama' => 'Laporan pagi pengurus', 'jadwal' => 'Setiap hari 06:30 WIB',
                'tujuan_jid' => $calon, 'tujuan' => GrupKomunitas::namaDari($calon), 'posting_otomatis' => true,
                'jenis' => 'laporan', 'skrip' => 'pengurus-report.py send', 'ditegakkan' => true],
            ['id' => 'pengurus-hitung-mundur', 'nama' => 'Hitung mundur acara pengurus', 'jadwal' => 'Setiap hari 09:00 WIB (hanya bila acara 0–3 hari lagi)',
                'tujuan_jid' => $calon, 'tujuan' => GrupKomunitas::namaDari($calon), 'posting_otomatis' => true,
                'jenis' => 'laporan', 'skrip' => 'pengurus-report.py send', 'ditegakkan' => true],
            ['id' => 'pengurus-mingguan', 'nama' => 'Laporan mingguan pengurus', 'jadwal' => 'Senin 08:00 WIB',
                'tujuan_jid' => $calon, 'tujuan' => GrupKomunitas::namaDari($calon), 'posting_otomatis' => true,
                'jenis' => 'laporan', 'skrip' => 'pengurus-report.py send', 'ditegakkan' => true],
            ['id' => 'starter', 'nama' => 'Conversation starter (pancing obrolan)', 'jadwal' => 'Cek tiap 15 menit, 08:00–21:00 WIB, maks 3/hari, hanya bila grup sepi ≥120 menit',
                'tujuan_jid' => $utama, 'tujuan' => GrupKomunitas::namaDari($utama), 'posting_otomatis' => true,
                'jenis' => 'laporan', 'skrip' => 'starter-check.py send', 'ditegakkan' => true],
            ['id' => 'moderasi-belajar', 'nama' => 'Moderasi belajar (Tier A/B)', 'jadwal' => 'Setiap hari 07:15 WIB',
                'tujuan_jid' => null, 'tujuan' => 'Bank moderasi (bukan posting grup)', 'posting_otomatis' => false,
                'jenis' => 'moderasi', 'skrip' => 'moderasi-belajar.py auto/usulan', 'ditegakkan' => true],
            ['id' => 'sinkron-kontak', 'nama' => 'Sinkron kontak anggota terdaftar', 'jadwal' => 'Setiap hari 04:00 WIB',
                'tujuan_jid' => null, 'tujuan' => 'Google Contacts', 'posting_otomatis' => false,
                'jenis' => 'sinkronisasi', 'skrip' => 'cron agen Muse (tanpa skrip host tunggal)', 'ditegakkan' => false],
            ['id' => 'sinkron-unreg', 'nama' => 'Sinkron kontak unreg grup utama', 'jadwal' => 'Setiap hari 04:30 WIB',
                'tujuan_jid' => null, 'tujuan' => 'Google Contacts', 'posting_otomatis' => false,
                'jenis' => 'sinkronisasi', 'skrip' => 'sync-kontak-unreg.py', 'ditegakkan' => true],
        ];
    }

    /** @return array{job:list<array<string,mixed>>,berkas_ada:bool,sumber:string} */
    public function baca(): array
    {
        $isi = is_file($this->path()) ? json_decode((string) file_get_contents($this->path()), true) : null;
        $tersimpan = is_array($isi) && is_array($isi['job'] ?? null) ? $isi['job'] : [];

        try {
            $db = JadwalLaporan::query()->with('device')->orderBy('id')->get();
        } catch (\Throwable $e) {
            report($e);
            $db = collect();
        }

        if ($db->isNotEmpty()) {
            $bawaan = collect(self::bawaan())->keyBy('id');
            $job = $db->map(function (JadwalLaporan $r) use ($bawaan) {
                $b = $bawaan[$r->job_key] ?? [];

                return [
                    'id' => $r->job_key,
                    'nama' => $r->nama,
                    'jadwal' => $r->jadwal ?? ($b['jadwal'] ?? '—'),
                    'tujuan_jid' => $r->tujuan_jid ?? ($b['tujuan_jid'] ?? null),
                    'tujuan' => $r->tujuan ?? ($b['tujuan'] ?? '—'),
                    'posting_otomatis' => (bool) $r->posting_otomatis,
                    'jenis' => $b['jenis'] ?? 'laporan',
                    'skrip' => $b['skrip'] ?? '—',
                    // Job DB tanpa definisi bawaan: toggle tersimpan tapi
                    // penegakan skrip host belum dikenal panel — jujur.
                    'ditegakkan' => $b['ditegakkan'] ?? false,
                    'aktif' => (bool) $r->aktif,
                    'device_id' => $r->device_id,
                    'device_nama' => $r->device?->nama,
                    'device_peran' => $r->device?->peran,
                ];
            })->all();

            return ['job' => $job, 'berkas_ada' => is_file($this->path()), 'sumber' => 'db'];
        }

        $job = array_map(function (array $j) use ($tersimpan) {
            $j['aktif'] = ($tersimpan[$j['id']]['aktif'] ?? true) !== false;
            $j['device_id'] = null;
            $j['device_nama'] = null;
            $j['device_peran'] = null;

            return $j;
        }, self::bawaan());

        return ['job' => $job, 'berkas_ada' => is_file($this->path()), 'sumber' => 'file'];
    }

    /** Device pemilik satu job (untuk audit/kirim ulang), null bila tak dikenal. */
    public function deviceJob(string $id): ?int
    {
        try {
            $v = JadwalLaporan::query()->where('job_key', $id)->value('device_id');

            return $v !== null ? (int) $v : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public function aturAktif(string $id, bool $aktif): bool
    {
        $dikenal = collect(self::bawaan())->firstWhere('id', $id);
        if (! $dikenal || ! $dikenal['ditegakkan']) {
            return false;
        }
        // Dual-read: baris DB menang; berkas hanya fallback job tanpa baris.
        try {
            $baris = JadwalLaporan::query()->where('job_key', $id)->first();
            if ($baris) {
                $baris->update(['aktif' => $aktif]);

                return true;
            }
        } catch (\Throwable $e) {
            report($e);
        }
        $isi = is_file($this->path()) ? json_decode((string) file_get_contents($this->path()), true) : null;
        $isi = is_array($isi) ? $isi : [];
        $isi['job'] = is_array($isi['job'] ?? null) ? $isi['job'] : [];
        // Simpan definisi ringkas + toggle, supaya berkas bisa dibaca manusia
        // dan skrip host cukup membaca job.<id>.aktif.
        foreach (self::bawaan() as $j) {
            $isi['job'][$j['id']] = array_merge($isi['job'][$j['id']] ?? [], [
                'nama' => $j['nama'], 'jadwal' => $j['jadwal'], 'tujuan' => $j['tujuan'],
                'posting_otomatis' => $j['posting_otomatis'],
            ]);
        }
        $isi['job'][$id]['aktif'] = $aktif;
        $tmp = $this->path().'.tmp';
        file_put_contents($tmp, json_encode($isi, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n", LOCK_EX);
        rename($tmp, $this->path());

        return true;
    }
}
