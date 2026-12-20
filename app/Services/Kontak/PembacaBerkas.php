<?php

namespace App\Services\Kontak;

use Generator;
use OpenSpout\Reader\CSV\Options;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

/**
 * Membaca berkas kontak baris demi baris.
 *
 * Sengaja memakai generator dan pembaca streaming (OpenSpout), bukan memuat
 * seluruh berkas ke memori. Server hanya punya 2,4GB RAM yang dibagi dengan
 * aplikasi lain — daftar 50.000 kontak tidak boleh membuatnya tumbang.
 *
 * Bentuk berkas yang diterima:
 *  - .xlsx  : kolom pertama nama, kolom kedua nomor (atau sebaliknya, dideteksi)
 *  - .csv   : dipisah koma atau titik koma
 *  - .txt   : satu nomor per baris, boleh diikuti nama setelah koma/tab
 */
class PembacaBerkas
{
    /** Kata yang menandakan sebuah baris adalah kepala tabel, bukan data. */
    private const KATA_KEPALA = ['nama', 'name', 'nomor', 'number', 'phone', 'telepon', 'hp', 'wa', 'whatsapp', 'no'];

    /**
     * @return Generator<int, array{nama: ?string, nomor: string}>
     */
    public function baca(string $path, string $ekstensi): Generator
    {
        $baris = match (strtolower($ekstensi)) {
            'xlsx' => $this->bacaXlsx($path),
            'csv' => $this->bacaCsv($path),
            default => $this->bacaTeks($path),
        };

        $pertama = true;

        foreach ($baris as $sel) {
            $sel = array_values(array_map(fn ($s) => trim((string) $s), $sel));

            if ($sel === [] || implode('', $sel) === '') {
                continue;
            }

            // Baris kepala hanya dilewati kalau memang di paling atas.
            if ($pertama) {
                $pertama = false;
                if ($this->barisKepala($sel)) {
                    continue;
                }
            }

            yield $this->petakan($sel);
        }
    }

    /**
     * Tentukan mana kolom nomor dan mana nama.
     *
     * Tidak berasumsi urutannya, karena daftar dari lapangan kadang nomor dulu,
     * kadang nama dulu. Yang dipakai: kolom pertama yang isinya didominasi angka
     * dianggap nomor, sisanya dianggap nama.
     *
     * @param  array<int, string>  $sel
     * @return array{nama: ?string, nomor: string}
     */
    private function petakan(array $sel): array
    {
        $indeksNomor = null;

        foreach ($sel as $i => $isi) {
            $digit = preg_replace('/\D+/', '', $isi) ?? '';
            if (strlen($digit) >= 8) {
                $indeksNomor = $i;
                break;
            }
        }

        if ($indeksNomor === null) {
            // Tidak ada yang mirip nomor — serahkan apa adanya, biar normalisasi
            // yang menolak dengan alasan jelas.
            return ['nama' => $sel[0] ?? null, 'nomor' => $sel[count($sel) - 1] ?? ''];
        }

        $nama = null;
        foreach ($sel as $i => $isi) {
            if ($i !== $indeksNomor && $isi !== '') {
                $nama = $isi;
                break;
            }
        }

        return ['nama' => $nama, 'nomor' => $sel[$indeksNomor]];
    }

    /**
     * @param  array<int, string>  $sel
     */
    private function barisKepala(array $sel): bool
    {
        foreach ($sel as $isi) {
            $bersih = mb_strtolower(trim($isi));
            if ($bersih !== '' && in_array($bersih, self::KATA_KEPALA, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return Generator<int, array<int, string>>
     */
    private function bacaXlsx(string $path): Generator
    {
        $reader = new XlsxReader;
        $reader->open($path);

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    yield array_map(
                        // Nomor yang tersimpan sebagai angka harus dicetak utuh,
                        // bukan dalam notasi ilmiah.
                        fn ($n) => is_float($n) || is_int($n) ? number_format((float) $n, 0, '', '') : (string) $n,
                        $row->toArray()
                    );
                }

                break; // hanya sheet pertama
            }
        } finally {
            $reader->close();
        }
    }

    /**
     * @return Generator<int, array<int, string>>
     */
    private function bacaCsv(string $path): Generator
    {
        // Deteksi pemisah: banyak ekspor Indonesia memakai titik koma.
        $cuplikan = (string) file_get_contents($path, false, null, 0, 4096);
        $pemisah = substr_count($cuplikan, ';') > substr_count($cuplikan, ',') ? ';' : ',';

        // Options di OpenSpout 5 bersifat readonly — nilainya wajib lewat konstruktor.
        $reader = new CsvReader(new Options(FIELD_DELIMITER: $pemisah));
        $reader->open($path);

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    yield array_map(fn ($n) => (string) $n, $row->toArray());
                }
            }
        } finally {
            $reader->close();
        }
    }

    /**
     * @return Generator<int, array<int, string>>
     */
    private function bacaTeks(string $path): Generator
    {
        $handle = fopen($path, 'r');

        if ($handle === false) {
            return;
        }

        try {
            while (($baris = fgets($handle)) !== false) {
                $baris = trim($baris);
                if ($baris === '') {
                    continue;
                }

                // Satu nomor per baris; nama opsional setelah koma, titik koma, atau tab.
                yield preg_split('/[,;\t]/', $baris) ?: [$baris];
            }
        } finally {
            fclose($handle);
        }
    }
}
