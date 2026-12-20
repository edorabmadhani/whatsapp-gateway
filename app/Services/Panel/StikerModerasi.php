<?php

namespace App\Services\Panel;

use App\Support\GrupKomunitas;
use Illuminate\Validation\ValidationException;

/**
 * Stiker & laporan anggota (P2, 2026-12-11).
 *
 * Tiga sumber data, semuanya berkas storage bersama panel+gateway:
 *  - Bank hash stiker spam: storage/stiker-bank.json (array base64
 *    fileSha256). Gateway (moderasi.js muatStikerBank) membaca ulang
 *    bila mtime berubah — blokir/lepas dari panel berlaku tanpa restart.
 *    Format TIDAK diubah panel: tetap array string polos, persis yang
 *    ditulis pelajariStiker() di gateway.
 *  - Gambar stiker masuk: storage/stickers/<wa_id>.webp, disimpan
 *    gateway untuk setiap stiker di grup termoderasi (retensi ±300).
 *    Hash gambar = base64(sha256(isi berkas)) — fileSha256 WhatsApp
 *    adalah SHA-256 berkas media aslinya, jadi hash bisa dihitung dari
 *    berkas tersimpan dan dicocokkan ke bank.
 *  - Laporan anggota (+report): storage/report-events.jsonl, ditulis
 *    gateway untuk laporan non-admin yang menunggu tinjauan. Status
 *    tinjauan panel disimpan terpisah di
 *    storage/laporan-anggota-status.json {wa_id:{status,oleh,pada}}
 *    supaya jsonl gateway tidak pernah ditulis panel.
 *
 * "Abaikan" stiker: storage/stiker-abaikan.json {hash:{oleh,pada}} —
 * penanda sudah ditinjau dan dianggap aman; tidak mengubah perilaku
 * gateway (stikernya tetap tidak dihapus karena memang tidak di bank).
 *
 * Panel TIDAK menghapus pesan target laporan dari sini: penghapusan
 * tetap jalur admin grup / +report oleh admin. Yang panel lakukan:
 * meninjau, memblokir hash stikernya, dan menandai status laporan.
 */
class StikerModerasi
{
    public function bankPath(): string
    {
        return storage_path('stiker-bank.json');
    }

    public function dirGambar(): string
    {
        return storage_path('stickers');
    }

    /** @return list<string> hash base64 di bank */
    public function bank(): array
    {
        $isi = is_file($this->bankPath())
            ? json_decode((string) file_get_contents($this->bankPath()), true)
            : null;

        return array_values(array_filter(is_array($isi) ? $isi : [], 'is_string'));
    }

    /** @return array<string,array{oleh:?string,pada:?string}> */
    public function abaikan(): array
    {
        $isi = is_file(storage_path('stiker-abaikan.json'))
            ? json_decode((string) file_get_contents(storage_path('stiker-abaikan.json')), true)
            : null;

        return is_array($isi) ? $isi : [];
    }

    /**
     * Grid gambar stiker tersimpan, terbaru dulu.
     *
     * @return list<array{berkas:string,wa_id:string,ukuran:int,diubah:?string,
     *     hash:string,status:string}>
     */
    public function gambar(int $maks = 120): array
    {
        $dir = $this->dirGambar();
        if (! is_dir($dir)) {
            return [];
        }
        $bank = array_flip($this->bank());
        $abaikan = $this->abaikan();

        $berkas = [];
        foreach (scandir($dir) ?: [] as $nama) {
            if (! preg_match('/^[A-Za-z0-9_-]+\.webp$/', $nama)) {
                continue;
            }
            $path = $dir.'/'.$nama;
            $berkas[] = ['nama' => $nama, 'path' => $path, 'mtime' => (int) filemtime($path)];
        }
        usort($berkas, fn ($a, $z) => $z['mtime'] <=> $a['mtime']);

        $hasil = [];
        foreach (array_slice($berkas, 0, $maks) as $b) {
            $hash = base64_encode(hash_file('sha256', $b['path'], true) ?: '');
            $hasil[] = [
                'berkas' => $b['nama'],
                'wa_id' => pathinfo($b['nama'], PATHINFO_FILENAME),
                'ukuran' => (int) filesize($b['path']),
                'diubah' => date('c', $b['mtime']),
                'hash' => $hash,
                'status' => isset($bank[$hash]) ? 'diblokir' : (isset($abaikan[$hash]) ? 'diabaikan' : 'belum-ditinjau'),
            ];
        }

        return $hasil;
    }

    public function jumlahGambar(): int
    {
        $dir = $this->dirGambar();
        if (! is_dir($dir)) {
            return 0;
        }
        $n = 0;
        foreach (scandir($dir) ?: [] as $nama) {
            if (preg_match('/^[A-Za-z0-9_-]+\.webp$/', $nama)) {
                $n++;
            }
        }

        return $n;
    }

    /** Path gambar untuk disajikan; null bila nama berkas tidak sah/absen. */
    public function pathGambar(string $berkas): ?string
    {
        if (! preg_match('/^[A-Za-z0-9_-]+\.webp$/', $berkas)) {
            return null;
        }
        $path = $this->dirGambar().'/'.$berkas;

        return is_file($path) ? $path : null;
    }

    /** Blokir: masukkan hash ke bank (gateway menghapus stiker ini berikutnya). */
    public function blokir(string $hash): void
    {
        $hash = $this->validasiHash($hash);
        $bank = $this->bank();
        if (! in_array($hash, $bank, true)) {
            $bank[] = $hash;
            $this->tulisBank($bank);
        }
        // Sudah diblokir = tidak lagi "diabaikan".
        $abaikan = $this->abaikan();
        if (isset($abaikan[$hash])) {
            unset($abaikan[$hash]);
            $this->tulisJson('stiker-abaikan.json', $abaikan);
        }
    }

    /** Lepas blokir: keluarkan hash dari bank. */
    public function lepasBlokir(string $hash): void
    {
        $hash = $this->validasiHash($hash);
        $bank = $this->bank();
        $baru = array_values(array_filter($bank, fn ($h) => $h !== $hash));
        if (count($baru) === count($bank)) {
            throw ValidationException::withMessages(['hash' => 'Hash stiker tidak ditemukan di bank.']);
        }
        $this->tulisBank($baru);
    }

    public function tandaiAbaikan(string $hash, ?string $oleh, bool $abaikan = true): void
    {
        $hash = $this->validasiHash($hash);
        $daftar = $this->abaikan();
        if ($abaikan) {
            $daftar[$hash] = ['oleh' => $oleh, 'pada' => now()->toIso8601String()];
        } else {
            unset($daftar[$hash]);
        }
        $this->tulisJson('stiker-abaikan.json', $daftar);
    }

    /**
     * Laporan anggota (+report) terbaru dulu + status tinjauan panel.
     *
     * @return list<array<string,mixed>>
     */
    public function laporan(int $maks = 100): array
    {
        $path = storage_path('report-events.jsonl');
        if (! is_file($path)) {
            return [];
        }
        $status = $this->statusLaporan();
        $baris = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $hasil = [];
        foreach (array_reverse(array_slice($baris, -$maks)) as $b) {
            $e = json_decode($b, true);
            if (! is_array($e)) {
                continue;
            }
            $waId = (string) ($e['wa_id'] ?? '');
            $berkasStiker = isset($e['target_sticker_file'])
                ? basename((string) $e['target_sticker_file'])
                : null;
            $hasil[] = [
                'wa_id' => $waId,
                'waktu' => isset($e['ts']) ? date('c', (int) $e['ts']) : null,
                'grup_jid' => (string) ($e['group'] ?? ''),
                'grup_nama' => GrupKomunitas::nama()[(string) ($e['group'] ?? '')] ?? (string) ($e['group'] ?? ''),
                'pelapor' => (string) ($e['reporter_name'] ?? ''),
                'teks_laporan' => (string) ($e['text'] ?? ''),
                'target_id' => (string) ($e['target_id'] ?? ''),
                'target_pengirim' => (string) ($e['target_sender'] ?? ''),
                'target_teks' => (string) ($e['target_text'] ?? ''),
                'target_stiker_berkas' => $berkasStiker !== null && $this->pathGambar($berkasStiker) !== null
                    ? $berkasStiker : null,
                'target_stiker_hash' => isset($e['target_sticker_hash']) ? (string) $e['target_sticker_hash'] : null,
                'status' => $status[$waId]['status'] ?? 'menunggu',
                'status_oleh' => $status[$waId]['oleh'] ?? null,
                'status_pada' => $status[$waId]['pada'] ?? null,
            ];
        }

        return $hasil;
    }

    public function jumlahLaporan(): int
    {
        $path = storage_path('report-events.jsonl');
        if (! is_file($path)) {
            return 0;
        }

        return count(file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []);
    }

    /** Tandai status tinjauan satu laporan: menunggu|selesai|diabaikan. */
    public function tandaiLaporan(string $waId, string $status, ?string $oleh): void
    {
        if (! preg_match('/^[A-Za-z0-9_-]{1,64}$/', $waId)) {
            throw ValidationException::withMessages(['wa_id' => 'ID laporan tidak sah.']);
        }
        if (! in_array($status, ['menunggu', 'selesai', 'diabaikan'], true)) {
            throw ValidationException::withMessages(['status' => 'Status tidak dikenal.']);
        }
        $semua = $this->statusLaporan();
        if ($status === 'menunggu') {
            unset($semua[$waId]);
        } else {
            $semua[$waId] = ['status' => $status, 'oleh' => $oleh, 'pada' => now()->toIso8601String()];
        }
        $this->tulisJson('laporan-anggota-status.json', $semua);
    }

    /** @return array<string,array{status:string,oleh:?string,pada:?string}> */
    private function statusLaporan(): array
    {
        $isi = is_file(storage_path('laporan-anggota-status.json'))
            ? json_decode((string) file_get_contents(storage_path('laporan-anggota-status.json')), true)
            : null;

        return is_array($isi) ? $isi : [];
    }

    private function validasiHash(string $hash): string
    {
        $hash = trim($hash);
        // fileSha256 = 32 byte SHA-256 dalam base64 (44 char, padding =).
        if (! preg_match('#^[A-Za-z0-9+/]{43}=$#', $hash)) {
            throw ValidationException::withMessages(['hash' => 'Hash stiker tidak sah (harus base64 SHA-256).']);
        }

        return $hash;
    }

    /** @param list<string> $bank */
    private function tulisBank(array $bank): void
    {
        if (is_file($this->bankPath())) {
            $dir = storage_path('bank-backup');
            if (! is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            copy($this->bankPath(), $dir.'/stiker-bank-'.now()->format('Ymd-His').'-'.substr((string) microtime(true), -4).'.json');
        }
        $tmp = $this->bankPath().'.tmp';
        file_put_contents($tmp, json_encode(array_values($bank), JSON_PRETTY_PRINT)."\n", LOCK_EX);
        rename($tmp, $this->bankPath());
    }

    private function tulisJson(string $nama, array $isi): void
    {
        $path = storage_path($nama);
        $tmp = $path.'.tmp';
        file_put_contents($tmp, json_encode($isi, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)."\n", LOCK_EX);
        rename($tmp, $path);
    }
}
