<?php

namespace App\Services\Panel;

use App\Services\Mpwa\MpwaClient;
use App\Support\GrupKomunitas;

/**
 * Trigger manual sinkronisasi anggota (P2, 2026-12-11).
 *
 * Panel tidak bisa menjalankan skrip host (sync-kontak-unreg.py) —
 * token situs anggota komunitas dan akses Google Contacts hidup di host/cron.
 * Mekanisme jujurnya dua bagian:
 *
 *  1. Permintaan antrean: storage/sinkronisasi-trigger.json
 *     {diminta_pada, oleh, status: menunggu|selesai, selesai_pada}.
 *     sync-kontak-unreg.py menandai status 'selesai' sesudah run nyata
 *     berikutnya (cron 04:30). Maks satu permintaan menunggu; panel
 *     menolak permintaan baru selama yang lama masih menunggu dan
 *     berumur < 24 jam (lock), ditambah throttle 1/jam per pengguna
 *     di controller.
 *  2. Bagian yang BISA panel lakukan sekarang: segarkan angka peserta
 *     grup utama dari gateway (backend-getgroups, read-only, tidak
 *     mengirim WhatsApp) dan tulis ke sinkronisasi-status.json
 *     (peserta + peserta_diperbarui_pada) tanpa menyentuh tabel
 *     anggota/timeline milik skrip host.
 *
 * Sinkron kontak Google sendiri tetap hanya terjadi pada run cron
 * host — UI wajib membedakan keduanya.
 */
class TriggerSinkronisasi
{
    public function pathTrigger(): string
    {
        return storage_path('sinkronisasi-trigger.json');
    }

    /** @return ?array{diminta_pada:?string,oleh:?string,status:string,selesai_pada:?string} */
    public function bacaTrigger(): ?array
    {
        if (! is_file($this->pathTrigger())) {
            return null;
        }
        $isi = json_decode((string) file_get_contents($this->pathTrigger()), true);
        if (! is_array($isi)) {
            return null;
        }

        return [
            'diminta_pada' => $isi['diminta_pada'] ?? null,
            'oleh' => $isi['oleh'] ?? null,
            'status' => (string) ($isi['status'] ?? 'menunggu'),
            'selesai_pada' => $isi['selesai_pada'] ?? null,
        ];
    }

    /** Permintaan masih menunggu dan belum kedaluwarsa (24 jam)? */
    public function adaMenunggu(): bool
    {
        $t = $this->bacaTrigger();
        if (! $t || $t['status'] !== 'menunggu' || ! $t['diminta_pada']) {
            return false;
        }

        return strtotime((string) $t['diminta_pada']) > time() - 86400;
    }

    public function tulisPermintaan(string $oleh): void
    {
        $isi = [
            'diminta_pada' => now()->toIso8601String(),
            'oleh' => $oleh,
            'status' => 'menunggu',
            'selesai_pada' => null,
        ];
        $tmp = $this->pathTrigger().'.tmp';
        file_put_contents($tmp, json_encode($isi, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n", LOCK_EX);
        rename($tmp, $this->pathTrigger());
    }

    /**
     * Segarkan angka peserta grup utama dari gateway ke berkas status.
     *
     * @return array{ok:bool,peserta:?int,pesan:?string}
     */
    public function segarkanPeserta(MpwaClient $gerbang): array
    {
        $hasil = $gerbang->daftarGrup(GrupKomunitas::tokenAsisten());
        if (! ($hasil['ok'] ?? false)) {
            return ['ok' => false, 'peserta' => null, 'pesan' => $hasil['pesan'] ?? 'Gerbang tidak menjawab.'];
        }
        $utama = collect($hasil['grup'] ?? [])->firstWhere('id', GrupKomunitas::utama());
        if (! is_array($utama)) {
            return ['ok' => false, 'peserta' => null, 'pesan' => 'Grup utama tidak ditemukan di daftar grup WA-Asisten.'];
        }
        $peserta = isset($utama['size']) ? (int) $utama['size'] : count($utama['participants'] ?? []);

        $path = storage_path('sinkronisasi-status.json');
        $isi = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
        $isi = is_array($isi) ? $isi : [];
        $isi['peserta'] = $peserta;
        $isi['peserta_diperbarui_pada'] = now()->toIso8601String();
        $isi['peserta_sumber'] = 'panel (trigger manual, gateway read-only)';
        $tmp = $path.'.tmp';
        file_put_contents($tmp, json_encode($isi, JSON_UNESCAPED_UNICODE)."\n", LOCK_EX);
        rename($tmp, $path);

        return ['ok' => true, 'peserta' => $peserta, 'pesan' => null];
    }
}
