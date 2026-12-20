<?php

namespace App\Jobs;

use App\Models\Kampanye;
use App\Models\Kontak;
use App\Models\Pengaturan;
use App\Models\Percakapan;
use App\Models\Pesan;
use App\Models\Sasaran;
use App\Models\WaDevice;
use App\Models\WaSendLog;
use App\Services\Kirim\PemeriksaNomor;
use App\Services\Kirim\PemilihNomor;
use App\Services\Kirim\PenjagaKirim;
use App\Services\Kirim\VonisNomor;
use App\Services\Mpwa\MpwaClient;
use App\Support\PenyusunPesan;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Mengirim SATU pesan ke satu sasaran.
 *
 * Sengaja satu pesan per job, bukan sekumpulan: pemilihan nomor pengirim harus
 * diputuskan ulang tiap pesan (mana yang paling sedikit kirim, mana yang masih
 * tersambung, mana yang masih punya kuota). Kalau satu job memegang banyak
 * penerima, keputusan itu jadi basi di tengah jalan.
 */
class KirimSatuPesanJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1; // percobaan ulang diatur sendiri lewat kolom `percobaan`

    public int $timeout = 60;

    private const MAKS_PERCOBAAN = 3;

    public function __construct(private readonly int $sasaranId) {}

    public function handle(
        MpwaClient $mpwa,
        PemilihNomor $pemilih,
        PenjagaKirim $penjaga,
        PemeriksaNomor $pemeriksa,
    ): void {
        $sasaran = Sasaran::with('kampanye')->find($this->sasaranId);

        if (! $sasaran || $sasaran->status !== Sasaran::STATUS_MENUNGGU) {
            return;
        }

        // KLAIM ATOMIK — pengaman terhadap kirim GANDA.
        //
        // Membaca status lalu memutuskan (find + if di atas) tidak atomik: dua
        // pekerja antrean bisa sama-sama membaca "menunggu" untuk sasaran yang
        // sama lalu dua-duanya mengirim. Itu bukan teori — penjadwal sengaja
        // menjadwalkan ulang sasaran yang macet lebih dari 10 menit, jadi satu
        // sasaran memang bisa punya dua job hidup sekaligus (yang lama ternyata
        // hanya lambat, bukan hilang).
        //
        // `update ... where status = menunggu` dijalankan database sebagai satu
        // operasi: hanya SATU pekerja yang mendapat baris terpengaruh = 1.
        // Yang kalah mundur diam-diam. Penanda waktu dipakai sebagai cap klaim.
        $klaim = Sasaran::query()
            ->whereKey($sasaran->id)
            ->where('status', Sasaran::STATUS_MENUNGGU)
            ->update(['dijadwalkan_pada' => now()]);

        if ($klaim !== 1) {
            return; // pekerja lain sudah memegang sasaran ini
        }

        $kampanye = $sasaran->kampanye;

        if (! $kampanye || $kampanye->status !== Kampanye::STATUS_BERJALAN) {
            // KLAIMNYA DILEPAS LAGI. Klaim di atas menulis `dijadwalkan_pada`,
            // dan selama kolom itu terisi sasaran ini dihitung "sedang
            // mengantre" — ikut memakan jatah nomornya dan tertahan sampai masa
            // tenggang 10 menit lewat. Padahal tidak ada apa pun yang dikirim.
            //
            // Kampanye yang DIJEDA lalu dilanjutkan lagi persis jatuh ke sini:
            // tanpa pelepasan ini, setiap job yang sempat mengantre membakar
            // jatah nomor tanpa satu pun pesan sampai ke orang.
            $sasaran->update(['dijadwalkan_pada' => null]);

            return;
        }

        // Pengaman lintas kampanye: satu nomor cukup sekali sehari.
        if (! $penjaga->bolehKirimKe($sasaran->nomor)) {
            $sasaran->update([
                'status' => Sasaran::STATUS_DILEWATI,
                'alasan' => 'Nomor ini sudah menerima pesan hari ini.',
            ]);

            return;
        }

        // Nomor pengirim sudah DITETAPKAN penjadwal saat membagi antrean, supaya
        // tiap nomor mengerjakan daftarnya sendiri secara berbarengan. Memilih
        // ulang di sini akan membatalkan pembagian itu dan mengembalikan semua
        // pesan ke satu jalur bergiliran.
        //
        // `pilih()` tetap dipakai sebagai cadangan: untuk sasaran lama yang
        // dijadwalkan sebelum pembagian ini ada, atau kalau nomor yang
        // ditetapkan ternyata sudah tidak layak pakai saat gilirannya tiba.
        $device = $sasaran->wa_device_id
            ? WaDevice::find($sasaran->wa_device_id)
            : null;

        if ($device && (! $device->terhubung() || ! $device->aktif || ! $device->masihAdaKuota())) {
            // Di mode bergiliran, nomor yang tak bisa dipakai berarti GILIRANNYA
            // SELESAI — ditutup di sini juga. Tanpa itu, penggantinya dianggap
            // "nomor kedua yang ikut aktif" dan rotasi jadi kacau: tik
            // berikutnya masih mengira nomor mati ini yang sedang bertugas.
            if (Pengaturan::bergiliran() && $device->giliran_mulai_pada) {
                $device->update(['giliran_mulai_pada' => null]);
            }

            $device = null;
        }

        // Ditandai supaya jadwal nomor ikut dimajukan hanya kalau nomornya
        // dipilih DI SINI. Untuk nomor yang ditetapkan penjadwal, jadwalnya
        // sudah dimajukan saat slot disusun — memajukannya lagi di sini akan
        // membuat nomor itu menganggur dua kali lebih lama dari seharusnya.
        $dariCadangan = false;

        if (! $device) {
            // Cadangannya SADAR GILIRAN (lihat PemilihNomor): di mode
            // bergiliran ia hanya boleh mengambil alih sebagai nomor bertugas
            // yang BARU, bukan menambah nomor kedua yang ikut aktif.
            $device = $pemilih->pilih($kampanye);
            $dariCadangan = true;
        }

        if (! $device) {
            // Bukan kegagalan sasaran — tidak ada nomor yang bisa dipakai saat
            // ini. Penetapan DILEPAS supaya tik berikutnya boleh mengambilnya
            // lagi segera; tanpa ini `dijadwalkan_pada` yang masih terisi
            // membuatnya tertahan sampai masa tenggang 10 menit lewat, padahal
            // tidak ada yang perlu ditunggu.
            $sasaran->update(['dijadwalkan_pada' => null, 'wa_device_id' => null]);

            return;
        }

        $isi = PenyusunPesan::susun($kampanye->pesan, [
            'nama' => $sasaran->nama,
            'nomor' => $sasaran->nomor,
        ]);

        $hasil = $this->kirimSesuaiJenis($mpwa, $kampanye, $device->nama, $sasaran->nomor, $isi);

        if ($hasil['ok']) {
            $sasaran->update([
                'status' => Sasaran::STATUS_TERKIRIM,
                'wa_device_id' => $device->id,
                'pesan_terkirim' => $isi,
                'alasan' => null,
                'dikirim_pada' => now(),
            ]);

            // Log inilah sumber kebenaran seluruh kuota harian.
            WaSendLog::create([
                'wa_device_id' => $device->id,
                'tujuan' => $sasaran->nomor,
                // Teks yang BENAR-BENAR terkirim, bukan cetakannya. Spintax dan
                // penanda {nama}/{nomor} diurai saat kirim, jadi tiap penerima
                // menerima kalimat yang berbeda — dan tanpa disimpan di sini,
                // apa yang sesungguhnya dikirim tidak tercatat di mana pun.
                'isi' => $isi,
                'tipe' => $kampanye->jenis_pesan ?? WaSendLog::TIPE_TEKS,
                'asal' => WaSendLog::ASAL_KAMPANYE,
                'status' => WaSendLog::STATUS_SENT,
                'dikirim_at' => now(),
            ]);

            $device->update([
                'terakhir_kirim_at' => now(),
                // Jalur cadangan tidak lewat penyusun slot, jadi jadwal nomor
                // ini harus dimajukan di sini. Tanpa itu, nomor yang menolong
                // sasaran orang lain bisa langsung dipakai lagi tanpa jeda.
                ...($dariCadangan
                    ? ['kirim_berikutnya_pada' => now()->addSeconds($penjaga->jedaBerikutnya($kampanye))]
                    : []),
            ]);

            // Catat juga ke percakapan, supaya Inbox memuat riwayat yang UTUH:
            // pesan kampanye → balasan penerima → balasan otomatis → balasan
            // manual, semuanya di satu thread. Tanpa ini, thread mulai dari
            // balasan penerima dan tak ada konteks apa yang dia balas.
            $percakapan = Percakapan::firstOrCreate(
                ['wa_device_id' => $device->id, 'nomor' => $sasaran->nomor],
                ['nama' => $sasaran->nama, 'kampanye_id' => $kampanye->id],
            );

            if (! $percakapan->kampanye_id) {
                $percakapan->update(['kampanye_id' => $kampanye->id]);
            }

            $percakapan->catat(Pesan::KELUAR, $isi, Pesan::SUMBER_KAMPANYE, $kampanye->id);

            // Satu keberhasilan mengembalikan circuit breaker ke nol.
            $kampanye->update(['gagal_beruntun' => 0]);

            return;
        }

        $alasan = $hasil['pesan'] ?? 'Gerbang menolak pesan.';

        // Kirim gagal. Pertanyaannya: salah nomor PENGIRIM, atau salah nomor
        // TUJUAN? Dua-duanya perlu perlakuan yang sama sekali berbeda, dan
        // menebaknya dari teks pesan error terbukti keliru — gerbang hanya
        // menyebut "Check your connection" kalau ada exception; sesi yang mati
        // diam-diam cuma membalas "Failed to send message!". Jadi jangan
        // menebak: tanyakan langsung ke gerbang, dan buktikan jawabannya.
        $vonis = $pemeriksa->periksa($device)->vonis;

        if ($vonis->nomornyaBermasalah()) {
            $device->update(['status' => WaDevice::STATUS_DISCONNECTED]);

            Log::warning("Nomor {$device->nama} ditepikan ({$vonis->value}): kirim gagal dan sesinya tidak terbukti hidup.");

            // Sasaran DIBIARKAN menunggu — bukan dihitung gagal. Yang bermasalah
            // nomor pengirimnya, bukan orang ini, jadi tidak adil membakar jatah
            // percobaannya. Tik berikutnya akan mengambilnya lagi, dan karena
            // nomor tadi sudah ditandai terputus, PemilihNomor otomatis memilih
            // nomor lain.
            //
            // `gagal_beruntun` juga sengaja TIDAK dinaikkan. Kalau dinaikkan,
            // satu nomor yang mati bisa menjeda kampanye yang sebenarnya masih
            // punya belasan nomor sehat — persis kebalikan dari yang diinginkan.
            // `dijadwalkan_pada` dikosongkan supaya penjadwal boleh mengambilnya
            // lagi di tik berikutnya. Kalau dibiarkan, sasaran ini baru
            // dijadwalkan ulang setelah masa tunggu 10 menit — padahal tidak ada
            // yang perlu ditunggu, cukup ganti nomor pengirim.
            // Penetapan nomornya ikut dilepas: kalau tidak, tik berikutnya
            // menjadwalkannya lagi ke nomor yang baru saja terbukti mati.
            $sasaran->update([
                'alasan' => "Nomor pengirim {$device->nama} terputus — dialihkan ke nomor lain.",
                'dijadwalkan_pada' => null,
                'wa_device_id' => null,
            ]);

            WaSendLog::create([
                'wa_device_id' => $device->id,
                'tujuan' => $sasaran->nomor,
                'status' => WaSendLog::STATUS_FAILED,
                'pesan_error' => "[nomor pengirim bermasalah: {$vonis->value}] {$alasan}",
                'dikirim_at' => now(),
            ]);

            return;
        }

        // GERBANG SEDANG MENOLAK MENJAWAB (429/5xx) — bukan salah siapa-siapa.
        //
        // Vonis TIDAK_DIUJI berarti kita TIDAK TAHU keadaan nomor pengirim.
        // Tanpa cabang ini ia lolos ke `tanganiGagal()` di bawah, yang
        // membakar jatah percobaan sasaran (3x → GAGAL PERMANEN) dan menaikkan
        // `gagal_beruntun` (8x → seluruh kampanye dijeda). Padahal yang terjadi
        // cuma gerbang kewalahan sesaat. Itu bertentangan langsung dengan
        // prinsip yang sudah dipakai di cabang "nomor pengirim bermasalah" di
        // atas: kegagalan sisi PENGIRIM tidak boleh dibebankan ke data SASARAN.
        if ($vonis === VonisNomor::TIDAK_DIUJI) {
            // Mundurkan jadwal nomor ini supaya laju ikut turun — kalau tidak,
            // tik berikutnya menembak lagi dengan laju sama dan 429-nya awet.
            $device->update([
                'kirim_berikutnya_pada' => now()->addSeconds($penjaga->jedaBerikutnya($kampanye)),
            ]);

            // Sasaran dilepas kembali ke antrean: tetap MENUNGGU, jatah
            // percobaan utuh, circuit breaker tidak disentuh.
            $sasaran->update([
                'alasan' => 'Gerbang sedang membatasi permintaan — dicoba lagi.',
                'dijadwalkan_pada' => null,
                'wa_device_id' => null,
            ]);

            Log::info("Sasaran {$sasaran->nomor} ditunda: gerbang menolak menjawab (rate limit).");

            return;
        }

        // Nomor tujuan HANYA boleh divonis tidak terdaftar kalau nomor
        // pengirimnya TERBUKTI hidup barusan.
        //
        // Kalau vonisnya `tidak_diuji` (gerbang menolak menjawab karena laju),
        // jawaban `check-number` tidak bisa dipercaya: pengecekan itu menempuh
        // sesi pengirim yang sama, jadi sesi yang bermasalah menghasilkan
        // "tidak terdaftar" untuk nomor yang sebenarnya ada. Vonis itu
        // PERMANEN — sasaran ditandai dilewati dan tidak pernah dicoba lagi —
        // jadi menebak di sini berarti membuang kontak yang sah.
        //
        // Terbukti di produksi 7 Agu 2026 pada jeda 2 detik: 30 kontak yang
        // sudah tervalidasi valid ikut ditandai "tidak terdaftar".
        if ($vonis === VonisNomor::AKTIF && $mpwa->cekNomor($device->nama, $sasaran->nomor) === false) {
            // PENJAGA KEDUA — vonis "tidak terdaftar" TIDAK boleh mengalahkan
            // validasi yang sudah membuktikan sebaliknya.
            //
            // Penjaga di atas (`vonis === AKTIF`) ternyata belum cukup. Sesi
            // pengirim bisa LULUS uji hidup dan tetap menjawab salah untuk nomor
            // orang lain — terutama pada detik-detik menjelang ia sendiri
            // dihapus WhatsApp. Terukur di produksi 8 Agu 2026: dari 193 sasaran
            // yang dibuang sebagai "tidak terdaftar", 193 — seluruhnya — sudah
            // bertanda `valid` di daftar kontak. Bukan sebagian: semuanya.
            //
            // Karena vonis ini PERMANEN, satu jawaban dari sesi yang BARUSAN
            // GAGAL mengirim tidak boleh cukup untuk membuang kontak yang sudah
            // terbukti ada. Diperlakukan sebagai kegagalan kirim biasa: dicoba
            // lagi, dan kalau memang terus gagal ia berakhir sebagai `gagal`
            // (jujur: "kami tidak berhasil mengirim") — bukan `dilewati` yang
            // menuduh orangnya tidak punya WhatsApp.
            if ($this->pernahTerbuktiValid($sasaran)) {
                Log::warning("Sasaran {$sasaran->nomor} dijawab 'tidak terdaftar' oleh {$device->nama}, padahal validasi bilang valid — tidak dibuang.");

                $this->tanganiGagal($sasaran, $kampanye, $device->id,
                    'Gerbang menjawab nomor ini tidak terdaftar, padahal validasi sebelumnya membuktikan ada. Tidak dibuang — dicoba lagi.',
                    $isi);

                return;
            }

            $sasaran->update([
                'status' => Sasaran::STATUS_DILEWATI,
                'alasan' => 'Nomor tidak terdaftar di WhatsApp.',
                'wa_device_id' => $device->id,
            ]);

            // Tidak dihitung sebagai kegagalan beruntun: sasaran yang memang
            // tidak ada bukan pertanda ada yang rusak di sistem, dan tidak
            // boleh ikut menjeda kampanye lewat circuit breaker.
            $kampanye->update(['gagal_beruntun' => 0]);

            Log::info("Sasaran {$sasaran->nomor} dilewati: tidak terdaftar di WhatsApp.");

            return;
        }

        $this->tanganiGagal($sasaran, $kampanye, $device->id, $alasan, $isi);
    }

    /**
     * Nomor tujuan ini sudah pernah TERBUKTI terdaftar di WhatsApp?
     *
     * Dicari lewat `kontak_id` kalau sasarannya memang berasal dari daftar
     * kontak; kalau tidak, lewat nomornya — sasaran bisa dibuat manual
     * sementara nomor yang sama sudah tervalidasi di daftar lain.
     */
    private function pernahTerbuktiValid(Sasaran $sasaran): bool
    {
        if ($sasaran->kontak_id) {
            return Kontak::query()
                ->whereKey($sasaran->kontak_id)
                ->where('status', Kontak::STATUS_VALID)
                ->exists();
        }

        return Kontak::query()
            ->where('nomor', $sasaran->nomor)
            ->where('status', Kontak::STATUS_VALID)
            ->exists();
    }

    /**
     * Menembak jenis pesan yang dipilih kampanye.
     *
     * Cabang `default` SENGAJA jatuh ke teks: `pesan` selalu terisi — untuk
     * jenis non-teks isinya ringkasan yang disusun antarmuka ("[lokasi]
     * -6.9,107.6"). Jadi jenis yang belum ditangani tidak membuat kampanye
     * berhenti, tapi mengirim ringkasan itu apa adanya ke seluruh daftar.
     * Karena itu KampanyeController::JENIS_DIDUKUNG harus selalu sama persis
     * dengan daftar cabang di bawah — bukan superset-nya.
     *
     * Spintax dan penanda {nama}/{nomor} sudah diurai di $isi oleh pemanggil,
     * jadi jenis yang punya teks (teks, tombol, daftar, dan caption media)
     * ikut menikmatinya tanpa perlu diurai dua kali.
     */
    private function kirimSesuaiJenis(
        MpwaClient $mpwa,
        Kampanye $kampanye,
        string $namaDevice,
        string $tujuan,
        string $isi,
    ): array {
        $m = $kampanye->pesan_media ?? [];

        // Footer panel jenis (tombol/daftar) MENANG atas kolom footer wizard.
        // Kolom itu hanya tampil untuk jenis teks & media, jadi nilai yang
        // tertinggal di sana dari jenis sebelumnya bukan yang diketik terakhir.
        $footer = isset($m['footer']) && $m['footer'] !== ''
            ? (string) $m['footer']
            : ($kampanye->footer ?: null);

        return match ($kampanye->jenis_pesan) {
            'media' => $mpwa->kirimMedia(
                $namaDevice, $tujuan,
                (string) ($m['url'] ?? ''), (string) ($m['tipe'] ?? 'image'),
                trim((string) ($m['caption'] ?? '')) !== '' ? $isi : null,
            ),
            'stiker' => $mpwa->kirimStiker($namaDevice, $tujuan, (string) ($m['url'] ?? '')),
            'lokasi' => $mpwa->kirimLokasi($namaDevice, $tujuan,
                (float) ($m['latitude'] ?? 0), (float) ($m['longitude'] ?? 0)),
            'vcard' => $mpwa->kirimVcard($namaDevice, $tujuan,
                (string) ($m['nama'] ?? ''), (string) ($m['telepon'] ?? '')),
            'polling' => $mpwa->kirimPolling($namaDevice, $tujuan,
                (string) ($m['pertanyaan'] ?? ''), (array) ($m['pilihan'] ?? []), (bool) ($m['boleh_banyak'] ?? false)),
            'tombol' => $mpwa->kirimTombol($namaDevice, $tujuan,
                $isi, (array) ($m['tombol'] ?? []), $footer,
                is_string($m['gambar'] ?? null) ? $m['gambar'] : null),
            'daftar' => $mpwa->kirimDaftar($namaDevice, $tujuan,
                $isi, (array) ($m['bagian'] ?? []), (string) ($m['label_tombol'] ?? ''), $footer,
                is_string($m['gambar'] ?? null) ? $m['gambar'] : null),
            default => $mpwa->kirimTeks($namaDevice, $tujuan, $isi, $kampanye->footer),
        };
    }

    private function tanganiGagal(Sasaran $sasaran, Kampanye $kampanye, int $deviceId, string $alasan, ?string $isi = null): void
    {
        $sasaran->increment('percobaan');
        $sasaran->update(['alasan' => $alasan]);

        if ($sasaran->percobaan >= self::MAKS_PERCOBAAN) {
            $sasaran->update(['status' => Sasaran::STATUS_GAGAL]);
        }

        WaSendLog::create([
            'wa_device_id' => $deviceId,
            'tujuan' => $sasaran->nomor,
            // Teks yang SEDANG dikirim saat gagal. Tanpa ini seluruh baris gagal
            // menyimpan isi NULL — dan karena mayoritas baris produksi memang
            // berstatus gagal, pertanyaan "pesan apa yang gagal terkirim" tidak
            // terjawab justru pada baris yang paling perlu diperiksa.
            'isi' => $isi,
            'tipe' => $kampanye->jenis_pesan ?? 'teks',
            'status' => WaSendLog::STATUS_FAILED,
            'pesan_error' => $alasan,
            'dikirim_at' => now(),
        ]);

        $kampanye->increment('gagal_beruntun');

        // Circuit breaker. Gagal beruntun tanpa satu pun sukses hampir selalu
        // berarti masalah di gerbang atau nomor yang logout diam-diam — bukan
        // nomor tujuan yang kebetulan bermasalah. Lebih baik berhenti daripada
        // membakar seluruh daftar dan menaikkan rasio gagal nomor pengirim.
        $ambang = (int) config('whatsapp.circuit_breaker.ambang', 8);

        if ($kampanye->fresh()->gagal_beruntun >= $ambang) {
            $kampanye->update([
                'status' => Kampanye::STATUS_JEDA,
                'alasan_jeda' => "Dihentikan otomatis setelah {$ambang} kegagalan beruntun. Periksa nomor pengirim dan gerbang.",
            ]);

            Log::warning("Kampanye {$kampanye->id} dijeda otomatis: {$ambang} gagal beruntun.");
        }
    }
}
