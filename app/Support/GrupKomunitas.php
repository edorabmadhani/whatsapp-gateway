<?php

namespace App\Support;

/**
 * FALLBACK TAMPILAN untuk grup komunitas (sejak multi-nomor).
 *
 * Panel utama membaca registry DB (groups/device_groups/
 * group_capabilities lewat RegistryGrup). Daftar di sini hanya cadangan
 * tampilan (nama grup di log/arsip lama, default dry-run, dsb.) dan TIDAK
 * menentukan device aksi grup — aksi panel wajib device eksplisit dari
 * selector. Daftarkan grup baru lewat registry (sinkron per device).
 *
 * Semua nilai dibaca dari config/komunitas.php (.env), supaya tidak ada JID
 * grup nyata yang tertanam di kode:
 *   WA_GRUP_KOMUNITAS   "jid|Nama,jid|Nama"  daftar grup + nama tampil
 *   WA_GRUP_DIMODERASI  "jid,jid"             baku: semua WA_GRUP_KOMUNITAS
 *   WA_GRUP_RICHARD     "jid,jid"             baku: semua kecuali WA_GRUP_TES
 *   WA_GRUP_UTAMA       jid grup utama (laporan harian, arsip, sinkron anggota)
 *   WA_GRUP_CALON       jid grup pengurus (laporan pengurus); baku = utama
 *   WA_GRUP_TES         jid grup uji moderasi (dikecualikan dari statistik)
 *   WA_LID_ASISTEN      LID nomor asisten (mengenali peserta = diri sendiri)
 *   WA_TOKEN_ASISTEN    nama device asisten; baku "WA-Asisten"
 *
 * Ini SALINAN untuk ditampilkan, bukan sumber kebenaran perilaku: moderasi
 * tetap ditentukan gateway (group_capabilities), Richard tetap ditentukan
 * skrip mention di host.
 */
final class GrupKomunitas
{
    /** @return array<string, string> JID => nama tampil */
    public static function nama(): array
    {
        return (array) config('komunitas.grup', []);
    }

    /** @return list<string> grup yang dimoderasi gateway */
    public static function dimoderasi(): array
    {
        $daftar = (array) config('komunitas.dimoderasi', []);

        return $daftar !== [] ? array_values($daftar) : array_keys(self::nama());
    }

    /** @return list<string> grup tempat Richard menjawab mention */
    public static function richard(): array
    {
        $daftar = (array) config('komunitas.richard', []);
        if ($daftar !== []) {
            return array_values($daftar);
        }

        return array_values(array_filter(array_keys(self::nama()), fn ($j) => $j !== self::tes()));
    }

    public static function utama(): string
    {
        return (string) (config('komunitas.utama') ?: (array_key_first(self::nama()) ?? ''));
    }

    public static function calon(): string
    {
        return (string) (config('komunitas.calon') ?: self::utama());
    }

    public static function tes(): string
    {
        return (string) config('komunitas.tes', '');
    }

    public static function namaDari(string $jid): string
    {
        return self::nama()[$jid] ?? $jid;
    }

    public static function lidAsisten(): string
    {
        return (string) config('komunitas.lid_asisten', '');
    }

    public static function tokenAsisten(): string
    {
        return (string) config('komunitas.token_asisten', 'WA-Asisten');
    }
}
