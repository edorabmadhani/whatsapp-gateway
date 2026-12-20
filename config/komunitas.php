<?php

/*
 * Grup komunitas yang dikenal panel (lihat App\Support\GrupKomunitas).
 * Semua opsional; kosong = fitur tampilan grup komunitas tidak punya cadangan.
 */

$daftar = static fn (?string $v): array => array_values(array_filter(array_map('trim', explode(',', (string) $v))));

$grup = [];
foreach ($daftar(env('WA_GRUP_KOMUNITAS')) as $item) {
    [$jid, $nama] = array_pad(explode('|', $item, 2), 2, null);
    $jid = trim((string) $jid);
    if ($jid !== '') {
        $grup[$jid] = trim((string) ($nama ?? '')) ?: $jid;
    }
}

return [
    'grup' => $grup,
    'dimoderasi' => $daftar(env('WA_GRUP_DIMODERASI')),
    'richard' => $daftar(env('WA_GRUP_RICHARD')),
    'utama' => env('WA_GRUP_UTAMA', ''),
    'calon' => env('WA_GRUP_CALON', ''),
    'tes' => env('WA_GRUP_TES', ''),
    'lid_asisten' => env('WA_LID_ASISTEN', ''),
    'token_asisten' => env('WA_TOKEN_ASISTEN', 'WA-Asisten'),
    // Domain yang tidak pernah dianggap spam oleh moderasi (selain bawaan).
    'domain_terpercaya' => $daftar(env('WA_DOMAIN_TERPERCAYA')),
];
