<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Pengaturan aplikasi yang bisa diubah dari antarmuka.
 *
 * Semua nilai punya cadangan di `config/whatsapp.php`. Kunci yang belum pernah
 * disimpan akan memakai nilai config itu — jadi memasang fitur ini tidak
 * mengubah perilaku apa pun sampai ada yang benar-benar menyetelnya.
 *
 * Dibaca di jalur panas (tiap perhitungan kuota nomor), jadi di-cache. Cache
 * dibuang setiap kali ada penyimpanan; kalau tidak, angka baru baru berlaku
 * setelah cache kedaluwarsa dan orang menyangka setelannya tidak tersimpan.
 */
class Pengaturan extends Model
{
    protected $table = 'pengaturan';

    protected $primaryKey = 'kunci';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['kunci', 'nilai'];

    private const KUNCI_CACHE = 'pengaturan_semua';

    /** Kuota harian untuk nomor yang BARU ditambahkan. 0 = tanpa batas. */
    public const KUOTA_BAKU = 'kuota_harian_baku';

    /** Nyalakan pemanasan otomatis untuk nomor yang baru ditambahkan. */
    public const WARMUP_OTOMATIS = 'warmup_otomatis';

    /** Batas penuh pemanasan — plafon setelah masa pemanasan selesai. */
    public const WARMUP_TARGET = 'warmup_target';

    /** Cara nomor dipakai: bergiliran satu-satu, atau semuanya sekaligus. */
    public const MODE_KIRIM = 'mode_kirim';

    /** Berapa pesan satu nomor kerjakan dalam satu giliran. 0 = sampai kuotanya habis. */
    public const JATAH_GILIRAN = 'jatah_giliran';

    /** Jeda minimal antar-kirim untuk satu nomor lewat API, dalam detik. */
    public const JEDA_API = 'jeda_api';

    /** Satu nomor bertugas sampai jatahnya habis, baru nomor berikutnya. */
    public const MODE_BERGILIRAN = 'bergiliran';

    /** Semua nomor jalan berbarengan (waktunya tetap disebar). */
    public const MODE_SERENTAK = 'serentak';

    /** @return array<string, string> */
    public static function semua(): array
    {
        return Cache::rememberForever(self::KUNCI_CACHE,
            fn () => self::query()->pluck('nilai', 'kunci')->all());
    }

    public static function angka(string $kunci, int $baku): int
    {
        $nilai = self::semua()[$kunci] ?? null;

        return $nilai === null ? $baku : (int) $nilai;
    }

    public static function boolean(string $kunci, bool $baku): bool
    {
        $nilai = self::semua()[$kunci] ?? null;

        return $nilai === null ? $baku : (bool) (int) $nilai;
    }

    /** @param array<string, mixed> $nilai */
    public static function simpanBanyak(array $nilai): void
    {
        foreach ($nilai as $kunci => $isi) {
            self::updateOrCreate(
                ['kunci' => $kunci],
                ['nilai' => is_bool($isi) ? (string) (int) $isi : (string) $isi],
            );
        }

        Cache::forget(self::KUNCI_CACHE);
    }

    // ---------------------------------------------------------------- pembaca

    public static function kuotaBaku(): int
    {
        return self::angka(self::KUOTA_BAKU, 0);
    }

    public static function warmupOtomatis(): bool
    {
        return self::boolean(self::WARMUP_OTOMATIS, true);
    }

    public static function warmupTarget(): int
    {
        return max(1, self::angka(self::WARMUP_TARGET, (int) config('whatsapp.warmup.target', 50)));
    }

    public static function modeKirim(): string
    {
        $nilai = self::semua()[self::MODE_KIRIM] ?? config('whatsapp.mode_kirim');

        // Nilai asing diperlakukan sebagai bergiliran — yang lebih hati-hati.
        return $nilai === self::MODE_SERENTAK ? self::MODE_SERENTAK : self::MODE_BERGILIRAN;
    }

    public static function bergiliran(): bool
    {
        return self::modeKirim() === self::MODE_BERGILIRAN;
    }

    /**
     * Jeda minimal antar-kirim satu nomor untuk jalur API, dalam detik.
     *
     * Kampanye memakai jeda acak miliknya sendiri (jeda_min/jeda_maks per
     * kampanye). API tidak punya kampanye, jadi remnya diambil dari sini.
     *
     * Bakunya SENGAJA jauh lebih kecil daripada jeda kampanye: pemakaian API
     * umumnya transaksional (kode OTP, notifikasi pesanan) yang memang harus
     * segera sampai, bukan blast ke ribuan nomor. Yang dicegah di sini adalah
     * rentetan tanpa jeda sama sekali — bukan pemakaian yang wajar.
     *
     * Nol berarti MATI. Itu pilihan yang sah untuk nomor khusus transaksional,
     * tapi menghilangkan satu-satunya rem laju per nomor di jalur ini.
     */
    public static function jedaApi(): int
    {
        return max(0, self::angka(self::JEDA_API, (int) config('whatsapp.jeda_api', 5)));
    }

    /**
     * Jatah satu giliran; `null` berarti "sampai kuota harian nomor itu habis".
     */
    public static function jatahGiliran(): ?int
    {
        $nilai = self::angka(self::JATAH_GILIRAN, (int) config('whatsapp.bergiliran.jatah', 0));

        return $nilai > 0 ? $nilai : null;
    }
}
