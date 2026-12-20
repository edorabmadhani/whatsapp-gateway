<?php

namespace App\Support;

/**
 * Normalisasi nomor telepon Indonesia ke bentuk yang diterima WhatsApp:
 * kode negara tanpa tanda plus, contoh `628123456789`.
 *
 * Data kontak dari lapangan hampir tidak pernah rapi. Yang biasa ditemui:
 * `0812-3456-789`, `+62 812 3456 789`, `62812345678`, `812345678`,
 * `08123456789 (rumah)`, atau angka yang terbaca Excel sebagai `8.12346E+11`.
 * Semua bentuk itu harus jadi satu nomor yang sama, atau ditolak dengan alasan
 * yang jelas — bukan diam-diam dikirimi pesan ke nomor yang salah.
 */
class NomorIndonesia
{
    /** Panjang nomor nasional setelah kode negara (tanpa 62). */
    private const MIN_DIGIT_NASIONAL = 8;

    private const MAX_DIGIT_NASIONAL = 13;

    /**
     * @return array{nomor: ?string, alasan: ?string}
     *                                                `nomor` terisi kalau sah; kalau tidak, `alasan` menjelaskan kenapa.
     */
    public static function normalisasi(?string $mentah): array
    {
        $asli = trim((string) $mentah);

        if ($asli === '') {
            return self::tolak('Nomor kosong.');
        }

        // Excel kerap mengubah nomor panjang jadi notasi ilmiah. Nilai seperti
        // "8.1234567891E+11" tidak bisa dipulihkan dengan aman — digit terakhir
        // sudah hilang — jadi ditolak, bukan ditebak.
        if (preg_match('/\d[.,]\d+e\+?\d+/i', $asli)) {
            return self::tolak('Terbaca sebagai notasi ilmiah dari Excel — format kolom sebagai teks lalu unggah ulang.');
        }

        // Buang segala pemisah dan keterangan: spasi, strip, titik, kurung, plus.
        $digit = preg_replace('/\D+/', '', $asli) ?? '';

        if ($digit === '') {
            return self::tolak('Tidak mengandung angka.');
        }

        // Angka nol di depan hasil impor teks ("0062...") disederhanakan dulu.
        $digit = preg_replace('/^0+(?=0?62)/', '', $digit) ?? $digit;

        if (str_starts_with($digit, '62')) {
            $nasional = substr($digit, 2);
        } elseif (str_starts_with($digit, '0')) {
            $nasional = ltrim($digit, '0');
        } elseif (str_starts_with($digit, '8')) {
            // Sebagian daftar menyimpan nomor tanpa awalan sama sekali.
            $nasional = $digit;
        } else {
            return self::tolak('Bukan nomor Indonesia (tidak diawali 62, 0, atau 8).');
        }

        if ($nasional === '' || ! str_starts_with($nasional, '8')) {
            return self::tolak('Bukan nomor seluler Indonesia (harus diawali 8 setelah kode negara).');
        }

        $panjang = strlen($nasional);

        if ($panjang < self::MIN_DIGIT_NASIONAL) {
            return self::tolak("Terlalu pendek ({$panjang} digit).");
        }

        if ($panjang > self::MAX_DIGIT_NASIONAL) {
            return self::tolak("Terlalu panjang ({$panjang} digit).");
        }

        return ['nomor' => '62'.$nasional, 'alasan' => null];
    }

    /**
     * Bentuk enak dibaca untuk ditampilkan: 62812... → +62 812-3456-789
     */
    public static function untukTampilan(string $nomor): string
    {
        if (! str_starts_with($nomor, '62')) {
            return $nomor;
        }

        $nasional = substr($nomor, 2);
        $bagian = [substr($nasional, 0, 3), substr($nasional, 3, 4), substr($nasional, 7)];

        return '+62 '.implode('-', array_filter($bagian, fn ($b) => $b !== ''));
    }

    /**
     * @return array{nomor: null, alasan: string}
     */
    private static function tolak(string $alasan): array
    {
        return ['nomor' => null, 'alasan' => $alasan];
    }
}
