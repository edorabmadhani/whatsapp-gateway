<?php

namespace App\Services\Panel;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Jejak audit semua tulis konfigurasi panel (gelombang P1a).
 * Detail disensor sebelum disimpan: kunci mirip rahasia disamarkan,
 * string panjang dipotong. Gagal menulis audit TIDAK boleh menggagalkan
 * aksi utama yang sudah sah — tapi dicatat ke log Laravel.
 */
class AuditPanel
{
    public static function catat(Request $request, string $aksi, ?string $objek = null, array $detail = [], ?int $deviceId = null): void
    {
        try {
            $baris = [
                'user_id' => $request->user()?->id,
                'nama_user' => $request->user()?->name ?? $request->user()?->email,
                'aksi' => mb_substr($aksi, 0, 64),
                'objek' => $objek !== null ? mb_substr($objek, 0, 191) : null,
                'detail_json' => $detail === [] ? null : json_encode(self::sensor($detail), JSON_UNESCAPED_UNICODE),
                'ip' => $request->ip(),
                'created_at' => now(),
            ];
            // Kolom device_id lahir di migrasi multi-nomor; hanya diisi
            // bila aksi memang atas nama satu device eksplisit.
            if ($deviceId !== null) {
                $baris['device_id'] = $deviceId;
            }
            DB::table('audit_panel')->insert($baris);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private static function sensor(mixed $nilai, string $kunci = ''): mixed
    {
        if (preg_match('/token|secret|password|api[_-]?key|authorization|cookie/i', $kunci)) {
            return '•••';
        }
        if (is_array($nilai)) {
            $hasil = [];
            foreach ($nilai as $k => $v) {
                $hasil[$k] = self::sensor($v, (string) $k);
            }

            return $hasil;
        }
        if (is_string($nilai)) {
            $nilai = preg_replace('/\bBearer\s+\S+/i', 'Bearer •••', $nilai) ?? $nilai;

            return mb_strlen($nilai) > 300 ? mb_substr($nilai, 0, 300).'…' : $nilai;
        }

        return $nilai;
    }
}
