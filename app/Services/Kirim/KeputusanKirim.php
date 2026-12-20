<?php

namespace App\Services\Kirim;

use Carbon\CarbonInterface;

/**
 * Hasil pemeriksaan: boleh kirim sekarang atau tidak, dan kalau tidak — kenapa.
 *
 * Alasannya dibawa sebagai kode, bukan kalimat bebas, supaya pemanggil bisa
 * membedakan "tunggu sebentar" (jam kerja, jeda) dari "berhenti" (kuota habis,
 * tidak ada nomor).
 */
final class KeputusanKirim
{
    public const BOLEH = 'boleh';

    public const DI_LUAR_JAM = 'di_luar_jam';

    public const BELUM_WAKTUNYA = 'belum_waktunya';

    public const KUOTA_KAMPANYE_HABIS = 'kuota_kampanye_habis';

    public const TIDAK_ADA_NOMOR = 'tidak_ada_nomor';

    public const SUDAH_DIKIRIM_HARI_INI = 'sudah_dikirim_hari_ini';

    public const BELUM_MULAI = 'belum_mulai';

    private function __construct(
        public readonly bool $boleh,
        public readonly string $alasan,
        public readonly ?string $penjelasan = null,
        public readonly ?CarbonInterface $cobaLagiPada = null,
    ) {}

    public static function boleh(): self
    {
        return new self(true, self::BOLEH);
    }

    public static function tolak(string $alasan, ?string $penjelasan = null, ?CarbonInterface $cobaLagiPada = null): self
    {
        return new self(false, $alasan, $penjelasan, $cobaLagiPada);
    }
}
