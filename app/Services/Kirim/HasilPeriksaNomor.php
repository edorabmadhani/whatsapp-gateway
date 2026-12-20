<?php

namespace App\Services\Kirim;

readonly class HasilPeriksaNomor
{
    public function __construct(
        public VonisNomor $vonis,
        public string $pesan,
    ) {}
}
