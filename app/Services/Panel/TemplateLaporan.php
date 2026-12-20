<?php

namespace App\Services\Panel;

use Illuminate\Validation\ValidationException;

/**
 * Template laporan harian (P2, 2026-12-11).
 *
 * Sumber panel: storage/template-laporan.md — disalin dari
 * danwa-deploy/report-template.md di host pada gelombang ini.
 *
 * BATAS JUJUR: tidak ada skrip host yang membaca berkas template ini;
 * laporan 06:00/12:00 disusun agen cron runtime Muse dari prompt-nya.
 * Mengedit template di panel BELUM mengubah laporan berikutnya sampai
 * prompt cron diarahkan membaca data/storage/template-laporan.md.
 * UI wajib menyatakan itu apa adanya.
 *
 * Template asli tidak memakai placeholder {{...}} — isinya instruksi
 * struktur + contoh verbatim. Placeholder yang ditemukan di isi saat
 * ini didokumentasikan apa adanya oleh placeholder().
 */
class TemplateLaporan
{
    public const MAKS_BYTE = 102400;

    public function path(): string
    {
        return storage_path('template-laporan.md');
    }

    /** @return array{ada:bool,isi:string,diubah:?string,ukuran:int,placeholder:list<string>} */
    public function baca(): array
    {
        if (! is_file($this->path())) {
            return ['ada' => false, 'isi' => '', 'diubah' => null, 'ukuran' => 0, 'placeholder' => []];
        }
        $isi = (string) file_get_contents($this->path());

        return [
            'ada' => true,
            'isi' => $isi,
            'diubah' => date('c', (int) filemtime($this->path())),
            'ukuran' => strlen($isi),
            'placeholder' => $this->placeholder($isi),
        ];
    }

    /** @return list<string> placeholder {{nama}} unik yang ada di isi */
    public function placeholder(string $isi): array
    {
        preg_match_all('/\{\{\s*([A-Za-z0-9_.-]+)\s*\}\}/', $isi, $m);

        return array_values(array_unique($m[1] ?? []));
    }

    /** Simpan + backup versi lama ke storage/template-backup/. */
    public function simpan(string $isi): void
    {
        if (strlen($isi) > self::MAKS_BYTE) {
            throw ValidationException::withMessages(['isi' => 'Template maksimal 100 KB.']);
        }
        if (trim($isi) === '') {
            throw ValidationException::withMessages(['isi' => 'Template tidak boleh kosong.']);
        }
        if (is_file($this->path())) {
            $dir = storage_path('template-backup');
            if (! is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            copy($this->path(), $dir.'/template-laporan-'.now()->format('Ymd-His').'-'.substr((string) microtime(true), -4).'.md');
        }
        $tmp = $this->path().'.tmp';
        file_put_contents($tmp, $isi, LOCK_EX);
        rename($tmp, $this->path());
    }
}
