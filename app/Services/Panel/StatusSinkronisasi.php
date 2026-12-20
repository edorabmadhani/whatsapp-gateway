<?php

namespace App\Services\Panel;

/**
 * Status sinkronisasi anggota dari storage/sinkronisasi-status.json,
 * ditulis skrip host sync-kontak-unreg.py tiap run nyata (P1b).
 * Panel hanya membaca — token situs anggota komunitas tidak pernah masuk panel/berkas
 * ini, dan nomor anggota sudah tersensor sejak ditulis skrip host.
 */
class StatusSinkronisasi
{
    public function path(): string
    {
        return storage_path('sinkronisasi-status.json');
    }

    /** @return array{ada:bool,data:?array} */
    public function baca(): array
    {
        if (! is_file($this->path())) {
            return ['ada' => false, 'data' => null];
        }
        $isi = json_decode((string) file_get_contents($this->path()), true);

        return ['ada' => is_array($isi), 'data' => is_array($isi) ? $isi : null];
    }
}
