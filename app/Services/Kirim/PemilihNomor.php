<?php

namespace App\Services\Kirim;

use App\Models\Kampanye;
use App\Models\Pengaturan;
use App\Models\WaDevice;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Memilih nomor pengirim untuk satu pesan.
 *
 * INI INTI SISTEM MULTI-AKUN. Aturannya: dari kolam nomor kampanye, ambil yang
 * hari ini PALING SEDIKIT mengirim dan masih punya sisa kuota.
 *
 * Kenapa "paling sedikit", bukan acak atau berurutan:
 *  - Beban terbagi rata, jadi tidak ada satu nomor yang menonjol volumenya —
 *    dan volume menonjol itulah yang memicu pembatasan dari WhatsApp.
 *  - Nomor yang putus atau kehabisan kuota otomatis terlewat tanpa perlu
 *    penanganan khusus, karena sudah tersaring lebih dulu.
 *  - Nomor baru yang sedang dipanaskan ikut terlindungi: kuota efektifnya
 *    kecil, jadi ia cepat penuh dan giliran berpindah ke nomor lain.
 */
class PemilihNomor
{
    public function pilih(Kampanye $kampanye, ?CarbonInterface $saat = null): ?WaDevice
    {
        $saat = CarbonImmutable::instance($saat ?? CarbonImmutable::now());

        $kandidat = $kampanye->nomorPengirim()
            ->filter(fn (WaDevice $d) => $d->masihAdaKuota($saat))
            // Nomor yang jadwalnya belum tiba TIDAK boleh dipakai. Kelas ini
            // dipakai sebagai CADANGAN ketika nomor yang ditetapkan penjadwal
            // ternyata tak bisa dipakai; kalau ia menyerobot nomor yang sedang
            // menunggu gilirannya sendiri, nomor itu mengirim dua kali nyaris
            // bersamaan — persis lonjakan yang bikin nomor kena logout.
            ->filter(fn (WaDevice $d) => $d->kirim_berikutnya_pada === null
                || $d->kirim_berikutnya_pada->lessThanOrEqualTo($saat));

        if ($kandidat->isEmpty()) {
            return null;
        }

        // MODE BERGILIRAN: cadangan mengambil alih sebagai nomor bertugas yang
        // BARU — bukan menambah nomor kedua yang ikut aktif.
        //
        // Aturan baku "paling sedikit dipakai" di bawah benar untuk mode
        // serentak, tapi di mode bergiliran ia menarik nomor yang BELUM
        // TERSENTUH tiap kali ada kegagalan, jadi jumlah nomor yang terpapar
        // bertambah terus. Menggantinya dengan "paling BANYAK dipakai" juga
        // tidak menyelesaikan: nomor yang sedang bertugas hampir selalu
        // tersaring keluar karena `kirim_berikutnya_pada`-nya memang sedang
        // dipacu ke depan, sehingga yang terambil justru nomor yang gilirannya
        // sudah lewat — dihidupkan lagi berulang-ulang.
        //
        // Yang dipakai karena itu PENANDA GILIRAN, bukan hitungan kiriman.
        if (Pengaturan::bergiliran()) {
            // Jatah GILIRAN ikut ditegakkan di sini, bukan cuma kuota harian.
            // Tanpa ini cadangan bisa memakai nomor yang jatah gilirannya sudah
            // habis — mengirim melebihi jatahnya, dan penjadwal tidak tahu
            // karena ia mengira giliran itu sudah selesai.
            $kandidat = $kandidat->filter(fn (WaDevice $d) => $d->sisaGiliran() !== 0);

            if ($kandidat->isEmpty()) {
                return null;
            }

            $bertugas = $kandidat
                ->filter(fn (WaDevice $d) => $d->giliran_mulai_pada !== null)
                ->sortByDesc(fn (WaDevice $d) => $d->giliran_mulai_pada->getTimestamp())
                ->first();

            // Belum ada giliran yang terbuka — buka untuk yang paling lama
            // tidak dipakai. Pemutus seri `id` membuat pilihannya PASTI,
            // sehingga beberapa pesan yang tersandung barengan jatuh ke nomor
            // yang sama, bukan tersebar.
            $bertugas ??= $kandidat
                ->sortBy([
                    fn (WaDevice $a, WaDevice $b) => ($a->terakhir_kirim_at?->timestamp ?? 0) <=> ($b->terakhir_kirim_at?->timestamp ?? 0),
                    fn (WaDevice $a, WaDevice $b) => $a->id <=> $b->id,
                ])
                ->first();

            if ($bertugas && ! $bertugas->giliran_mulai_pada) {
                $bertugas->update(['giliran_mulai_pada' => now()]);
            }

            return $bertugas;
        }

        // Urutkan berdasarkan pemakaian hari ini; kalau seri, yang paling lama
        // tidak dipakai didahulukan supaya jeda antar pesan pada satu nomor
        // tetap lebar.
        return $kandidat
            ->sortBy([
                fn (WaDevice $a, WaDevice $b) => $a->terpakaiHariIni($saat) <=> $b->terpakaiHariIni($saat),
                fn (WaDevice $a, WaDevice $b) => ($a->terakhir_kirim_at?->timestamp ?? 0) <=> ($b->terakhir_kirim_at?->timestamp ?? 0),
            ])
            ->first();
    }
}
