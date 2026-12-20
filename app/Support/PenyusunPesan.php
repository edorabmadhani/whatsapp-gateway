<?php

namespace App\Support;

/**
 * Menyusun isi pesan akhir untuk satu penerima.
 *
 * Dua hal yang dikerjakan:
 *
 * 1. **Spintax** — `{halo|hai|hi}` dipilih acak. Ini bukan hiasan: mengirim
 *    kalimat yang persis sama ke ratusan nomor adalah pola yang paling mudah
 *    dikenali sebagai blast, dan paling cepat membuat nomor dibatasi.
 *
 * 2. **Penanda** — `{nama}` dan `{nomor}` diganti data penerima.
 *
 * Aturan pembeda: kurung yang isinya mengandung `|` diperlakukan sebagai
 * spintax, selebihnya sebagai penanda. Kurung yang tidak dikenali dibiarkan
 * apa adanya, bukan dihapus — supaya kesalahan ketik terlihat di pratinjau
 * ketimbang diam-diam menghilangkan sebagian kalimat.
 */
class PenyusunPesan
{
    /**
     * @param  array<string, string|null>  $data  penanda => nilai, mis. ['nama' => 'Budi']
     */
    public static function susun(string $template, array $data = []): string
    {
        $hasil = self::acakSpintax($template);

        return self::gantiPenanda($hasil, $data);
    }

    /**
     * Pratinjau yang bisa diulang: memakai pilihan PERTAMA tiap spintax,
     * bukan acak, supaya tampilan tidak berubah-ubah tiap ketikan.
     *
     * @param  array<string, string|null>  $data
     */
    public static function pratinjau(string $template, array $data = []): string
    {
        $hasil = preg_replace_callback(
            '/\{([^{}]*\|[^{}]*)\}/',
            fn ($m) => explode('|', $m[1])[0],
            $template
        ) ?? $template;

        return self::gantiPenanda($hasil, $data);
    }

    /**
     * Berapa banyak variasi kalimat yang mungkin dihasilkan template ini.
     * Dipakai untuk memberi tahu pengguna seberapa beragam pesannya.
     */
    public static function jumlahVariasi(string $template): int
    {
        preg_match_all('/\{([^{}]*\|[^{}]*)\}/', $template, $cocok);

        $total = 1;
        foreach ($cocok[1] as $isi) {
            $total *= max(1, count(explode('|', $isi)));
        }

        return $total;
    }

    /**
     * Beberapa contoh hasil yang BERBEDA satu sama lain.
     *
     * Sekadar memanggil susun() tiga kali sering menghasilkan kalimat kembar
     * (dengan dua pilihan, peluangnya 25%), sehingga pengguna mengira spintax-nya
     * tidak jalan. Di sini diambil lebih banyak lalu disaring yang unik.
     *
     * @param  array<string, string|null>  $data
     * @return array<int, string>
     */
    public static function contohBeragam(string $template, array $data = [], int $jumlah = 3): array
    {
        $unik = [];
        $maks = max($jumlah, min(self::jumlahVariasi($template), $jumlah));

        for ($i = 0; $i < $jumlah * 8 && count($unik) < $maks; $i++) {
            $unik[self::susun($template, $data)] = true;
        }

        return array_slice(array_keys($unik), 0, $jumlah);
    }

    private static function acakSpintax(string $teks): string
    {
        // Dijalankan berulang supaya spintax bersarang ikut terproses.
        $putaran = 0;

        while (str_contains($teks, '|') && $putaran < 10) {
            $sebelum = $teks;

            $teks = preg_replace_callback(
                '/\{([^{}]*\|[^{}]*)\}/',
                function ($m) {
                    $pilihan = explode('|', $m[1]);

                    return $pilihan[array_rand($pilihan)];
                },
                $teks
            ) ?? $teks;

            if ($teks === $sebelum) {
                break;
            }

            $putaran++;
        }

        return $teks;
    }

    /**
     * @param  array<string, string|null>  $data
     */
    private static function gantiPenanda(string $teks, array $data): string
    {
        return preg_replace_callback(
            '/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/',
            function ($m) use ($data) {
                $kunci = strtolower($m[1]);

                // Penanda tak dikenal dibiarkan utuh supaya kelihatan salahnya.
                if (! array_key_exists($kunci, $data)) {
                    return $m[0];
                }

                return (string) ($data[$kunci] ?? '');
            },
            $teks
        ) ?? $teks;
    }
}
