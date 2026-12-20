<?php

namespace App\Services\Panel;

use Illuminate\Validation\ValidationException;

/**
 * Bank kata & domain moderasi (gateway/server/lib/moderasi-data.json).
 *
 * Format entri sejak P1a: {"nilai": "...", "aktif": bool, "sumber": "..."}.
 * Format lama (string polos) tetap dibaca sebagai aktif+manual — moderasi.js
 * dan moderasi-belajar.py diajari kedua bentuk. Entri nonaktif tetap
 * tercatat (soft-disable) dan diabaikan detektor.
 *
 * Setiap tulis: backup berkas lama ke storage/bank-backup/ lalu tulis
 * atomik (tmp + rename). Gateway memantau mtime berkas (cek maks 1x/30dtk)
 * dan memuat ulang sendiri — tanpa restart.
 */
class BankModerasi
{
    public const JENIS = ['domain' => 'domain_persis', 'frasa' => 'frasa_kuat'];

    public function path(): string
    {
        return base_path('gateway/server/lib/moderasi-data.json');
    }

    /** @return array{domain:list<array{nilai:string,aktif:bool,sumber:string}>,frasa:list<array{nilai:string,aktif:bool,sumber:string}>,keterangan:?string} */
    public function baca(): array
    {
        $mentah = is_file($this->path()) ? json_decode((string) file_get_contents($this->path()), true) : null;
        $mentah = is_array($mentah) ? $mentah : [];

        return [
            'domain' => $this->normalisasi($mentah['domain_persis'] ?? []),
            'frasa' => $this->normalisasi($mentah['frasa_kuat'] ?? []),
            'keterangan' => isset($mentah['keterangan']) ? (string) $mentah['keterangan'] : null,
        ];
    }

    /** @return list<string> semua nilai (aktif maupun nonaktif) satu jenis */
    public function nilai(string $jenis): array
    {
        return array_column($this->baca()[$jenis] ?? [], 'nilai');
    }

    public function tambah(string $jenis, string $nilai, string $sumber = 'manual'): array
    {
        $nilai = $this->validasi($jenis, $nilai);
        $bank = $this->baca();
        foreach ($bank[$jenis] as $e) {
            if ($e['nilai'] === $nilai) {
                throw ValidationException::withMessages(['nilai' => "Entri \"{$nilai}\" sudah ada di bank (".($e['aktif'] ? 'aktif' : 'nonaktif').').']);
            }
        }
        $bank[$jenis][] = ['nilai' => $nilai, 'aktif' => true, 'sumber' => $sumber];
        $this->tulis($bank);

        return ['nilai' => $nilai, 'aktif' => true, 'sumber' => $sumber];
    }

    public function aturAktif(string $jenis, string $nilai, bool $aktif): void
    {
        $bank = $this->baca();
        $ketemu = false;
        foreach ($bank[$jenis] as &$e) {
            if ($e['nilai'] === $nilai) {
                $e['aktif'] = $aktif;
                $ketemu = true;
            }
        }
        unset($e);
        if (! $ketemu) {
            throw ValidationException::withMessages(['nilai' => "Entri \"{$nilai}\" tidak ditemukan di bank."]);
        }
        $this->tulis($bank);
    }

    public function hapus(string $jenis, string $nilai): void
    {
        $bank = $this->baca();
        $sebelum = count($bank[$jenis]);
        $bank[$jenis] = array_values(array_filter($bank[$jenis], fn ($e) => $e['nilai'] !== $nilai));
        if (count($bank[$jenis]) === $sebelum) {
            throw ValidationException::withMessages(['nilai' => "Entri \"{$nilai}\" tidak ditemukan di bank."]);
        }
        $this->tulis($bank);
    }

    /** Validasi + normalisasi nilai; melempar ValidationException bila buruk. */
    public function validasi(string $jenis, string $nilai): string
    {
        $nilai = mb_strtolower(trim($nilai));
        if ($jenis === 'domain') {
            // Hostname saja: tanpa skema, path, port, atau www. di depan boleh
            // dibuang supaya cocok dengan cara detektor mengekstrak domain.
            $nilai = preg_replace('#^https?://#', '', $nilai) ?? $nilai;
            $nilai = explode('/', $nilai)[0];
            $nilai = preg_replace('/^www\./', '', $nilai) ?? $nilai;
            if (! preg_match('/^(?=.{4,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}$/', $nilai)) {
                throw ValidationException::withMessages(['nilai' => 'Domain harus hostname valid, mis. contoh-judol.com (tanpa http:// dan tanpa path).']);
            }
        } elseif ($jenis === 'frasa') {
            $nilai = preg_replace('/\s+/', ' ', $nilai) ?? $nilai;
            $panjang = mb_strlen($nilai);
            if ($panjang < 2 || $panjang > 80) {
                throw ValidationException::withMessages(['nilai' => 'Frasa harus 2–80 karakter.']);
            }
        } else {
            throw ValidationException::withMessages(['jenis' => 'Jenis tidak dikenal.']);
        }

        return $nilai;
    }

    /** @return list<array{nilai:string,aktif:bool,sumber:string}> */
    private function normalisasi(mixed $daftar): array
    {
        $hasil = [];
        foreach (is_array($daftar) ? $daftar : [] as $e) {
            if (is_string($e) && trim($e) !== '') {
                $hasil[] = ['nilai' => mb_strtolower(trim($e)), 'aktif' => true, 'sumber' => 'manual'];
            } elseif (is_array($e) && isset($e['nilai']) && trim((string) $e['nilai']) !== '') {
                $hasil[] = [
                    'nilai' => mb_strtolower(trim((string) $e['nilai'])),
                    'aktif' => ($e['aktif'] ?? true) !== false,
                    'sumber' => (string) ($e['sumber'] ?? 'manual'),
                ];
            }
        }
        usort($hasil, fn ($a, $b) => strcmp($a['nilai'], $b['nilai']));

        return $hasil;
    }

    private function tulis(array $bank): void
    {
        $path = $this->path();
        // Backup berkas lama tiap tulis.
        if (is_file($path)) {
            $dir = storage_path('bank-backup');
            if (! is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            copy($path, $dir.'/moderasi-data-'.now()->format('Ymd-His').'-'.substr((string) microtime(true), -4).'.json');
        }

        $isi = [
            'domain_persis' => $this->urut($bank['domain']),
            'frasa_kuat' => $this->urut($bank['frasa']),
            'keterangan' => $bank['keterangan']
                ?? 'Bank data moderasi grup. Entri {nilai, aktif, sumber}; string polos = aktif/manual (format lama). Gateway memuat ulang otomatis ≤30 detik setelah berkas berubah.',
        ];
        $tmp = $path.'.tmp';
        file_put_contents($tmp, json_encode($isi, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n", LOCK_EX);
        rename($tmp, $path);
    }

    private function urut(array $daftar): array
    {
        usort($daftar, fn ($a, $b) => strcmp($a['nilai'], $b['nilai']));

        return array_values($daftar);
    }
}
