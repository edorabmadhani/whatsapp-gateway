<?php

namespace App\Services\Panel;

use App\Support\GrupKomunitas;
use Illuminate\Validation\ValidationException;

/**
 * Pengaturan deteksi moderasi per grup (P2, 2026-12-11).
 *
 * Berkas: storage/deteksi-config.json, dibaca gateway
 * (gateway/server/lib/moderasi.js deteksiAktif/adminDikecualikan, cache
 * mtime cek maks 1x/5dtk). Berkas absen/rusak = perilaku lama persis:
 * semua kategori aktif di semua grup termoderasi, admin dikecualikan.
 *
 * Bentuk berkas:
 *   {"versi":1,"admin_dikecualikan":true,
 *    "grup":{"<jid>":{"judol":true,"porno":true,"vulgar":true,
 *                     "scam":true,"stiker":true,"tag-story":true}}}
 *
 * Yang TIDAK bisa diubah dari sini (keputusan pemilik): ambang strict
 * detektor (kata lemah tunggal tanpa tautan tidak menghapus). Toggle
 * hanya menyalakan/mematikan kategori per grup.
 *
 * Kategori 'vulgar' dipisah dari 'porno' di moderasi.js pada gelombang
 * ini (sebelumnya istilah vulgar seksual tercatat kategori porno).
 * 'tag-story' eksperimental: deteksinya belum pernah terbukti menyala
 * pada kasus nyata pertama (2026-12-09) — toggle-nya nyata, tapi
 * kemampuannya mendeteksi belum terbukti.
 */
class KonfigurasiDeteksi
{
    /** @var list<string> */
    public const KATEGORI = ['judol', 'porno', 'vulgar', 'scam', 'stiker', 'tag-story'];

    public const LABEL = [
        'judol' => 'Judol',
        'porno' => 'Porno',
        'vulgar' => 'Vulgar',
        'scam' => 'Scam / penipuan',
        'stiker' => 'Stiker spam (hash)',
        'tag-story' => 'Tag grup di story (eksperimental)',
    ];

    public function path(): string
    {
        return storage_path('deteksi-config.json');
    }

    /**
     * Konfigurasi efektif (default digabung isi berkas).
     *
     * @return array{admin_dikecualikan:bool,berkas_ada:bool,
     *     grup:list<array{jid:string,nama:string,kategori:array<string,bool>}>}
     */
    public function baca(): array
    {
        $mentah = is_file($this->path())
            ? json_decode((string) file_get_contents($this->path()), true)
            : null;
        $mentah = is_array($mentah) ? $mentah : [];

        $grup = [];
        foreach (GrupKomunitas::dimoderasi() as $jid) {
            $kategori = [];
            foreach (self::KATEGORI as $k) {
                $nilai = $mentah['grup'][$jid][$k] ?? true;
                $kategori[$k] = $nilai !== false;
            }
            $grup[] = [
                'jid' => $jid,
                'nama' => GrupKomunitas::nama()[$jid] ?? $jid,
                'kategori' => $kategori,
            ];
        }

        return [
            'admin_dikecualikan' => ($mentah['admin_dikecualikan'] ?? true) !== false,
            'berkas_ada' => is_file($this->path()),
            'grup' => $grup,
        ];
    }

    /** Toggle satu kategori di satu grup. */
    public function aturKategori(string $jid, string $kategori, bool $aktif): void
    {
        if (! in_array($jid, GrupKomunitas::dimoderasi(), true)) {
            throw ValidationException::withMessages(['jid' => 'Grup tidak dikenal / tidak termoderasi.']);
        }
        if (! in_array($kategori, self::KATEGORI, true)) {
            throw ValidationException::withMessages(['kategori' => 'Kategori tidak dikenal.']);
        }

        $isi = $this->mentah();
        $isi['grup'][$jid][$kategori] = $aktif;
        $this->tulis($isi);
    }

    /** Toggle pengecualian admin (global semua grup termoderasi). */
    public function aturAdminDikecualikan(bool $dikecualikan): void
    {
        $isi = $this->mentah();
        $isi['admin_dikecualikan'] = $dikecualikan;
        $this->tulis($isi);
    }

    /** Isi berkas apa adanya (untuk ditulis ulang tanpa menghilangkan kunci lain). */
    private function mentah(): array
    {
        $mentah = is_file($this->path())
            ? json_decode((string) file_get_contents($this->path()), true)
            : null;
        $mentah = is_array($mentah) ? $mentah : [];
        $mentah['versi'] = 1;
        if (! isset($mentah['grup']) || ! is_array($mentah['grup'])) {
            $mentah['grup'] = [];
        }

        return $mentah;
    }

    private function tulis(array $isi): void
    {
        // Backup versi lama tiap tulis, pola sama dengan bank moderasi.
        if (is_file($this->path())) {
            $dir = storage_path('deteksi-backup');
            if (! is_dir($dir)) {
                mkdir($dir, 0775, true);
            }
            copy($this->path(), $dir.'/deteksi-config-'.now()->format('Ymd-His').'-'.substr((string) microtime(true), -4).'.json');
        }
        $tmp = $this->path().'.tmp';
        file_put_contents($tmp, json_encode($isi, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n", LOCK_EX);
        rename($tmp, $this->path());
    }
}
