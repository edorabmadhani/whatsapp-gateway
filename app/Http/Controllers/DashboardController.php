<?php

namespace App\Http\Controllers;

use App\Enums\Area;
use App\Models\Kampanye;
use App\Models\Percakapan;
use App\Models\Sasaran;
use App\Models\WaDevice;
use App\Models\WaSendLog;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Ringkasan operasional armada broadcast.
 *
 * Halaman ini menjawab empat pertanyaan yang kalau terlambat diketahui akan
 * memakan biaya nyata: nomor mana yang tumbang, nomor mana yang hampir kena
 * batas kirim, kampanye mana yang macet, dan chat mana yang belum dibalas.
 *
 * TIDAK ADA KARTU YANG NOLNYA ABADI
 *
 * `wa_devices.status` punya nilai 'banned', tapi sampai hari ini TIDAK ADA satu
 * baris kode pun yang menuliskannya (cek: hanya konstantanya yang ada). Kartu
 * "Diblokir" yang berdiri sendiri karenanya akan selamanya menampilkan 0 dan
 * mengajari pengguna untuk berhenti membaca dashboard. Karena itu rekap armada
 * dikirim sebagai peta status, dan antarmuka hanya menggambar ember yang
 * isinya > 0 — begitu ada kode yang benar-benar menandai nomor terblokir,
 * angkanya muncul sendiri tanpa perlu ada yang ingat menambah kartunya.
 *
 * KENAPA `status` DAN `status_gerbang` TIDAK PERNAH DIBANDINGKAN DI SQL
 *
 * Keduanya memakai kosakata berbeda: gerbang menulis 'Connected'/'Disconnect',
 * aplikasi mengenal 'pending'/'connected'/'disconnected'/'banned' (lihat
 * catatan panjang di migrasi 2026_08_09_090000). Membandingkannya di tingkat
 * SQL gagalnya BERBEDA antar mesin — kolasi utf8mb4_unicode_ci di MySQL membuat
 * 'Connected' = 'connected' bernilai benar, sedangkan SQLite yang dipakai suite
 * tes peka huruf besar-kecil. Artinya bug semacam itu lolos di tes lalu muncul
 * di produksi, atau sebaliknya.
 *
 * Jadi yang dikerjakan database hanya PENGELOMPOKAN (`GROUP BY status,
 * status_gerbang, aktif` — paling banyak beberapa belas baris), dan seluruh
 * penerjemahan kosakata dilakukan sekali di `klaimGerbang()`, di PHP, dengan
 * aturan yang sama persis dengan `SelaraskanNomor`.
 *
 * KENAPA `WaDevice::scopeTerlihatOleh` TIDAK DIPAKAI DI SINI
 *
 * Scope itu ada untuk memisahkan Penaut satu dari Penaut lain di area Nomor —
 * dan Peran::PENAUT justru SATU-SATUNYA peran yang sengaja tidak punya
 * Dashboard sama sekali. Dari peran yang boleh membuka halaman ini, hanya
 * Pemilik & Admin yang memegang Aksi::NOMOR_SEMUA; Operator tidak. Kalau scope
 * itu diterapkan, Operator — orang yang menjalankan kampanye dan paling
 * dirugikan saat nomor tumbang — akan melihat armada kosong selamanya, karena
 * ia bahkan tidak bisa membuka /nomor untuk menautkan nomor atas namanya.
 *
 * Yang dipakai sebagai pembatas adalah AREA: bagian armada, kuota, dan grafik
 * kiriman hanya dikirim ke orang yang memang bertanggung jawab mengirim (punya
 * area Nomor atau Kampanye). Agen — peran CS yang hanya boleh membaca inbox —
 * tidak menerima props itu sama sekali, bukan sekadar tidak melihatnya.
 * Datanya pun tidak lebih banyak dari yang sudah ia lihat di halaman lain:
 * seluruh baris wa_devices TIDAK PERNAH diserialisasi utuh (lihat
 * PropsKampanyeTest — kolom `webhook` memuat rahasia webhook), semuanya
 * dipetakan ke kolom yang disebut satu per satu.
 */
class DashboardController extends Controller
{
    /**
     * Rentang grafik yang boleh diminta. Daftar putih, bukan angka bebas:
     * `hari` datang dari query string, dan tanpa batas atas satu tautan
     * `?hari=100000` cukup untuk membuat halaman ini menyusun ratusan ribu
     * baris tanggal.
     */
    private const RENTANG = [7, 14, 30];

    private const RENTANG_BAKU = 14;

    /** Nomor yang ditampilkan di daftar tekanan kuota; sisanya cukup dihitung. */
    private const BATAS_NOMOR = 8;

    /** Terpakai >= 80% kuota dianggap "mepet" — masih jalan, tapi perlu dilirik. */
    private const AMBANG_MEPET = 80;

    public function index(Request $request): Response
    {
        $pengguna = $request->user();

        // `integer()` mengembalikan 0 kalau parameternya tidak ada atau bukan
        // angka, dan 0 tidak ada di daftar putih — jadi satu pemeriksaan ini
        // sekaligus menangani "tidak diisi" dan "diisi sembarangan".
        $hari = in_array($request->integer('hari'), self::RENTANG, true)
            ? $request->integer('hari')
            : self::RENTANG_BAKU;

        // Orang yang bertanggung jawab atas pengiriman: pemegang area Nomor
        // (Pemilik, Admin) atau area Kampanye (ditambah Operator). Lihat
        // catatan kelas soal kenapa pembatasnya area, bukan kepemilikan nomor.
        $bolehArmada = $pengguna->boleh(Area::NOMOR) || $pengguna->boleh(Area::KAMPANYE);

        return Inertia::render('dashboard', [
            'hari' => $hari,
            'pilihanHari' => self::RENTANG,
            'armada' => $bolehArmada ? $this->armada() : null,
            'kuota' => $bolehArmada ? $this->kuota() : null,
            'kirim' => $bolehArmada ? $this->kirim($hari) : null,
            'kampanye' => $pengguna->boleh(Area::KAMPANYE) ? $this->kampanye() : null,
            'inbox' => $pengguna->boleh(Area::INBOX) ? $this->inbox() : null,
        ]);
    }

    /**
     * Kesehatan armada: vonis aplikasi, klaim gerbang, dan selisih di antaranya.
     *
     * @return array<string, mixed>
     */
    private function armada(): array
    {
        // Satu query untuk seluruh rekap. Dikelompokkan menurut tiga kolom
        // sekaligus, jadi barisnya paling banyak 4 status x 3 klaim x 2 aktif =
        // 24 — berapa pun jumlah nomornya.
        $baris = WaDevice::query()
            ->selectRaw('status, status_gerbang, aktif, count(*) as jumlah')
            ->groupBy('status', 'status_gerbang', 'aktif')
            ->get();

        $status = [];
        $klaim = ['terhubung' => 0, 'terputus' => 0, 'belum_lapor' => 0];
        $total = 0;
        $aktif = 0;
        $siapKirim = 0;
        $bedaPendapat = 0;

        foreach ($baris as $b) {
            $jumlah = (int) $b->jumlah;
            $vonis = (string) $b->status;
            $klaimIni = $this->klaimGerbang($b->status_gerbang);

            $total += $jumlah;
            $status[$vonis] = ($status[$vonis] ?? 0) + $jumlah;
            $klaim[$klaimIni] += $jumlah;

            if ($b->aktif) {
                $aktif += $jumlah;

                // "Siap kirim" harus aktif DAN tersambung. Nomor tersambung yang
                // dimatikan tidak pernah dipilih PemilihNomor, jadi menghitungnya
                // sebagai kapasitas cuma menipu diri sendiri.
                if ($vonis === WaDevice::STATUS_CONNECTED) {
                    $siapKirim += $jumlah;
                }
            }

            // Gerbang dan aplikasi berbeda pendapat. Ini gejala paling awal dari
            // `nomor:selaraskan` yang berhenti jalan atau gerbang yang tidak bisa
            // dihubungi — jauh sebelum kampanye mulai gagal beruntun.
            //
            // Nomor yang gerbangnya belum pernah melapor SENGAJA tidak dihitung:
            // "belum tahu" bukan "tidak setuju".
            if ($klaimIni !== 'belum_lapor'
                && ($klaimIni === 'terhubung') !== ($vonis === WaDevice::STATUS_CONNECTED)) {
                $bedaPendapat += $jumlah;
            }
        }

        return [
            'total' => $total,
            'aktif' => $aktif,
            'siap_kirim' => $siapKirim,
            'status' => $status,
            'klaim_gerbang' => $klaim,
            'beda_pendapat' => $bedaPendapat,
            'baru_tumbang' => $this->baruTumbang(),
        ];
    }

    /**
     * Nomor yang sedang mati, yang paling baru tumbang lebih dulu.
     *
     * `terakhir_terhubung_at` dipakai sebagai perkiraan kapan ia jatuh: kolom
     * itu berhenti diperbarui begitu statusnya bukan lagi `connected`. Nomor
     * yang belum pernah tertaut bernilai NULL dan mendarat di urutan terakhir
     * pada DESC — baik di MySQL maupun SQLite — jadi tidak perlu perlakuan
     * khusus.
     *
     * `pending` tidak ikut: belum pernah ditautkan bukan "tumbang".
     *
     * @return list<array<string, mixed>>
     */
    private function baruTumbang(): array
    {
        return WaDevice::query()
            ->whereIn('status', [WaDevice::STATUS_DISCONNECTED, WaDevice::STATUS_BANNED])
            ->orderByDesc('terakhir_terhubung_at')
            ->limit(5)
            // Kolom disebut satu per satu, bukan `get()` polos: `wa_devices`
            // memuat URL webhook beserta rahasianya, dan halaman ini boleh
            // dibuka Operator.
            ->get(['id', 'nama', 'label', 'status', 'status_gerbang', 'aktif', 'terakhir_terhubung_at'])
            ->map(fn (WaDevice $d) => [
                'id' => $d->id,
                'nama' => $d->nama,
                'label' => $d->label,
                'status' => $d->status,
                'klaim_gerbang' => $this->klaimGerbang($d->status_gerbang),
                'aktif' => (bool) $d->aktif,
                'terakhir_terhubung_at' => $d->terakhir_terhubung_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * Tekanan kuota harian per nomor.
     *
     * @return array<string, mixed>
     */
    private function kuota(): array
    {
        $awal = CarbonImmutable::now()->startOfDay();

        $nomor = WaDevice::query()
            ->aktif()
            // SATU query untuk seluruh armada, bukan `terpakaiHariIni()` per
            // nomor — pemanggilan itu satu COUNT per baris, persis N+1 yang
            // membuat halaman ini melambat seiring bertambahnya nomor.
            //
            // Rentang waktu dipakai, BUKAN `whereDate()`. Membungkus kolom
            // dengan fungsi date() membuat indeks [wa_device_id, dikirim_at]
            // tidak terpakai. Hasilnya tetap identik selama jam aplikasi dan
            // jam yang tersimpan memakai zona yang sama — dan itu dijaga tes.
            ->withCount(['sendLogs as terpakai_hari_ini' => fn ($q) => $q
                ->where('status', WaSendLog::STATUS_SENT)
                ->whereBetween('dikirim_at', [$awal, $awal->endOfDay()])])
            ->orderBy('nama')
            ->get();

        $daftar = $nomor->map(function (WaDevice $d) {
            $kuota = $d->kuotaEfektif();
            $terpakai = (int) $d->terpakai_hari_ini;
            $warmup = $d->statusWarmup();

            return [
                'id' => $d->id,
                'nama' => $d->nama,
                'label' => $d->label,
                'status' => $d->status,
                'kuota_efektif' => $kuota,
                'terpakai' => $terpakai,
                // Kuota 0 berarti TANPA BATAS (lihat WaDevice::masihAdaKuota).
                // Dikirim sebagai null, bukan 0, supaya antarmuka tidak
                // menggambar bar penuh untuk nomor yang justru paling longgar.
                'sisa' => $kuota === 0 ? null : max(0, $kuota - $terpakai),
                'persen' => $kuota === 0 ? null : min(100, (int) round($terpakai / $kuota * 100)),
                'warmup_aktif' => $warmup['aktif'],
                'warmup_hari' => $warmup['hari'],
            ];
        });

        $berbatas = $daftar->filter(fn (array $n) => $n['persen'] !== null);

        return [
            // Yang paling mepet duluan; nomor tanpa batas (-1) mendarat di
            // belakang, diurutkan menurut pemakaiannya sendiri.
            'nomor' => $daftar
                ->sortByDesc(fn (array $n) => [$n['persen'] ?? -1, $n['terpakai']])
                ->take(self::BATAS_NOMOR)
                ->values()
                ->all(),
            'lainnya' => max(0, $daftar->count() - self::BATAS_NOMOR),
            'mepet' => $berbatas->filter(fn (array $n) => $n['persen'] >= self::AMBANG_MEPET && $n['sisa'] > 0)->count(),
            'habis' => $berbatas->filter(fn (array $n) => $n['sisa'] === 0)->count(),
            'terpakai_hari_ini' => (int) $daftar->sum('terpakai'),
            // Kapasitas hanya dari nomor yang benar-benar bisa dipakai hari ini.
            'kapasitas_hari_ini' => (int) $daftar
                ->filter(fn (array $n) => $n['status'] === WaDevice::STATUS_CONNECTED)
                ->sum('kuota_efektif'),
            'ada_tanpa_batas' => $daftar->contains(fn (array $n) => $n['kuota_efektif'] === 0),
        ];
    }

    /**
     * Kiriman N hari terakhir: berhasil vs gagal.
     *
     * @return array<string, mixed>
     */
    private function kirim(int $hari): array
    {
        $mulai = CarbonImmutable::now()->startOfDay()->subDays($hari - 1);

        // Agregasi dikerjakan database: satu baris per (tanggal, status), jadi
        // paling banyak 30 x 4 baris berapa pun jumlah kirimannya. `date()` ada
        // di MySQL maupun SQLite, dan GROUP BY memakai alias yang sama supaya
        // ekspresinya tidak ditulis dua kali.
        $baris = WaSendLog::query()
            ->where('dikirim_at', '>=', $mulai)
            ->selectRaw('date(dikirim_at) as tanggal, status, count(*) as jumlah')
            ->groupBy('tanggal', 'status')
            ->get();

        // Kerangka tanggal disusun lengkap dulu. Hari tanpa kiriman WAJIB ikut
        // tergambar sebagai nol — grafik yang cuma memuat hari berisi
        // memampatkan sumbu waktunya dan membuat jeda akhir pekan terlihat
        // seperti pengiriman yang lancar.
        $perHari = [];
        for ($i = 0; $i < $hari; $i++) {
            $tanggal = $mulai->addDays($i);

            $perHari[$tanggal->toDateString()] = [
                'tanggal' => $tanggal->toDateString(),
                // Label dibentuk di server. Peramban yang mengurai '2026-08-09'
                // memperlakukannya sebagai tengah malam UTC, sehingga di zona
                // barat tanggalnya mundur sehari.
                'label' => $tanggal->format('j/n'),
                'berhasil' => 0,
                'gagal' => 0,
            ];
        }

        $rincianGagal = [];

        foreach ($baris as $b) {
            $tanggal = (string) $b->tanggal;

            if (! isset($perHari[$tanggal])) {
                continue;
            }

            $jumlah = (int) $b->jumlah;

            if ($b->status === WaSendLog::STATUS_SENT) {
                $perHari[$tanggal]['berhasil'] += $jumlah;

                continue;
            }

            // Semua yang bukan 'sent' dihitung gagal — termasuk status yang
            // belum ada hari ini. Kalau kelak lahir status kegagalan baru, ia
            // langsung terhitung, bukan diam-diam hilang dari grafik.
            $perHari[$tanggal]['gagal'] += $jumlah;
            $rincianGagal[$b->status] = ($rincianGagal[$b->status] ?? 0) + $jumlah;
        }

        $hariIni = array_values($perHari);

        return [
            'hari' => $hariIni,
            'total_berhasil' => array_sum(array_column($hariIni, 'berhasil')),
            'total_gagal' => array_sum(array_column($hariIni, 'gagal')),
            // Hanya sebab yang benar-benar terjadi. Daftar tetap berisi nol
            // untuk sebab yang tak pernah muncul cuma jadi derau.
            'rincian_gagal' => $rincianGagal,
        ];
    }

    /**
     * Kampanye yang sedang bergerak — berjalan maupun dijeda.
     *
     * Yang dijeda ikut ditampilkan karena justru itu yang butuh perhatian:
     * kampanye dijeda otomatis oleh circuit breaker saat gagal beruntun, dan
     * `alasan_jeda` adalah satu-satunya penjelasannya.
     *
     * @return array<string, mixed>
     */
    private function kampanye(): array
    {
        $daftar = Kampanye::query()
            ->whereIn('status', [Kampanye::STATUS_BERJALAN, Kampanye::STATUS_JEDA])
            // withCount = subquery, bukan satu query per kampanye. `kapasitas
            // Harian()` dan `perkiraanHari()` sengaja TIDAK dipanggil di sini:
            // keduanya memuat kolam nomor pengirim per kampanye, dan itu N+1
            // yang sesungguhnya.
            ->withCount([
                'sasaran',
                'sasaran as terkirim' => fn ($q) => $q->where('status', Sasaran::STATUS_TERKIRIM),
                'sasaran as gagal' => fn ($q) => $q->where('status', Sasaran::STATUS_GAGAL),
            ])
            // Yang benar-benar jalan didahulukan. Binding dipakai walau nilainya
            // konstanta kelas, supaya tidak pernah ada string yang disambung ke
            // SQL di berkas ini.
            ->orderByRaw('status = ? desc', [Kampanye::STATUS_BERJALAN])
            ->orderByDesc('updated_at')
            ->limit(5)
            ->get();

        return [
            'daftar' => $daftar->map(fn (Kampanye $k) => [
                'id' => $k->id,
                'nama' => $k->nama,
                'status' => $k->status,
                'alasan_jeda' => $k->alasan_jeda,
                'total' => (int) $k->sasaran_count,
                'terkirim' => (int) $k->terkirim,
                'gagal' => (int) $k->gagal,
                'menunggu' => max(0, (int) $k->sasaran_count - (int) $k->terkirim - (int) $k->gagal),
            ])->all(),
            // DIHITUNG DARI DATABASE, bukan dari $daftar yang sudah dipotong 5.
            //
            // Sebelumnya keduanya dihitung dari koleksi terpotong itu, sehingga
            // kartu "Kampanye berjalan" mentok di 5 — dan karena urutannya
            // mendahulukan yang berjalan, kampanye yang DIJEDA CIRCUIT BREAKER
            // hilang sama sekali begitu ada 5 kampanye berjalan. Padahal
            // justru itu satu-satunya alarm yang bikin kartu ini ada:
            // `alasan_jeda`-nya tidak terbaca siapa pun.
            ...$this->jumlahPerStatus(),
        ];
    }

    /**
     * Cacah kampanye per status dalam SATU kueri agregat.
     *
     * @return array{berjalan: int, jeda: int}
     */
    private function jumlahPerStatus(): array
    {
        $cacah = Kampanye::query()
            ->selectRaw('status, count(*) as jumlah')
            ->whereIn('status', [Kampanye::STATUS_BERJALAN, Kampanye::STATUS_JEDA])
            ->groupBy('status')
            ->pluck('jumlah', 'status');

        return [
            'berjalan' => (int) ($cacah[Kampanye::STATUS_BERJALAN] ?? 0),
            'jeda' => (int) ($cacah[Kampanye::STATUS_JEDA] ?? 0),
        ];
    }

    /**
     * Percakapan masuk yang belum dibaca.
     *
     * @return array<string, mixed>
     */
    private function inbox(): array
    {
        // Dua angka sekaligus dalam satu lintasan tabel. `case when` dipakai
        // alih-alih dua query terpisah, dan bentuk itu sah di MySQL maupun
        // SQLite.
        $agregat = Percakapan::query()
            ->selectRaw('coalesce(sum(belum_dibaca), 0) as pesan')
            ->selectRaw('sum(case when belum_dibaca > 0 then 1 else 0 end) as percakapan')
            ->first();

        $terbaru = Percakapan::query()
            ->where('belum_dibaca', '>', 0)
            // Kolom relasi dibatasi: baris wa_devices utuh tidak boleh ikut
            // terserialisasi (lihat catatan kelas).
            ->with('device:id,nama')
            ->orderByDesc('pesan_terakhir_pada')
            ->limit(5)
            ->get(['id', 'wa_device_id', 'nomor', 'nama', 'cuplikan_terakhir', 'pesan_terakhir_pada', 'belum_dibaca']);

        return [
            'pesan' => (int) ($agregat->pesan ?? 0),
            'percakapan' => (int) ($agregat->percakapan ?? 0),
            // Nama kunci sengaja sama dengan InboxController::daftar() supaya
            // dua halaman ini tidak punya dua kosakata untuk benda yang sama.
            'terbaru' => $terbaru->map(fn (Percakapan $p) => [
                'id' => $p->id,
                'nomor' => $p->nomor,
                'nama' => $p->nama,
                'device' => $p->device?->nama,
                'cuplikan' => $p->cuplikan_terakhir,
                'pada' => $p->pesan_terakhir_pada?->toIso8601String(),
                'belum_dibaca' => (int) $p->belum_dibaca,
            ])->all(),
        ];
    }

    /**
     * Terjemahkan klaim gerbang ke kosakata halaman ini.
     *
     * Aturannya dibuat SAMA PERSIS dengan `SelaraskanNomor`: apa pun selain
     * 'connected' (tanpa peduli huruf besar-kecil) berarti terputus, dan nilai
     * kosong berarti gerbang belum pernah melapor — bukan berarti mati.
     *
     * Membedakan "belum melapor" itu penting: kalau ia dihitung sebagai
     * terputus, dashboard akan menyalakan alarm untuk seluruh armada tiap kali
     * kolom `status_gerbang` masih kosong, persis kejadian yang ditutup migrasi
     * 2026_08_09_160000.
     */
    private function klaimGerbang(?string $mentah): string
    {
        $bersih = Str::lower(trim((string) $mentah));

        return match (true) {
            $bersih === '' => 'belum_lapor',
            $bersih === 'connected' => 'terhubung',
            default => 'terputus',
        };
    }
}
