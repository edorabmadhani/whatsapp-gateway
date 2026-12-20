<?php

namespace App\Console\Commands;

use App\Jobs\KirimSatuPesanJob;
use App\Models\Kampanye;
use App\Models\Pengaturan;
use App\Models\Sasaran;
use App\Models\WaDevice;
use App\Services\Kirim\PenjagaKirim;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Denyut pengiriman — dijalankan penjadwal tiap menit.
 *
 * Perancangan yang dipilih: TIDAK ada proses panjang yang menahan diri dengan
 * sleep(). Tiap kali dipanggil, perintah ini melihat jam sekarang, memutuskan
 * apakah sudah waktunya mengirim, lalu menitipkan satu pesan ke antrean dan
 * mencatat kapan pesan berikutnya boleh jalan.
 *
 * Konsekuensinya penting: pacuan tetap benar meski server di-restart, penjadwal
 * telat, atau antrean sempat mati — karena waktunya disimpan di database, bukan
 * di memori proses.
 */
class JalankanKampanye extends Command
{
    protected $signature = 'kampanye:jalankan {--kampanye= : Hanya jalankan kampanye tertentu}';

    protected $description = 'Kirim pesan berikutnya untuk kampanye yang sedang berjalan';

    /**
     * Nomor yang bertugas untuk SELURUH jalannya perintah ini — ditentukan
     * sekali, dipakai semua kampanye. Lihat nomorBertugas().
     */
    private ?WaDevice $bertugasTik = null;

    private bool $bertugasSudahDitentukan = false;

    public function handle(PenjagaKirim $penjaga): int
    {
        // WAJIB direset tiap kali perintah dijalankan. Objek perintah dipakai
        // ULANG oleh Artisan dalam satu proses (penjadwal memanggilnya
        // in-process, begitu juga uji), jadi tanpa ini keputusan giliran tik
        // sebelumnya terbawa dan rotasinya membeku di satu nomor selamanya.
        $this->bertugasTik = null;
        $this->bertugasSudahDitentukan = false;

        $kampanyeAktif = Kampanye::query()
            ->where('status', Kampanye::STATUS_BERJALAN)
            ->when($this->option('kampanye'), fn ($q, $id) => $q->where('id', $id))
            ->get();

        if ($kampanyeAktif->isEmpty()) {
            return self::SUCCESS;
        }

        foreach ($kampanyeAktif as $kampanye) {
            $this->tick($kampanye, $penjaga);
        }

        return self::SUCCESS;
    }

    private function tick(Kampanye $kampanye, PenjagaKirim $penjaga): void
    {
        $tersisa = $kampanye->sasaran()->where('status', Sasaran::STATUS_MENUNGGU)->count();

        if ($tersisa === 0) {
            $kampanye->update([
                'status' => Kampanye::STATUS_SELESAI,
                'selesai_pada' => now(),
            ]);

            $this->info("Kampanye {$kampanye->nama} selesai.");

            return;
        }

        $keputusan = $penjaga->periksa($kampanye);

        if (! $keputusan->boleh) {
            // Bukan kesalahan — hanya belum waktunya. Tik berikutnya mencoba lagi.
            $this->line("[{$kampanye->nama}] ditahan: {$keputusan->alasan}");

            return;
        }

        // SEMUA NOMOR JALAN BERBARENGAN — bukan bergiliran.
        //
        // Model lama menyimpan satu jadwal untuk seluruh kampanye, jadi seluruh
        // nomor antre di satu jalur: dengan 10 nomor dan jeda 45 detik, tiap
        // nomor cuma kebagian sekali per 7,5 menit, dan menambah nomor sama
        // sekali tidak menambah kecepatan.
        //
        // Caranya: tiap nomor menawarkan SLOT WAKTU-nya sendiri (dari
        // `wa_devices.kirim_berikutnya_pada`, maju sebesar jeda tiap slot),
        // seluruh slot digabung lalu diurutkan menurut waktu, dan sasaran
        // dibagikan mengikuti urutan itu.
        //
        // Mengurutkan slot itu yang membuat pembagian MERATA. Versi pertama
        // mengisi nomor satu sampai penuh dulu baru pindah ke nomor berikutnya;
        // dengan 100 sasaran dan jeda 2 detik, tiga nomor pertama menghabiskan
        // semuanya dan sisanya menganggur — persis kebalikan dari tujuan
        // memakai banyak nomor.
        $batas = CarbonImmutable::now()->addMinute();

        if ($akhirJendela = $penjaga->akhirJendelaHariIni($kampanye)) {
            // Pesan tertunda tidak memeriksa ulang jam kerja saat gilirannya
            // tiba, jadi jangan menitipkan yang jatuh sesudah jam tutup.
            $batas = $batas->min($akhirJendela);
        }

        $antrean = $this->antreanSasaran($kampanye);

        if ($antrean === []) {
            return;
        }

        $slot = $this->susunSlot($kampanye, $penjaga, $batas);

        if ($slot === []) {
            return;
        }

        // Kuota harian kampanye memperhitungkan yang SUDAH DIJADWALKAN, bukan
        // cuma yang sudah terkirim. Pesan yang menunggu giliran belum tercatat
        // di log, jadi kalau hanya menghitung yang terkirim, tik berikutnya
        // menjadwalkan lagi sebanyak yang sedang mengantre dan kuotanya jebol.
        $sisaKuotaKampanye = $penjaga->sisaKuotaHariIni($kampanye);

        if ($sisaKuotaKampanye !== null) {
            $sisaKuotaKampanye = max(0, $sisaKuotaKampanye - $this->jumlahMengantre($kampanye));

            if ($sisaKuotaKampanye === 0) {
                return;
            }

            $slot = array_slice($slot, 0, $sisaKuotaKampanye);
        }

        $terpakai = [];
        $rincian = [];

        foreach ($slot as $s) {
            if ($antrean === []) {
                break;
            }

            $sasaran = array_shift($antrean);

            // Nomor pengirim ditetapkan SEKARANG, bukan dipilih lagi saat job
            // jalan. Kalau dipilih ulang, pembagian per nomor jadi sia-sia.
            $sasaran->update([
                'wa_device_id' => $s['device']->id,
                'dijadwalkan_pada' => $s['pada'],
            ]);

            KirimSatuPesanJob::dispatch($sasaran->id)->delay($s['pada']);

            // Jadwal berikutnya nomor ini = sesudah slot yang BENAR-BENAR
            // dipakai. Slot yang tersusun tapi tak kebagian sasaran tidak boleh
            // ikut memajukan jadwal, karena itu akan membuat nomor menganggur
            // lebih lama dari seharusnya.
            $terpakai[$s['device']->id] = $s;
            $rincian[$s['device']->nama] = ($rincian[$s['device']->nama] ?? 0) + 1;
        }

        if ($terpakai === []) {
            return;
        }

        foreach ($terpakai as $s) {
            $s['device']->update(['kirim_berikutnya_pada' => $s['berikutnya']]);
        }

        $total = array_sum($rincian);
        $ringkas = implode(' ', array_map(fn ($n, $j) => "{$n}:{$j}", array_keys($rincian), $rincian));

        $this->info("[{$kampanye->nama}] {$total} pesan lewat ".count($rincian)." nomor — {$ringkas}");
    }

    /**
     * Sasaran yang layak dijadwalkan sekarang.
     *
     * Yang sudah dijadwalkan tapi belum jalan tetap berstatus `menunggu`; tanpa
     * saringan ini, tik berikutnya menjadwalkannya lagi dan orang yang sama
     * menerima pesan berkali-kali. Yang macet lebih dari 10 menit dianggap
     * gagal dititipkan dan boleh diambil lagi.
     *
     * @return list<Sasaran>
     */
    private function antreanSasaran(Kampanye $kampanye): array
    {
        return $kampanye->sasaran()
            ->where('status', Sasaran::STATUS_MENUNGGU)
            ->where(fn ($q) => $q->whereNull('dijadwalkan_pada')
                ->orWhere('dijadwalkan_pada', '<', now()->subMinutes(10)))
            ->orderBy('id')
            ->limit(2000)
            ->get()
            ->all();
    }

    /** Berapa pesan kampanye ini yang sudah dijadwalkan tapi belum jalan. */
    private function jumlahMengantre(Kampanye $kampanye): int
    {
        return $kampanye->sasaran()
            ->where('status', Sasaran::STATUS_MENUNGGU)
            ->whereNotNull('dijadwalkan_pada')
            ->where('dijadwalkan_pada', '>=', now()->subMinutes(10))
            ->count();
    }

    /**
     * Susun seluruh slot waktu yang ditawarkan tiap nomor, terurut per putaran.
     *
     * @return list<array{device: WaDevice, pada: CarbonImmutable, berikutnya: CarbonImmutable, putaran: int}>
     */
    private function susunSlot(Kampanye $kampanye, PenjagaKirim $penjaga, CarbonImmutable $batas): array
    {
        $slot = [];

        // MODE BERGILIRAN: hanya SATU nomor yang bertugas.
        //
        // Dipilih user 8 Agu 2026 setelah penyebaran waktu terbukti tidak
        // menyelamatkan nomor (lihat nomorBertugas()). Kalau cuma satu nomor
        // yang mengirim pada satu saat, tidak ada perilaku serempak yang bisa
        // dikaitkan antar-akun, dan nomor yang menganggur tidak ikut terpapar.
        if (Pengaturan::bergiliran()) {
            $bertugas = $this->nomorBertugas($kampanye);

            $nomor = $bertugas ? collect([$bertugas]) : collect();
        } else {
            // Urutan diacak tiap tik supaya nomor yang sama tidak selalu
            // kebagian giliran paling depan — pola tetap itu sendiri bisa
            // dikenali.
            $nomor = $kampanye->nomorPengirim()->shuffle();
        }

        if ($nomor->isEmpty()) {
            return [];
        }

        $jumlahNomor = max(1, $nomor->count());

        // Rentang penyebaran: cukup lebar agar tiap nomor punya detik sendiri.
        // Diambil yang terbesar antara satu siklus jeda dan (jumlah nomor x
        // jarak minimal), supaya armada besar tetap tersebar walau jedanya
        // pendek.
        $jarakMin = max(1, (int) config('whatsapp.sebar_fasa.jarak_min_detik', 3));
        $rentangSebar = max((int) $kampanye->jeda_maks, $jumlahNomor * $jarakMin);
        $langkah = $rentangSebar / $jumlahNomor;

        foreach ($nomor as $i => $device) {
            $sisa = $this->sisaJatah($device);

            if ($sisa === 0) {
                continue;
            }

            if ($device->kirim_berikutnya_pada?->isFuture()) {
                // Sudah punya fasa sendiri dari tik sebelumnya — diteruskan,
                // supaya jeda tetap utuh melewati batas menit.
                $pada = CarbonImmutable::instance($device->kirim_berikutnya_pada);
            } else {
                // BERANGKAT PERTAMA KALI — diberi geseran, JANGAN `now()`.
                //
                // Kalau semua nomor berangkat dari `now()`, seluruh armada
                // menembak pada detik yang sama, lalu serempak lagi tiap
                // kelipatan jeda. Puluhan akun dari satu IP bergerak kompak itu
                // sidik jari otomasi yang paling kentara — 8 Agu 2026 pola ini
                // membuat WhatsApp menghapus 21 perangkat tertaut dalam 38
                // detik, padahal tiap nomor baru mengirim rata-rata 1,21 pesan.
                //
                // Tiap nomor menempati petaknya sendiri (i x langkah) plus
                // goyangan acak di dalam petak itu: menyebar rata, tapi tidak
                // membentuk irama yang rapi juga.
                // Penyebaran fasa hanya masuk akal kalau ada nomor LAIN yang
                // harus dihindari tabrakannya. Di mode bergiliran cuma ada satu
                // nomor, jadi geseran acak di sini murni menunda keberangkatan
                // sampai selebar jeda_maks tanpa manfaat apa pun — dan giliran
                // yang baru saja dioper dari nomor tumbang jadi terasa macet.
                $geser = $jumlahNomor > 1
                    ? (int) round($i * $langkah) + random_int(0, max(0, (int) floor($langkah) - 1))
                    : 0;

                $pada = CarbonImmutable::instance(now())->addSeconds($geser);

                // Fasa DISIMPAN sekarang juga, walau nomor ini belum tentu
                // kebagian slot di tik ini (geserannya bisa melewati batas satu
                // menit). Tanpa disimpan, tik berikutnya mengundinya lagi dan
                // fasanya tak pernah menetap.
                $device->update(['kirim_berikutnya_pada' => $pada]);
            }

            $jumlah = 0;

            // Batas atas EKSKLUSIF: tik ini mengurus rentang [sekarang, batas),
            // tik berikutnya melanjutkan dari batas. Dulu `<=`, dan detik batas
            // itu terhitung dua kali — nomor yang fasanya pas di awal rentang
            // kebagian satu slot ekstra tiap tik, jadi lajunya diam-diam lebih
            // cepat daripada jeda yang disetel.
            while ($pada->lessThan($batas) && ($sisa === null || $jumlah < $sisa)) {
                $jeda = $penjaga->jedaBerikutnya($kampanye);
                $berikutnya = $pada->addSeconds($jeda);

                $slot[] = [
                    'device' => $device,
                    'pada' => $pada,
                    'berikutnya' => $berikutnya,
                    'putaran' => $jumlah,
                    'jeda' => $jeda,
                ];

                $pada = $berikutnya;
                $jumlah++;
            }
        }

        // PUTARAN DULU, BARU WAKTU.
        //
        // Mengurutkan murni menurut waktu tadinya benar — waktu itu semua nomor
        // berangkat dari detik yang sama, jadi urutan waktu = urutan putaran.
        // Begitu tiap nomor punya fasa sendiri, keduanya berbeda: nomor berfasa
        // paling awal sudah masuk putaran ketiga saat nomor berfasa terakhir
        // belum sekali pun jalan. Dengan sasaran lebih sedikit daripada slot
        // yang tersusun, nomor-nomor depan MEMBORONG dan nomor belakang tidak
        // kebagian apa-apa — beban menumpuk di segelintir nomor, persis yang
        // membuat nomor kena flag.
        //
        // Diurut per putaran: semua nomor menyelesaikan pesan ke-1 dulu, baru
        // ada yang boleh masuk pesan ke-2. Merata seperti sebelumnya, sementara
        // waktunya tetap tersebar.
        usort($slot, fn ($a, $b) => [$a['putaran'], $a['pada']] <=> [$b['putaran'], $b['pada']]);

        return $this->rapikanJarak($slot, $jarakMin, $batas);
    }

    /**
     * Pastikan tidak ada dua nomor BERBEDA yang menembak berdekatan.
     *
     * Menggeser fasa keberangkatan saja ternyata tidak cukup. Jeda per nomor
     * bersifat berulang, jadi fasa itu runtuh menjadi sisa-bagi terhadap
     * jedanya: dengan jeda 2 detik pas, berapa pun geserannya tiap nomor hanya
     * bisa jatuh di dua kelompok detik — dan 33 nomor kembali menumpuk. Diukur
     * pada simulasi kejadian 8 Agu 2026: 14 pesan dalam satu detik yang sama,
     * nyaris sama buruknya dengan sebelum fasa disebar.
     *
     * Sebabnya aritmetika, bukan penjadwalan: 33 nomor yang masing-masing
     * mengirim tiap 2 detik menghasilkan 16 pesan per detik: mustahil ditaruh di
     * detik yang berbeda-beda. Maka pembatasnya dipasang di tingkat ARMADA —
     * seluruh nomor bersama-sama mengirim paling cepat satu pesan tiap
     * `jarak_min_detik`, dan giliran tetap berputar rata ke semua nomor.
     *
     * Konsekuensi yang perlu diketahui: menambah nomor tidak lagi mempercepat
     * kampanye. Yang dibeli dengan menambah nomor adalah beban per nomor yang
     * lebih ringan — dan itulah yang menjaga kuota harian tiap nomor tetap aman,
     * bukan kecepatannya.
     *
     * Nomor yang sama berturut-turut TIDAK dipaksa berjarak: itu urusan jeda
     * nomor itu sendiri, yang sudah disetel pengguna. Jadi kampanye satu nomor
     * berjalan persis seperti sebelumnya.
     *
     * @param  list<array{device: WaDevice, pada: CarbonImmutable, berikutnya: CarbonImmutable, putaran: int, jeda: int}>  $slot
     * @return list<array{device: WaDevice, pada: CarbonImmutable, berikutnya: CarbonImmutable, putaran: int, jeda: int}>
     */
    private function rapikanJarak(array $slot, int $jarakMin, CarbonImmutable $batas): array
    {
        $rapi = [];
        $sebelumnya = null;

        foreach ($slot as $s) {
            $pada = $s['pada'];

            if ($sebelumnya !== null) {
                // Nomor BERBEDA: dijaga sejarak `jarakMin`.
                // Nomor SAMA: dijaga sejarak jeda nomor itu sendiri — bukan
                // dibebaskan begitu saja. Membebaskannya sempat menghasilkan dua
                // pesan dari SATU nomor pada detik yang sama persis: slotnya di
                // putaran ini digeser mundur sampai bertemu slot putaran
                // berikutnya, dan karena "nomor sama" ia lolos tanpa diperiksa.
                $palingAwal = $sebelumnya['device']->id === $s['device']->id
                    ? $sebelumnya['berikutnya']
                    : $sebelumnya['pada']->addSeconds($jarakMin);

                if ($pada->lessThan($palingAwal)) {
                    $pada = $palingAwal;
                }
            }

            // Digeser mundur bisa melewati batas tik ini. Slot itu dibuang saja,
            // bukan dipaksakan: tik berikutnya akan menyusunnya lagi. Inilah yang
            // menahan laju armada tanpa perlu rumus tambahan.
            if ($pada->greaterThanOrEqualTo($batas)) {
                continue;
            }

            $s['pada'] = $pada;
            $s['berikutnya'] = $pada->addSeconds($s['jeda']);

            $rapi[] = $s;
            $sebelumnya = $s;
        }

        return $rapi;
    }

    /**
     * NOMOR YANG SEDANG BERTUGAS — hanya satu, dan hanya di mode bergiliran.
     *
     * KENAPA MODE INI ADA. Perbaikan sebelumnya menyebar waktu kirim supaya
     * tidak ada dua nomor menembak di detik yang sama, dan itu BERHASIL diukur
     * di produksi: 65 pesan pada 65 detik berbeda, maksimal 1 pesan per detik.
     * Nomornya tetap dihapus WhatsApp. Buktinya lebih jauh: penghapusan juga
     * terjadi pada menit-menit yang TIDAK ADA kampanye jalan sama sekali, dan
     * nomor yang baru mengirim SATU pesan pun ikut kena. Artinya pemicunya
     * bukan pola pengirimannya.
     *
     * Yang dibeli mode ini karena itu bukan "anti logout", melainkan
     * PEMBATASAN KERUGIAN: pada satu saat cuma satu nomor yang terpapar, dan
     * sisanya menganggur. Kalau satu nomor tumbang, yang lain masih utuh.
     *
     * Cara memilihnya sengaja TIDAK memakai kolom penanda baru:
     *  1. Kalau ada nomor yang hari ini sudah bertugas dan jatahnya belum
     *     habis, dia yang lanjut — termasuk kalau pesannya masih mengantre dan
     *     belum satu pun terkirim.
     *  2. Kalau belum ada, giliran jatuh ke nomor yang PALING LAMA tidak
     *     dipakai, supaya rotasinya merata lintas hari.
     */
    private function nomorBertugas(Kampanye $kampanye): ?WaDevice
    {
        // DITENTUKAN SEKALI UNTUK SELURUH TIK, bukan tiap kampanye.
        //
        // Memilih ulang per kampanye membocorkan invariannya justru pada kasus
        // yang paling wajar: kampanye pertama MENGHABISKAN jatah nomor A, lalu
        // kampanye kedua di tik yang SAMA melihat A sudah nol, membuka giliran
        // untuk nomor B, dan dua nomor mengirim menyisip dalam menit yang sama
        // (terukur: A pada 16:06:57/07:02/07:07, B pada 16:06:58/07:03/07:08).
        //
        // Jadi kalau jatahnya habis di tengah tik, nomor berikutnya menunggu
        // TIK BERIKUTNYA — bukan langsung diangkat di sini.
        if (! $this->bertugasSudahDitentukan) {
            $this->bertugasTik = $this->tentukanNomorBertugas();
            $this->bertugasSudahDitentukan = true;
        }

        if (! $this->bertugasTik) {
            return null;
        }

        // Nomor yang bertugas belum tentu milik kampanye INI. Kalau bukan,
        // kampanye ini menunggu gilirannya — itu memang harga dari "satu nomor
        // pada satu saat", dan tunggunya terbatas karena tiap giliran punya
        // jatah yang pasti berakhir.
        return $kampanye->nomorPengirim()->contains('id', $this->bertugasTik->id)
            ? $this->bertugasTik
            : null;
    }

    /** Menentukan siapa yang bertugas — dipanggil sekali per jalannya perintah. */
    private function tentukanNomorBertugas(): ?WaDevice
    {
        // Dipilih dari KOLAM GLOBAL, bukan dari kolam kampanye ini saja.
        //
        // Kalau tiap kampanye memilih sendiri, dua kampanye yang kolam nomornya
        // berbeda (A pakai nomor 1-3, B pakai nomor 4-6) masing-masing
        // mengangkat satu nomor — dan dua nomor mengirim berbarengan. Jaminan
        // "satu nomor pada satu saat" bocor tanpa ada yang sadar, justru pada
        // keadaan yang paling mudah terjadi: dua kampanye jalan bersamaan.
        $kolam = $this->kolamGlobal();

        // Nomor yang jatah gilirannya habis dicoret — sekaligus gilirannya
        // DITUTUP, supaya hitungannya bersih waktu ia dipanggil lagi nanti.
        $kandidat = $kolam->filter(function (WaDevice $d) {
            if ($this->sisaJatah($d) !== 0) {
                return true;
            }

            if ($d->giliran_mulai_pada) {
                $d->update(['giliran_mulai_pada' => null]);
            }

            return false;
        });

        if ($kandidat->isEmpty()) {
            return null;
        }

        // 1) Ada giliran yang SEDANG berjalan? Itu yang lanjut.
        $bertugas = $kandidat
            ->filter(fn (WaDevice $d) => $d->giliran_mulai_pada !== null)
            ->sortByDesc(fn (WaDevice $d) => $d->giliran_mulai_pada->getTimestamp())
            ->first();

        // 2) Belum ada: buka giliran baru untuk yang PALING LAMA tidak dipakai,
        //    supaya rotasinya merata lintas hari.
        $bertugas ??= $kandidat
            ->sortBy(fn (WaDevice $d) => $d->terakhir_kirim_at?->getTimestamp() ?? 0)
            ->first();

        if (! $bertugas->giliran_mulai_pada) {
            $bertugas->update(['giliran_mulai_pada' => now()]);
        }

        return $bertugas;
    }

    /**
     * Seluruh nomor yang sedang dipakai kampanye mana pun yang berjalan.
     */
    private function kolamGlobal(): Collection
    {
        return Kampanye::query()
            ->where('status', Kampanye::STATUS_BERJALAN)
            ->get()
            ->flatMap(fn (Kampanye $k) => $k->nomorPengirim())
            ->unique('id')
            ->values();
    }

    /**
     * Sisa yang boleh dijadwalkan untuk nomor ini SEKARANG.
     *
     * Di mode serentak ini sama dengan sisa kuota hariannya. Di mode
     * bergiliran, jatah giliran ikut membatasi — dan sebaliknya jatah giliran
     * tidak pernah boleh MELEBIHI kuota harian.
     */
    private function sisaJatah(WaDevice $device): ?int
    {
        $sisaKuota = $this->sisaKuotaNomor($device);

        if (! Pengaturan::bergiliran()) {
            return $sisaKuota;
        }

        // Aturan jatah gilirannya SATU tempat saja (WaDevice::sisaGiliran),
        // supaya penjadwal dan jalur cadangan tidak pernah berbeda pendapat
        // soal kapan sebuah giliran berakhir.
        $sisaGiliran = $device->sisaGiliran();

        if ($sisaGiliran === null) {
            return $sisaKuota;
        }

        $sisaGiliran = max(0, $sisaGiliran - $this->jumlahMengantreNomor($device));

        return $sisaKuota === null ? $sisaGiliran : min($sisaKuota, $sisaGiliran);
    }

    /**
     * Sisa kuota nomor hari ini; `null` berarti tanpa batas.
     */
    private function sisaKuotaNomor(WaDevice $device): ?int
    {
        $kuota = $device->kuotaEfektif();

        if ($kuota === 0) {
            return null;
        }

        return max(0, $kuota - $device->terpakaiHariIni() - $this->jumlahMengantreNomor($device));
    }

    /**
     * Pesan yang sudah DITITIPKAN ke nomor ini tapi belum jalan.
     *
     * Ikut dihitung sebagai terpakai, bukan cuma yang sudah terkirim. Pesan
     * yang menunggu giliran belum tercatat di log kirim, jadi kalau hanya
     * menghitung log, tik berikutnya menjadwalkan lagi sebanyak yang sedang
     * mengantre dan kuota harian nomor ini jebol.
     *
     * Dihitung LINTAS KAMPANYE — kuotanya milik NOMOR, bukan milik satu
     * kampanye. Dua kampanye yang memakai nomor sama harus berbagi jatah.
     */
    private function jumlahMengantreNomor(WaDevice $device): int
    {
        return Sasaran::query()
            ->where('wa_device_id', $device->id)
            ->where('status', Sasaran::STATUS_MENUNGGU)
            ->whereNotNull('dijadwalkan_pada')
            ->where('dijadwalkan_pada', '>=', now()->subMinutes(10))
            ->count();
    }
}
