<?php

namespace App\Services\Kirim;

use App\Models\Kampanye;
use App\Models\WaDevice;
use App\Models\WaSendLog;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Penentu boleh-tidaknya satu pengiriman berjalan SEKARANG.
 *
 * Urutan pemeriksaan sengaja dari yang paling murah ke yang paling mahal,
 * supaya kasus umum (di luar jam kerja, belum waktunya) tidak menyentuh
 * database sama sekali.
 *
 *  1. Kampanye sudah waktunya mulai
 *  2. Jeda antar pesan sudah lewat
 *  3. Masih di dalam jam kerja
 *  4. Kuota harian kampanye belum habis
 *  5. Masih ada nomor pengirim yang tersambung dan punya sisa kuota
 *
 * Pemeriksaan per-penerima (sudah pernah dikirimi hari ini) dipisah di
 * `bolehKirimKe()` karena hanya relevan saat sasaran sudah dipilih.
 */
class PenjagaKirim
{
    public function periksa(Kampanye $kampanye, ?CarbonInterface $saat = null): KeputusanKirim
    {
        $saat = CarbonImmutable::instance($saat ?? CarbonImmutable::now());

        if ($kampanye->mulai_pada && $saat->lessThan($kampanye->mulai_pada)) {
            return KeputusanKirim::tolak(
                KeputusanKirim::BELUM_MULAI,
                'Kampanye dijadwalkan mulai '.$kampanye->mulai_pada->format('d M Y H:i').'.',
                cobaLagiPada: $kampanye->mulai_pada,
            );
        }

        // CATATAN: jeda antar pesan TIDAK diperiksa di sini lagi.
        //
        // Sejak tiap nomor berjalan sendiri-sendiri, jedanya disimpan per NOMOR
        // (`wa_devices.kirim_berikutnya_pada`) dan ditegakkan penjadwal saat
        // membagi antrean. Kalau gerbang kampanye ini masih ikut menahan,
        // seluruh nomor kembali antre di satu jalur — persis keadaan yang mau
        // ditinggalkan.

        $jam = $this->periksaJamKerja($kampanye, $saat);
        if (! $jam['di_dalam']) {
            return KeputusanKirim::tolak(
                KeputusanKirim::DI_LUAR_JAM,
                "Di luar jam kirim {$kampanye->jam_mulai}–{$kampanye->jam_selesai}.",
                cobaLagiPada: $jam['mulai_berikutnya'],
            );
        }

        if ($kampanye->kuota_harian > 0) {
            $terkirimHariIni = $this->terkirimHariIni($kampanye, $saat);

            if ($terkirimHariIni >= $kampanye->kuota_harian) {
                return KeputusanKirim::tolak(
                    KeputusanKirim::KUOTA_KAMPANYE_HABIS,
                    "Kuota kampanye {$kampanye->kuota_harian}/hari sudah terpakai.",
                    cobaLagiPada: $saat->addDay()->startOfDay(),
                );
            }
        }

        if ($kampanye->nomorPengirim()->filter(fn (WaDevice $d) => $d->masihAdaKuota($saat))->isEmpty()) {
            return KeputusanKirim::tolak(
                KeputusanKirim::TIDAK_ADA_NOMOR,
                'Tidak ada nomor tersambung yang masih punya sisa kuota hari ini.',
                cobaLagiPada: $saat->addDay()->startOfDay(),
            );
        }

        return KeputusanKirim::boleh();
    }

    /**
     * Satu nomor penerima cukup dikirimi sekali per hari — dari kampanye mana pun.
     *
     * Ini pengaman lintas kampanye: dua kampanye berbeda yang kebetulan memuat
     * nomor yang sama tidak boleh membuat orang itu menerima dua pesan promosi
     * di hari yang sama.
     */
    public function bolehKirimKe(string $nomor, ?CarbonInterface $saat = null): bool
    {
        $saat = CarbonImmutable::instance($saat ?? CarbonImmutable::now());

        return ! WaSendLog::query()
            ->untukNomor($nomor)
            ->tanggal($saat->toDateString())
            ->sukses()
            ->exists();
    }

    /**
     * Sisa kuota kampanye hari ini; `null` berarti tanpa batas.
     *
     * Dipakai penjadwal untuk tahu berapa banyak pesan yang boleh dititipkan
     * sekaligus dalam satu tik — `periksa()` hanya menjawab boleh/tidak untuk
     * SATU pesan, sedangkan menjadwalkan sekumpulan pesan perlu angkanya.
     */
    public function sisaKuotaHariIni(Kampanye $kampanye, ?CarbonInterface $saat = null): ?int
    {
        if ($kampanye->kuota_harian <= 0) {
            return null;
        }

        $saat = CarbonImmutable::instance($saat ?? CarbonImmutable::now());

        return max(0, $kampanye->kuota_harian - $this->terkirimHariIni($kampanye, $saat));
    }

    /**
     * Kapan jendela kirim hari ini berakhir; `null` kalau jamnya tidak diatur.
     *
     * Penjadwal memakainya supaya tidak menitipkan pesan yang baru akan jalan
     * SESUDAH jam kirim tutup — pesan tertunda tidak memeriksa ulang jam kerja
     * saat gilirannya tiba.
     */
    public function akhirJendelaHariIni(Kampanye $kampanye, ?CarbonInterface $saat = null): ?CarbonInterface
    {
        $saat = CarbonImmutable::instance($saat ?? CarbonImmutable::now());

        return $this->keWaktu($kampanye->jam_selesai, $saat);
    }

    /**
     * Jeda acak untuk pesan berikutnya.
     *
     * Lantainya HARUS sejalan dengan batas bawah validasi. Kalau di sini masih
     * 5 sementara form mengizinkan 2, angka yang diketik pengguna diam-diam
     * dinaikkan jadi 5 — setelannya seolah tidak berpengaruh, dan tak ada satu
     * pun pesan error yang menjelaskan kenapa.
     */
    public function jedaBerikutnya(Kampanye $kampanye): int
    {
        $min = max(1, (int) $kampanye->jeda_min);
        $maks = max($min, (int) $kampanye->jeda_maks);

        return random_int($min, $maks);
    }

    private function terkirimHariIni(Kampanye $kampanye, CarbonInterface $saat): int
    {
        return $kampanye->sasaran()
            ->where('status', 'terkirim')
            ->whereDate('dikirim_pada', $saat->toDateString())
            ->count();
    }

    /**
     * @return array{di_dalam: bool, mulai_berikutnya: ?CarbonInterface}
     */
    private function periksaJamKerja(Kampanye $kampanye, CarbonInterface $saat): array
    {
        $mulai = $this->keWaktu($kampanye->jam_mulai, $saat);
        $selesai = $this->keWaktu($kampanye->jam_selesai, $saat);

        if ($mulai === null || $selesai === null) {
            return ['di_dalam' => true, 'mulai_berikutnya' => null];
        }

        if ($saat->greaterThanOrEqualTo($mulai) && $saat->lessThan($selesai)) {
            return ['di_dalam' => true, 'mulai_berikutnya' => null];
        }

        return [
            'di_dalam' => false,
            'mulai_berikutnya' => $saat->lessThan($mulai) ? $mulai : $mulai->addDay(),
        ];
    }

    private function keWaktu(?string $jam, CarbonInterface $saat): ?CarbonInterface
    {
        if (! is_string($jam) || ! preg_match('/^(\d{2}):(\d{2})$/', $jam, $m)) {
            return null;
        }

        return $saat->setTime((int) $m[1], (int) $m[2], 0);
    }
}
