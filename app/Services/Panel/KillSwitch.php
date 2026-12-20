<?php

namespace App\Services\Panel;

/**
 * Kill switch modul: storage/panel-killswitch.json {modul: bool},
 * true = AKTIF. Berkas absen/rusak = semua AKTIF (default aman:
 * moderasi & Richard tidak mati karena berkas hilang).
 *
 * Penegakan: moderasi → gateway membaca berkas yang sama dari
 * /app/storage (moderasi.js moderasiAktif, cache mtime); asisten-ai →
 * mention-ai.py check mengembalikan kosong; laporan + sinkronisasi →
 * skrip host membaca berkas yang sama lewat gerbang_panel.py sebelum
 * posting/sinkron (P1b).
 */
class KillSwitch
{
    public function path(): string
    {
        return storage_path('panel-killswitch.json');
    }

    /** @return array<string,bool> */
    public function baca(): array
    {
        $isi = is_file($this->path()) ? json_decode((string) file_get_contents($this->path()), true) : null;
        $isi = is_array($isi) ? $isi : [];
        $hasil = [];
        foreach (array_keys(KesehatanSistem::MODUL_KILL_SWITCH) as $kunci) {
            $hasil[$kunci] = array_key_exists($kunci, $isi) ? (bool) $isi[$kunci] : true;
        }

        return $hasil;
    }

    public function atur(string $modul, bool $aktif): void
    {
        $isi = $this->baca();
        $isi[$modul] = $aktif;
        $tmp = $this->path().'.tmp';
        file_put_contents($tmp, json_encode($isi, JSON_PRETTY_PRINT)."\n", LOCK_EX);
        rename($tmp, $this->path());
    }
}
