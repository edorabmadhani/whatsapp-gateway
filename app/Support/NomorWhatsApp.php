<?php

namespace App\Support;

/**
 * Normalisasi nomor WhatsApp dari negara MANA PUN, untuk penautan perangkat.
 *
 * Bedanya dengan [[NomorIndonesia]] dan kenapa keduanya perlu ada:
 *
 *  - Impor kontak menyasar audiens Indonesia. Di sana aturan ketat "harus
 *    nomor seluler Indonesia" bukan batasan, melainkan JARING PENGAMAN: ia
 *    menangkap salah ketik dan kolom yang tertukar sebelum ratusan pesan
 *    terlanjur dikirim ke nomor asing yang keliru.
 *  - Perangkat pengirim tidak punya batasan itu. Nomor WhatsApp yang ditautkan
 *    boleh dari negara mana saja — kenyataannya sistem ini sudah memakai nomor
 *    Brasil (+55) berdampingan dengan nomor Indonesia.
 *
 * Aturan Indonesia TIDAK disalin ke sini. Kalau bentuk masukannya Indonesia,
 * pekerjaannya diserahkan ke NomorIndonesia — supaya tidak pernah ada dua versi
 * aturan Indonesia yang diam-diam berbeda.
 */
class NomorWhatsApp
{
    /**
     * Rentang panjang E.164: kode negara + nomor pelanggan.
     * Standarnya maksimal 15 digit; batas bawah dipasang longgar tapi cukup
     * untuk menolak masukan yang jelas bukan nomor.
     */
    private const MIN_DIGIT = 8;

    private const MAX_DIGIT = 15;

    /**
     * @return array{nomor: ?string, alasan: ?string}
     */
    public static function normalisasi(?string $mentah): array
    {
        $asli = trim((string) $mentah);

        if ($asli === '') {
            return self::tolak('Nomor kosong.');
        }

        if (preg_match('/\d[.,]\d+e\+?\d+/i', $asli)) {
            return self::tolak('Terbaca sebagai notasi ilmiah dari Excel — ketik ulang nomornya sebagai teks.');
        }

        $digit = preg_replace('/\D+/', '', $asli) ?? '';

        if ($digit === '') {
            return self::tolak('Tidak mengandung angka.');
        }

        // Awalan panggilan internasional ditulis bermacam-macam: `+62…`,
        // `0062…`, atau `62…`. Dua bentuk pertama menyatakan SECARA EKSPLISIT
        // bahwa yang menyusul adalah kode negara.
        $ditulisInternasional = str_starts_with($asli, '+') || str_starts_with($digit, '00');

        if (str_starts_with($digit, '00')) {
            $digit = substr($digit, 2);
        }

        // Angka yang diawali 8 itu MENDUA: `8123456789` bisa berarti nomor
        // Indonesia tanpa angka nol di depan, bisa juga nomor Jepang (+81),
        // Korea (+82), atau Cina (+86). Tanda plus yang diketik penggunalah
        // yang memutuskan — tanpa itu, dianggap kebiasaan lokal Indonesia,
        // persis seperti perilaku selama ini.
        $bentukIndonesia = str_starts_with($digit, '62')
            || (! $ditulisInternasional && (str_starts_with($digit, '0') || str_starts_with($digit, '8')));

        if ($bentukIndonesia) {
            return NomorIndonesia::normalisasi($digit);
        }

        $panjang = strlen($digit);

        if ($panjang < self::MIN_DIGIT) {
            return self::tolak("Terlalu pendek ({$panjang} digit) untuk sebuah nomor internasional.");
        }

        if ($panjang > self::MAX_DIGIT) {
            return self::tolak("Terlalu panjang ({$panjang} digit) — maksimal ".self::MAX_DIGIT.' digit termasuk kode negara.');
        }

        // Kode negara tidak diperiksa terhadap daftar resmi: daftarnya berubah,
        // dan WhatsApp sendiri yang akan menolak kalau nomornya tidak ada —
        // kegagalan itu langsung terlihat pengguna saat kode tidak kunjung
        // datang. Menebak-nebak di sini justru menolak nomor yang sah.
        return ['nomor' => $digit, 'alasan' => null];
    }

    /**
     * @return array{nomor: null, alasan: string}
     */
    private static function tolak(string $alasan): array
    {
        return ['nomor' => null, 'alasan' => $alasan];
    }
}
