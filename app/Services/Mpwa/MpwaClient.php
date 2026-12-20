<?php

namespace App\Services\Mpwa;

use App\Models\WaDevice;
use App\Support\NomorWhatsApp;
use App\Support\UrlGerbangAman;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Pembungkus HTTP untuk gerbang MPWA.
 *
 * Kelas ini TIPIS dan sengaja bodoh: tidak menyentuh database, tidak tahu soal
 * kuota, warmup, atau jadwal. Semua keputusan "boleh kirim atau tidak" ada di
 * WaThrottle. Tujuannya satu: kontrak HTTP yang konsisten dan bisa dipalsukan
 * saat pengujian.
 *
 * Catatan lapangan tentang MPWA v15 (sudah diverifikasi langsung ke gerbang):
 *  - Base URL TANPA awalan /api.
 *  - `/generate-qr` hanya menerima GET, dan membalas status:"qrcode" saat sukses
 *    (versi lama membalas status:false meski berhasil — dua-duanya ditangani).
 *  - `/generate-qr` adalah SATU TEMBAKAN: tiap panggilan memulai sesi pemasangan
 *    BARU. Jangan pernah memanggilnya berulang untuk "menyegarkan" QR — pakai
 *    infoDevice() untuk memantau status.
 *  - `/info-devices` memakai parameter `number`, BUKAN `sender`.
 *  - Endpoint kirim memakai `sender`, dan `number` boleh berisi banyak tujuan
 *    dipisah tanda `|`.
 */
class MpwaClient
{
    /**
     * Tipe media yang boleh dikirim.
     *
     * DAFTAR PUTIH, dan itu disengaja (security.md). Gerbang sendiri tidak
     * punya daftar tipe: apa pun selain 'audio'/'image'/'video' jatuh ke jalur
     * dokumen. Jadi salah ketik 'gambar' TIDAK ditolak gerbang — ia terkirim ke
     * pelanggan sebagai lampiran dokumen, dan itu baru ketahuan setelah
     * pesannya sampai.
     */
    public const TIPE_MEDIA = ['image', 'video', 'audio', 'document'];

    /**
     * Batas pilihan satu polling di WhatsApp.
     *
     * Kelebihan pilihan tidak ditolak gerbang; ia ditolak WhatsApp setelah
     * pesannya terlanjur dibangun, dan yang sampai ke sini cuma 'Check your
     * whatsapp connection' — pesan yang menuduh sesi padahal datanya yang
     * salah.
     */
    private const MAKS_PILIHAN_POLLING = 12;

    /**
     * Tipe tombol: penamaan domain (Indonesia) → nilai yang dimengerti gerbang.
     *
     * Dijaga daftar putih karena tipe di luar keempat nilai ini menghasilkan
     * `buttonParamsJson` KOSONG di gerbang: tombolnya tetap terkirim, tampak
     * normal, tapi tidak melakukan apa-apa saat ditekan — tanpa satu pun galat.
     */
    private const TIPE_TOMBOL = [
        'balas' => 'reply',
        'reply' => 'reply',
        'tautan' => 'url',
        'url' => 'url',
        'salin' => 'copy',
        'copy' => 'copy',
        'telepon' => 'call',
        'call' => 'call',
    ];

    /**
     * Gambar header bawaan untuk pesan tombol & daftar — gambar putih polos.
     * Alasan ia harus ada sama sekali ditulis di gambarHeader().
     */
    private const GAMBAR_HEADER_BAWAAN = 'https://placehold.co/600x400/ffffff/ffffff.png';

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly int $timeout = 8,
        private readonly bool $langsung = false,
        private readonly string $gerbangUrl = '',
        private readonly string $gerbangSecret = '',
    ) {
        if ($this->baseUrl === '') {
            throw new RuntimeException('MPWA_BASE_URL belum diisi.');
        }
    }

    public static function fromConfig(): self
    {
        return new self(
            baseUrl: rtrim((string) config('services.mpwa.base_url'), '/'),
            apiKey: (string) (config('services.mpwa.api_key') ?? ''),
            timeout: (int) (config('services.mpwa.timeout') ?? 8),
            langsung: (bool) config('whatsapp.gerbang.langsung', false),
            gerbangUrl: (string) config('whatsapp.gerbang.url', ''),
            gerbangSecret: (string) config('whatsapp.gerbang.secret', ''),
        );
    }

    /**
     * Ambil QR untuk menautkan nomor.
     *
     * PANGGIL SEKALI SAJA per sesi scan. `force` membuat device kalau belum ada
     * di gerbang.
     *
     * @return array{ok: bool, qr: ?string, terhubung: bool, pesan: ?string, mentah: array}
     */
    public function generateQr(string $namaDevice, bool $force = true, ?string $webhook = null): array
    {
        // `webhook` bukan parameter bawaan MPWA — gerbang ini ditambal supaya
        // menerimanya, karena MPWA tidak menyediakan cara menyetel webhook
        // lewat API dan tanpa itu pesan masuk tidak terkirim ke mana pun.
        if ($this->modeLangsung()) {
            // Di DANWA baris device sudah ada di `wa_devices` (dibuat
            // DeviceController), jadi tidak ada lagi "buat device kalau belum
            // ada" seperti di MPWA — yang tersisa hanya menyetel webhook dan
            // meminta QR.
            //
            // Webhook disimpan LANGSUNG ke kolomnya. Dulu ini menuntut tambalan
            // pada /generate-qr karena MPWA tidak punya cara menyetelnya lewat
            // API; sekarang kolomnya ada di tabel kita sendiri.
            if ($webhook !== null) {
                WaDevice::query()
                    ->where('nama', $namaDevice)
                    ->update(['webhook' => $webhook]);
            }

            $response = $this->gerbang('/backend-generate-qr', ['token' => $namaDevice]);
        } else {
            $response = $this->tembak(fn (PendingRequest $r) => $r->get($this->url('/generate-qr'), array_filter([
                'api_key' => $this->apiKey,
                'device' => $namaDevice,
                'force' => $force ? 'true' : 'false',
                'webhook' => $webhook,
            ], fn ($v) => $v !== null)));
        }

        $data = $this->payload($response);

        $qr = $data['qrcode']
            ?? $data['qr']
            ?? $data['data']['qrcode']
            ?? $data['data']['qr']
            ?? null;

        $pesan = $data['message'] ?? $data['msg'] ?? null;

        // "Device already connected!" bukan kegagalan — nomornya memang sudah tertaut.
        // Bentuk balasan berbeda antara dua jalur:
        //   perantara MPWA : message "Device already connected!"
        //   gerbang langsung: {status:true, qrcode:null, message:"Connected"}
        // JANGAN pakai `mengandung($pesan, 'connected')` — 'Disconnected' MEMUAT
        // 'connected', jadi balasan gerbang untuk sesi MATI akan terbaca sebagai
        // "sudah tersambung". Sempat masuk lalu dibuang saat telaah.
        //
        // Pembedanya yang benar adalah `status`, bukan kata di dalam pesan:
        //   sudah tersambung : {status:true,  qrcode:null, message:'Connected'}
        //   tidak tersambung : {status:false, qrcode:null, message:'Disconnected'}
        $sudahTerhubung = $this->mengandung($pesan, 'already connected')
            || ($data['status'] ?? null) === 'connected'
            || (($data['status'] ?? null) === true && $qr === null);

        return [
            'ok' => $response->successful() && ($qr !== null || $sudahTerhubung),
            'qr' => $qr,
            'terhubung' => $sudahTerhubung,
            'pesan' => $pesan,
            'mentah' => $data,
        ];
    }

    /**
     * Status satu device di gerbang. Read-only — aman dipanggil berulang,
     * dan inilah yang dipakai untuk polling saat menunggu QR discan.
     *
     * @return array{ok: bool, status: ?string, webhook: ?string, mentah: array}
     */
    public function infoDevice(string $namaDevice): array
    {
        if ($this->modeLangsung()) {
            return $this->infoDeviceLokal($namaDevice);
        }

        $response = $this->tembak(fn (PendingRequest $r) => $r->get($this->url('/info-devices'), [
            'api_key' => $this->apiKey,
            'number' => $namaDevice,
        ]));

        $data = $this->payload($response);
        $info = $data['info'][0] ?? null;

        return [
            'ok' => (bool) ($data['status'] ?? false) && $info !== null,
            'status' => $info['status'] ?? null,   // "Connected" | "Disconnect"
            'webhook' => $info['webhook'] ?? null,
            // Kode HTTP-nya ikut dibawa supaya pemanggil bisa membedakan
            // "gerbang bilang nomornya mati" dari "gerbang menolak menjawab".
            // Gerbang membatasi 60 permintaan/menit; pada laju kirim tinggi,
            // penolakan karena laju (429) gampang disalahartikan sebagai nomor
            // terputus — dan itu akan menepikan nomor yang sebenarnya sehat.
            'kode' => $response->status(),
            'mentah' => $data,
        ];
    }

    /**
     * Seluruh device milik api_key ini.
     *
     * @return array<int, array<string, mixed>>
     */
    public function semuaDevice(): array
    {
        if ($this->modeLangsung()) {
            // Bentuknya sengaja dibuat sama dengan balasan gerbang lama supaya
            // statusSemuaDevice() dan SelaraskanNomor tidak perlu diubah.
            return WaDevice::query()
                ->get(['nama', 'status_gerbang', 'webhook'])
                ->map(fn ($d) => [
                    'body' => $d->nama,
                    'status' => $d->status_gerbang,
                    'webhook' => $d->webhook,
                ])
                ->all();
        }

        $response = $this->tembak(fn (PendingRequest $r) => $r->get($this->url('/info-devices'), [
            'api_key' => $this->apiKey,
        ]));

        return $this->payload($response)['info'] ?? [];
    }

    /**
     * Putuskan sesi WhatsApp. Device tetap ada di gerbang.
     */
    public function logoutDevice(string $namaDevice): bool
    {
        $response = $this->modeLangsung()
            ? $this->gerbang('/backend-logout-device', ['token' => $namaDevice])
            : $this->tembak(fn (PendingRequest $r) => $r->asForm()->post($this->url('/logout-device'), [
                'api_key' => $this->apiKey,
                'sender' => $namaDevice,
            ]));

        return $response->successful();
    }

    /**
     * Hapus device dari gerbang berikut kredensial sesinya.
     *
     * `force` HARUS boolean asli — gerbang memeriksanya dengan `=== true`,
     * jadi form-encoded "true" (string) tidak berpengaruh. Karena itu di sini
     * dikirim sebagai JSON, bukan form.
     */
    public function hapusDevice(string $namaDevice, bool $force = true): bool
    {
        if ($this->modeLangsung()) {
            // Di DANWA tidak ada lagi "baris device milik gerbang" yang
            // terpisah — gerbang membaca `wa_devices` yang sama. Menghapus
            // barisnya adalah urusan DeviceController (yang juga menangani
            // cascade), jadi di sini cukup pastikan SESINYA diputus.
            //
            // Ini SENGAJA tidak menghapus baris: `wa_devices` punya tiga FK
            // masuk ON DELETE CASCADE (kampanye_wa_device, percakapan,
            // wa_send_logs) — dan wa_send_logs adalah satu-satunya sumber
            // kuota. Menghapus dari sini akan membuang riwayat kirim nomor itu
            // sebagai efek samping yang tak terlihat pemanggil.
            return $this->logoutDevice($namaDevice);
        }

        $response = $this->tembak(fn (PendingRequest $r) => $r->post($this->url('/delete-device'), [
            'api_key' => $this->apiKey,
            'sender' => $namaDevice,
            'force' => $force,
        ]));

        return $response->successful();
    }

    /**
     * Apakah nomor tujuan benar-benar terdaftar di WhatsApp.
     * Dipakai sebagai gerbang anti-ban sebelum kirim.
     */
    public function cekNomor(string $namaDevice, string $tujuan): ?bool
    {
        return $this->cekNomorRinci($namaDevice, $tujuan)['ada'];
    }

    /**
     * Sama seperti cekNomor, tapi ikut membawa kode HTTP-nya.
     *
     * Diperlukan karena `null` punya DUA arti yang sangat berbeda: "WhatsApp
     * menjawab dan nomornya tidak bisa dipastikan" versus "gerbang menolak
     * menjawab sama sekali". Menyamakan keduanya berakibat fatal pada laju
     * kirim tinggi — penolakan karena laju (429) terbaca sebagai sesi bisu,
     * lalu nomor pengirim yang sebenarnya sehat ikut ditepikan.
     *
     * `ada` hanya bernilai `true` (terbukti ada) atau `null` (belum bisa
     * dipastikan). Ia TIDAK PERNAH `false` — lihat penjelasan panjang di badan
     * fungsi: gerbang tidak punya cara melaporkan "terbukti tidak terdaftar".
     * `pengirim_bermasalah` diisi `true` bila ketidakpastiannya berasal dari
     * sesi pengirim, bukan dari nomor tujuan.
     *
     * @return array{ada: ?bool, kode: int, pengirim_bermasalah?: bool}
     */
    public function cekNomorRinci(string $namaDevice, string $tujuan): array
    {
        if ($this->modeLangsung()) {
            $response = $this->gerbang('/backend-check-number', [
                'token' => $namaDevice,
                'number' => $tujuan,
            ]);
            $kode = $response->status();
            $data = $this->payload($response);
            // BENTUK BALASAN BERBEDA: gerbang memakai kunci `active`, sedangkan
            // perantara PHP lama membungkusnya jadi `msg`. Disamakan di sini
            // supaya seluruh penguraian di bawah tetap satu jalur.
            $data['msg'] = $data['active'] ?? null;
        } else {
            $response = $this->tembak(fn (PendingRequest $r) => $r->asForm()->post($this->url('/check-number'), [
                'api_key' => $this->apiKey,
                'sender' => $namaDevice,
                'number' => $tujuan,
            ]));
            $kode = $response->status();
            $data = $this->payload($response);
        }

        if (! ($data['status'] ?? false)) {
            return ['ada' => null, 'kode' => $kode]; // tidak bisa dipastikan
        }

        $msg = $data['msg'] ?? null;

        if (is_array($msg) && array_key_exists('exists', $msg)) {
            return ['ada' => (bool) $msg['exists'], 'kode' => $kode];
        }

        // `false` DARI GERBANG BUKAN VONIS TENTANG NOMOR TUJUAN — ia sinyal
        // bahwa SESI PENGIRIM yang bermasalah. Karena itu ia dipetakan ke
        // `null` ("tidak bisa dipastikan"), bukan diteruskan apa adanya.
        //
        // Buktinya ada di pustaka Baileys, dan ini berlaku sejak versi 7:
        //   USyncContactProtocol::parser  -> `node.attrs.type === 'in'`
        //                                    (false untuk nomor tak terdaftar)
        //   Socket/socket.js onWhatsApp   -> `results.list.filter(a => !!a.contact)`
        //
        // Baris kedua itu MEMBUANG entri yang bernilai false. Jadi nomor yang
        // tidak terdaftar menghasilkan ARRAY KOSONG, bukan `false`. Di gerbang,
        // `const [isOnWhatsApp] = []` menjadikannya `undefined`, JSON membuang
        // kunci yang undefined, dan di sini ia tiba sebagai `null`.
        //
        // Satu-satunya cara `false` sampai ke sini adalah lewat dua `return
        // false` di `isExist` gerbang: saat `connectWaBeforeSend` gagal, dan
        // saat blok catch. Dua-duanya kegagalan sisi PENGIRIM.
        //
        // Sebelum perbaikan ini, `false` diteruskan sebagai vonis sisi tujuan
        // dan tiga tempat memperlakukannya sebagai bukti nomor tujuan tidak
        // ada — semuanya menghasilkan keputusan PERMANEN dari sebab sementara:
        //   - KirimSatuPesanJob : sasaran ditandai DILEWATI "tidak terdaftar"
        //   - ValidasiKontakJob : kontak ditandai TIDAK_VALID
        //   - PemeriksaNomor    : sesi yang tidak bisa disambung justru
        //                         disertifikasi AKTIF
        // Itu kelas kesalahan yang sama dengan kaskade 193 kontak 8 Agu 2026.
        //
        // KONSEKUENSI YANG DISENGAJA: lewat jalur ini, "terbukti tidak
        // terdaftar" memang TIDAK BISA dibuktikan — Baileys tidak pernah
        // melaporkannya. Vonis yang jujur hanya "ada" atau "belum bisa
        // dipastikan". Kode yang menuntut bukti ketiadaan harus mencari sumber
        // lain, bukan mengandalkan nilai balik ini.
        if ($msg === false) {
            return ['ada' => null, 'kode' => $kode, 'pengirim_bermasalah' => true];
        }

        return ['ada' => is_bool($msg) ? $msg : null, 'kode' => $kode];
    }

    /**
     * Kirim satu pesan teks.
     *
     * @return array{ok: bool, pesan: ?string, mentah: array}
     */
    public function kirimTeks(string $namaDevice, string $tujuan, string $isi, ?string $footer = null): array
    {
        $payload = [
            'api_key' => $this->apiKey,
            'sender' => $namaDevice,
            'number' => $tujuan,
            'message' => $isi,
        ];

        if ($footer !== null && $footer !== '') {
            $payload['footer'] = $footer;
        }

        // MODE LANGSUNG: /backend-send-text menerima token/number/text dan
        // membalas {status, data} atau {status:false, message}. MpwaClient sudah
        // membaca `message` sebagai cadangan `msg`, jadi penguraian di bawah
        // berlaku untuk kedua jalur tanpa diubah.
        $response = $this->modeLangsung()
            ? $this->gerbang('/backend-send-text', [
                'token' => $namaDevice,
                'number' => $tujuan,
                'msgid' => '',
                'text' => $isi.($footer ? "\n\n> _".$footer.'_' : ''),
            ])
            : $this->tembak(fn (PendingRequest $r) => $r->asForm()->post($this->url('/send-message'), $payload));

        return $this->hasilKirim($response, 'teks');
    }

    /*
    |--------------------------------------------------------------------------
    | Jenis pesan selain teks
    |--------------------------------------------------------------------------
    | Semua metode di bawah HANYA berjalan pada mode langsung (endpoint
    | /backend-* milik proses Node). Alasannya ditulis panjang di
    | tanpaPerantara().
    |
    | Kontraknya dibaca dari sumber gerbang (gateway/server/controllers/index.js,
    | whatsapp.js, lib/helper.js), bukan dari dokumentasi — dan sumbernya penuh
    | jebakan yang tidak terlihat dari nama endpoint. Empat yang paling sering
    | menggigit, dan ditangani di seluruh metode di bawah:
    |
    |  1. TIGA endpoint tidak punya try/catch sama sekali (media, stiker,
    |     tombol). Kegagalan apa pun di dalamnya keluar sebagai HTTP 500
    |     ber-body HTML Express, BUKAN JSON. Karena itu hasilKirim() wajib
    |     punya jalan keluar untuk balasan non-JSON.
    |  2. Guard controller memakai TRUTHINESS JavaScript, jadi angka 0 dibaca
    |     "parameter tidak ada" — paling menggigit di latitude/longitude dan
    |     `countable` polling.
    |  3. Beberapa endpoint menuntut field yang TIDAK PERNAH DIPAKAI (`title`
    |     pada daftar, `image` pada tombol). Tidak dikirim = permintaan ditolak.
    |  4. Pesan gagalnya tidak seragam, sampai ke salah ketiknya: 'Check your
    |     parameter', 'Check your parameterr' (tombol & daftar), dan 'Check your
    |     parameterrss' (polling). JANGAN pernah mencocokkan teks itu sebagai
    |     penanda — pakai `status`, seperti yang dilakukan hasilKirim().
    */

    /**
     * Kirim media lewat URL: gambar, video, audio, atau dokumen.
     *
     * $tipe: salah satu dari self::TIPE_MEDIA.
     *
     * JEBAKAN GERBANG yang sudah ditangani di sini:
     *  - `audio` SELALU menjadi voice note; gerbang memaksa ptt:true dan
     *    mimetype audio/mpeg. Field `ptt` di body memang dibaca controller,
     *    tapi dioper ke parameter whatsapp.js bernama `message` yang tidak
     *    pernah dibaca — mengirimnya cuma menyesatkan pembaca kode berikutnya.
     *  - Untuk dokumen, `filename` SELALU diisi dari sini. Kalau dikosongkan,
     *    gerbang menebaknya dengan regex /.*\/(.+?)\./ lalu langsung membaca
     *    `hasil[1]` tanpa memeriksa null — URL tanpa titik sesudah garis miring
     *    terakhir membuat gerbang melempar, dan balasannya jadi HTML 500.
     *  - `caption` dilewatkan randomizeText di gerbang: {a|b} dipilih acak,
     *    {random_text}/{random_num} diganti. Kurung kurawal milik pengguna bisa
     *    tertelan dan TIDAK ada cara meng-escape-nya dari sisi ini.
     *
     * @return array{ok: bool, pesan: ?string, mentah: array}
     */
    public function kirimMedia(string $namaDevice, string $tujuan, string $url, string $tipe, ?string $caption = null): array
    {
        if ($galat = $this->periksaSasaran($namaDevice, $tujuan)) {
            return $galat;
        }

        $tipe = mb_strtolower(trim($tipe));

        if (! in_array($tipe, self::TIPE_MEDIA, true)) {
            return $this->tolak('Tipe media harus salah satu dari: '.implode(', ', self::TIPE_MEDIA).'.');
        }

        if (! $this->urlWeb($url)) {
            return $this->tolak('URL media harus tautan http atau https yang bisa diambil gerbang.');
        }

        if (! $this->modeLangsung()) {
            return $this->tanpaPerantara('media');
        }

        $data = [
            'token' => $namaDevice,
            'number' => $tujuan,
            'type' => $tipe,
            'url' => trim($url),
            'caption' => $caption ?? '',
        ];

        if ($tipe === 'document') {
            $data['filename'] = $this->namaBerkasDari($url);
        }

        return $this->hasilKirim($this->gerbang('/backend-send-media', $data), 'media');
    }

    /**
     * Kirim stiker dari URL gambar (webp dikirim apa adanya, format lain
     * diubah gerbang ke kanvas 512x512).
     *
     * HANYA http/https yang diterima, dan itu keputusan KEAMANAN — bukan
     * kenyamanan. Field-nya memang bernama `url`, tapi gerbang mengujinya
     * dengan /^https?:\/\//i dan MEMBACA BERKAS LOKAL untuk apa pun yang tidak
     * cocok (fs.readFile). Meneruskan masukan pengguna apa adanya berarti
     * siapa pun yang boleh mengirim stiker bisa menyuruh gerbang membaca
     * berkas mana pun di servernya — termasuk kredensial sesi WhatsApp — lalu
     * mengirimkannya keluar sebagai gambar.
     *
     * Catatan lapangan: ekstensi diambil gerbang dengan path.extname(url),
     * jadi URL berparameter query (…/stiker.webp?v=1) TIDAK terbaca .webp dan
     * gambarnya tetap dipaksa lewat Jimp — resize plus encode webp, berat CPU.
     *
     * @return array{ok: bool, pesan: ?string, mentah: array}
     */
    public function kirimStiker(string $namaDevice, string $tujuan, string $url): array
    {
        if ($galat = $this->periksaSasaran($namaDevice, $tujuan)) {
            return $galat;
        }

        if (! $this->urlWeb($url)) {
            return $this->tolak('URL stiker harus tautan http atau https — path berkas di server gerbang tidak diterima.');
        }

        if (! $this->modeLangsung()) {
            return $this->tanpaPerantara('stiker');
        }

        return $this->hasilKirim($this->gerbang('/backend-send-sticker', [
            'token' => $namaDevice,
            'number' => $tujuan,
            'url' => trim($url),
        ]), 'stiker');
    }

    /**
     * Kirim titik lokasi.
     *
     * DIKIRIM SEBAGAI JSON, bukan form. Gerbang meneruskan nilainya apa adanya
     * ke degreesLatitude/degreesLongitude milik Baileys yang menuntut number;
     * lewat form-urlencoded nilainya tiba sebagai STRING dan penyandian proto
     * bisa gagal — balasannya lalu berbunyi 'Check your whatsapp connection',
     * menuduh sesi padahal yang salah tipe datanya.
     *
     * $nama TIDAK dikirim: endpoint /backend-send-location cuma mengenal
     * latitude & longitude, dan Baileys di gerbang dipanggil tanpa field name /
     * address. Parameternya tetap ada supaya pemanggil tidak perlu berubah
     * kalau gerbang kelak ditambal (lihat catatan serah-terima).
     *
     * @return array{ok: bool, pesan: ?string, mentah: array}
     */
    public function kirimLokasi(string $namaDevice, string $tujuan, float $lat, float $lon, ?string $nama = null): array
    {
        if ($galat = $this->periksaSasaran($namaDevice, $tujuan)) {
            return $galat;
        }

        // NAN lolos dari SEMUA perbandingan rentang di bawah (NAN < -90 dan
        // NAN > 90 dua-duanya false), lalu json_encode gagal atas nilai itu.
        // Jadi ia harus dijegal lebih dulu, bukan diandalkan pada rentang.
        if (! is_finite($lat) || ! is_finite($lon)) {
            return $this->tolak('Koordinat harus berupa angka.');
        }

        if ($lat < -90 || $lat > 90) {
            return $this->tolak('Latitude harus antara -90 dan 90.');
        }

        if ($lon < -180 || $lon > 180) {
            return $this->tolak('Longitude harus antara -180 dan 180.');
        }

        // Koordinat 0 itu SAH secara geografi (khatulistiwa / meridian
        // Greenwich) tapi ditolak gerbang: guard-nya `if (latitude && longitude)`
        // membaca angka 0 sebagai "parameter tidak dikirim", dan yang kembali
        // cuma 'Check your parameter' — pesan yang menyesatkan.
        //
        // Sempat dipertimbangkan menggesernya diam-diam ke 0.000001 (~11 cm)
        // supaya lolos guard. Ditolak: mengubah data pengguna tanpa ia tahu
        // adalah harga yang jauh lebih mahal daripada satu pesan galat yang
        // jujur, dan kelak menyulitkan siapa pun yang menelusuri kenapa titiknya
        // bergeser. Kalau titik nol benar-benar dibutuhkan, gerbangnya yang
        // harus ditambal.
        if ($lat === 0.0 || $lon === 0.0) {
            return $this->tolak('Gerbang menolak koordinat bernilai tepat 0. Geser sedikit titiknya atau tambal gerbang.');
        }

        if (! $this->modeLangsung()) {
            return $this->tanpaPerantara('lokasi');
        }

        return $this->hasilKirim($this->gerbang('/backend-send-location', [
            'token' => $namaDevice,
            'number' => $tujuan,
            'latitude' => $lat,
            'longitude' => $lon,
            // Gerbang sempat tidak membaca field ini sama sekali, sehingga label
            // yang diketik pemanggil hilang tanpa jejak sementara API tetap
            // membalas 201 sukses — penerima cuma melihat pin tanpa keterangan
            // dan pemanggil tidak punya cara tahu isiannya diabaikan. Sekarang
            // dibaca (lihat tambalan di gateway/server/controllers/index.js).
            'name' => $nama ?? '',
        ], sebagaiJson: true), 'lokasi');
    }

    /**
     * Kirim satu kartu nama (vCard).
     *
     * $nomorKontak adalah nomor YANG DITULIS DI DALAM KARTU, bukan tujuan —
     * tujuannya tetap $tujuan.
     *
     * Nomornya dinormalkan di sini karena gerbang menempelkannya MENTAH ke dua
     * tempat sekaligus: `waid=<nomor>` dan `TEL:+<nomor>`. Nomor berformat
     * `0812…`, `+62 812-…`, atau berspasi menghasilkan kartu yang tampak benar
     * tapi tidak bisa ditekan untuk memulai chat — kegagalan yang tidak
     * kelihatan sampai penerima mencoba.
     *
     * @return array{ok: bool, pesan: ?string, mentah: array}
     */
    public function kirimVcard(string $namaDevice, string $tujuan, string $namaKontak, string $nomorKontak): array
    {
        if ($galat = $this->periksaSasaran($namaDevice, $tujuan)) {
            return $galat;
        }

        // vCard itu format BARIS: gerbang merangkainya dengan "\n" tanpa
        // escaping. Baris baru pada nama berarti pengirim bisa menyisipkan
        // properti vCard palsu (mis. TEL kedua) ke kartu orang lain. Dibuang di
        // sini, bukan di-escape, supaya yang tampil tetap apa yang diketik.
        $namaKontak = trim(preg_replace('/[\r\n]+/', ' ', $namaKontak) ?? '');

        if ($namaKontak === '') {
            return $this->tolak('Nama kontak wajib diisi.');
        }

        $kontak = NomorWhatsApp::normalisasi($nomorKontak);

        if ($kontak['nomor'] === null) {
            return $this->tolak('Nomor kontak tidak valid: '.$kontak['alasan']);
        }

        if (! $this->modeLangsung()) {
            return $this->tanpaPerantara('kartu nama');
        }

        return $this->hasilKirim($this->gerbang('/backend-send-vcard', [
            'token' => $namaDevice,
            'number' => $tujuan,
            'name' => $namaKontak,
            'phone' => $kontak['nomor'],
        ]), 'kartu nama');
    }

    /**
     * Kirim polling.
     *
     * DIKIRIM SEBAGAI JSON dengan `options` berupa STRING JSON di dalamnya —
     * kelihatan aneh, dan memang harus begitu: gerbang menjalankan
     * JSON.parse(options), jadi array asli (baik lewat options[]=… maupun array
     * JSON) membuatnya melempar SyntaxError dan Express membalas HTML 500.
     * Sementara `countable` harus tetap ANGKA karena ia diteruskan apa adanya
     * ke selectableCount milik Baileys.
     *
     * Catatan: sendPollMessage TIDAK memanggil hook inbox, jadi polling yang
     * kita kirim tidak muncul di riwayat percakapan seperti pesan teks.
     *
     * @param  array<int, mixed>  $pilihan
     * @return array{ok: bool, pesan: ?string, mentah: array}
     */
    public function kirimPolling(string $namaDevice, string $tujuan, string $pertanyaan, array $pilihan, bool $bolehBanyak = false): array
    {
        if ($galat = $this->periksaSasaran($namaDevice, $tujuan)) {
            return $galat;
        }

        $pertanyaan = trim($pertanyaan);

        if ($pertanyaan === '') {
            return $this->tolak('Pertanyaan polling wajib diisi.');
        }

        $opsi = [];

        foreach ($pilihan as $p) {
            if (! is_string($p) && ! is_numeric($p)) {
                return $this->tolak('Pilihan polling harus berupa teks.');
            }

            $teks = trim((string) $p);

            if ($teks !== '') {
                $opsi[] = $teks;
            }
        }

        if (count($opsi) < 2) {
            return $this->tolak('Polling butuh minimal 2 pilihan.');
        }

        if (count($opsi) > self::MAKS_PILIHAN_POLLING) {
            return $this->tolak('Polling maksimal '.self::MAKS_PILIHAN_POLLING.' pilihan.');
        }

        // Suara polling kembali dari WhatsApp sebagai HASH dari teks pilihan,
        // bukan sebagai nomor urut. Dua pilihan yang bunyinya sama persis
        // menghasilkan hash yang sama, dan suaranya tidak bisa lagi dibedakan
        // milik pilihan yang mana.
        if (count(array_unique($opsi)) !== count($opsi)) {
            return $this->tolak('Pilihan polling tidak boleh ada yang sama persis.');
        }

        if (! $this->modeLangsung()) {
            return $this->tanpaPerantara('polling');
        }

        return $this->hasilKirim($this->gerbang('/backend-send-poll', [
            'token' => $namaDevice,
            'number' => $tujuan,
            'name' => $pertanyaan,
            'options' => json_encode($opsi, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            // Guard gerbang menolak `countable` bernilai 0, jadi pilihan
            // tunggal dikirim sebagai 1 — bukan 0.
            'countable' => $bolehBanyak ? count($opsi) : 1,
        ], sebagaiJson: true), 'polling');
    }

    /**
     * Kirim pesan bertombol.
     *
     * Bentuk $tombol yang diterima (dua-duanya boleh dicampur dalam satu
     * daftar):
     *   'Ya, saya minat'                                → tombol balas
     *   ['teks' => 'Buka katalog', 'tipe' => 'tautan', 'url' => 'https://…']
     *   ['teks' => 'Salin kode',   'tipe' => 'salin',  'kode' => 'DISKON10']
     *   ['teks' => 'Telepon kami', 'tipe' => 'telepon','nomor' => '08123…']
     *   ['teks' => 'Ya',           'tipe' => 'balas',  'id' => 'minat']
     *
     * Isi `id` sendiri kalau jawabannya mau dikenali: tanpa id, gerbang
     * memberi ulid acak yang tidak berarti apa pun saat balasan tiba.
     *
     * JEBAKAN: gerbang menjalankan JSON.parse(button) SEBELUM if-guard-nya,
     * jadi `button` yang bukan JSON valid membuat handler melempar sebelum
     * sempat membalas apa pun — hasilnya HTML 500. Karena itu payload di sini
     * selalu dibangun dengan json_encode, tidak pernah dari teks pemanggil.
     *
     * Balasan tombol tiba sebagai interactiveResponseMessage, dan pesan
     * tombolnya sendiri dikirim lewat relayMessage — TIDAK masuk inbox.
     *
     * $gambar adalah TAMBAHAN opsional di ujung, bukan perubahan tanda tangan:
     * semua pemanggil yang memakai lima argumen pertama tetap sah. Ia ada
     * karena gerbang mewajibkan `image` (lihat gambarHeader()) dan pemanggil
     * yang punya gambar sendiri sebaiknya memakai gambarnya, bukan placeholder
     * publik yang menuntut gerbang bisa menembak internet.
     *
     * @param  array<int, mixed>  $tombol
     * @return array{ok: bool, pesan: ?string, mentah: array}
     */
    public function kirimTombol(string $namaDevice, string $tujuan, string $isi, array $tombol, ?string $footer = null, ?string $gambar = null): array
    {
        if ($galat = $this->periksaSasaran($namaDevice, $tujuan)) {
            return $galat;
        }

        if (trim($isi) === '') {
            return $this->tolak('Isi pesan tombol wajib diisi.');
        }

        if ($tombol === []) {
            return $this->tolak('Pesan tombol butuh minimal 1 tombol.');
        }

        [$siap, $galatTombol] = $this->susunTombol($tombol);

        if ($galatTombol !== null) {
            return $this->tolak($galatTombol);
        }

        if ($gambar !== null && $gambar !== '' && ! $this->urlWeb($gambar)) {
            return $this->tolak('URL gambar header harus tautan http atau https.');
        }

        if (! $this->modeLangsung()) {
            return $this->tanpaPerantara('pesan tombol');
        }

        return $this->hasilKirim($this->gerbang('/backend-send-button', [
            'token' => $namaDevice,
            'number' => $tujuan,
            'message' => $isi,
            'button' => json_encode($siap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'footer' => $footer ?? '',
            'image' => $this->gambarHeader($gambar),
        ]), 'pesan tombol');
    }

    /**
     * Kirim pesan daftar pilihan (list message).
     *
     * Bentuk $bagian:
     *   [['judul' => 'Paket', 'baris' => [
     *       ['judul' => 'Paket A', 'deskripsi' => 'Rp10.000', 'id' => 'a'],
     *       'Paket B',
     *   ]]]
     *
     * DUA JEBAKAN yang ditangani di sini:
     *  - `title` WAJIB non-kosong agar lolos guard gerbang, padahal
     *    wa.sendListMessage tidak pernah membacanya. Judul yang benar-benar
     *    tampil diambil dari `buttonText`. Karena itu keduanya diisi
     *    $labelTombol — satu nilai, dua field, supaya tidak ada judul hantu
     *    yang disunting orang tapi tidak pernah muncul.
     *  - Tiap bagian WAJIB punya `rows` berupa array: gerbang memanggil
     *    sectionData.rows.map() tanpa penjagaan. Bagian tanpa rows melempar,
     *    tertangkap try/catch, lalu membalas 'Check your whatsapp connection' —
     *    menuduh sesi padahal bentuk datanya yang salah.
     *
     * $gambar sama seperti pada kirimTombol(): tambahan opsional di ujung,
     * bukan perubahan tanda tangan.
     *
     * @param  array<int, mixed>  $bagian
     * @return array{ok: bool, pesan: ?string, mentah: array}
     */
    public function kirimDaftar(string $namaDevice, string $tujuan, string $isi, array $bagian, string $labelTombol, ?string $footer = null, ?string $gambar = null): array
    {
        if ($galat = $this->periksaSasaran($namaDevice, $tujuan)) {
            return $galat;
        }

        if (trim($isi) === '') {
            return $this->tolak('Isi pesan daftar wajib diisi.');
        }

        if (trim($labelTombol) === '') {
            return $this->tolak('Label tombol daftar wajib diisi.');
        }

        if ($bagian === []) {
            return $this->tolak('Pesan daftar butuh minimal 1 bagian.');
        }

        [$siap, $galatBagian] = $this->susunBagian($bagian);

        if ($galatBagian !== null) {
            return $this->tolak($galatBagian);
        }

        if ($gambar !== null && $gambar !== '' && ! $this->urlWeb($gambar)) {
            return $this->tolak('URL gambar header harus tautan http atau https.');
        }

        if (! $this->modeLangsung()) {
            return $this->tanpaPerantara('pesan daftar');
        }

        return $this->hasilKirim($this->gerbang('/backend-send-list', [
            'token' => $namaDevice,
            'number' => $tujuan,
            'text' => $isi,
            'list' => json_encode($siap, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'title' => $labelTombol,
            'buttonText' => $labelTombol,
            'footer' => $footer ?? '',
            'image' => $this->gambarHeader($gambar),
        ]), 'pesan daftar');
    }

    /**
     * Kirim kartu produk.
     *
     * Kunci $produk yang dikenali (nama Indonesia dan nama field gerbang
     * dua-duanya diterima):
     *   id_produk / product_id   (wajib)
     *   nomor_toko / phone       (wajib) — nomor PEMILIK TOKO, bukan tujuan
     *   judul / product_title
     *   perusahaan / company_name
     *   deskripsi / description
     *   harga / price
     *   harga_coret / old_price
     *   mata_uang / currency     (baku IDR)
     *   gambar / image
     *   pesan / message          (tampil sebagai footer)
     *
     * HARGA DITULIS DALAM RUPIAH PENUH: 10000 untuk Rp10.000. Gerbang yang
     * mengalikannya 1000 (priceAmount1000). Mengirim satuan sen membuat harga
     * tampil seribu kali lipat.
     *
     * Kalau harga DAN harga_coret sama-sama terisi, harga_coret jadi harga
     * asli yang dicoret dan harga jadi harga diskonnya.
     *
     * JEBAKAN: field opsional yang kosong TIDAK boleh ikut dikirim. Gerbang
     * memasang nilai baku dengan `??`, dan `??` hanya menangkap null/undefined
     * — string kosong lolos, lalu `productImage.url = ''` membuat pengiriman
     * gagal dengan pesan 'Check your whatsapp connection'.
     *
     * @param  array<string, mixed>  $produk
     * @return array{ok: bool, pesan: ?string, mentah: array}
     */
    public function kirimProduk(string $namaDevice, string $tujuan, array $produk): array
    {
        if ($galat = $this->periksaSasaran($namaDevice, $tujuan)) {
            return $galat;
        }

        $idProduk = $this->ambil($produk, ['id_produk', 'product_id', 'id']);

        if ($idProduk === '') {
            return $this->tolak('ID produk wajib diisi.');
        }

        $toko = NomorWhatsApp::normalisasi($this->ambil($produk, ['nomor_toko', 'phone', 'nomor']));

        if ($toko['nomor'] === null) {
            return $this->tolak('Nomor toko tidak valid: '.($toko['alasan'] ?? 'wajib diisi.'));
        }

        $harga = $this->ambil($produk, ['harga', 'price']);
        $hargaCoret = $this->ambil($produk, ['harga_coret', 'harga_lama', 'old_price']);

        foreach (['Harga' => $harga, 'Harga coret' => $hargaCoret] as $label => $nilai) {
            if ($nilai !== '' && (! is_numeric($nilai) || (float) $nilai < 0)) {
                return $this->tolak("{$label} produk harus angka dan tidak boleh minus.");
            }
        }

        $gambar = $this->ambil($produk, ['gambar', 'image']);

        if ($gambar !== '' && ! $this->urlWeb($gambar)) {
            return $this->tolak('URL gambar produk harus tautan http atau https.');
        }

        $mataUang = mb_strtoupper($this->ambil($produk, ['mata_uang', 'currency']));

        if ($mataUang !== '' && preg_match('/^[A-Z]{3}$/', $mataUang) !== 1) {
            return $this->tolak('Kode mata uang harus 3 huruf, misal IDR.');
        }

        if (! $this->modeLangsung()) {
            return $this->tanpaPerantara('kartu produk');
        }

        $data = [
            'token' => $namaDevice,
            'number' => $tujuan,
            'product_id' => $idProduk,
            'phone' => $toko['nomor'],
            'product_title' => $this->ambil($produk, ['judul', 'product_title', 'title']),
            'company_name' => $this->ambil($produk, ['perusahaan', 'company_name', 'company']),
            'description' => $this->ambil($produk, ['deskripsi', 'description']),
            'price' => $harga,
            'old_price' => $hargaCoret,
            'currency' => $mataUang,
            'image' => $gambar,
            'message' => $this->ambil($produk, ['pesan', 'message']),
        ];

        return $this->hasilKirim($this->gerbang(
            '/backend-send-product',
            array_filter($data, static fn ($nilai) => $nilai !== ''),
        ), 'kartu produk');
    }

    /**
     * Kirim teks ke Saluran WhatsApp (newsletter) lewat
     * /backend-send-text-channel (P2).
     *
     * Tujuan BUKAN nomor orang: id saluran (digit) atau JID penuh
     * <digit>@newsletter; gerbang menempelkan '@newsletter' sendiri,
     * jadi yang dikirim ke gerbang digitnya saja. Device pengirim
     * harus admin saluran itu — kalau bukan, WhatsApp menolak dan
     * gerbang membalas gagal.
     *
     * Jalur gateway-nya eksperimental (proto plaintext manual di
     * whatsapp.js sendTextChannel) dan belum terverifikasi kirim
     * nyata dari panel; UI melabelinya begitu.
     *
     * @return array{ok: bool, pesan: ?string, mentah: array}
     */
    public function kirimSaluran(string $namaDevice, string $saluran, string $isi): array
    {
        if (trim($namaDevice) === '') {
            return $this->tolak('Nama device pengirim wajib diisi.');
        }
        $id = trim($saluran);
        $id = preg_replace('/@newsletter$/i', '', $id) ?? $id;
        if (! preg_match('/^\d{10,25}$/', $id)) {
            return $this->tolak('ID saluran harus 10–25 digit, atau JID penuh <digit>@newsletter.');
        }
        if (trim($isi) === '' || trim($isi) === '0') {
            return $this->tolak('Isi pesan saluran wajib diisi.');
        }
        if (! $this->modeLangsung()) {
            return $this->tanpaPerantara('saluran');
        }

        return $this->hasilKirim($this->gerbang('/backend-send-text-channel', [
            'token' => $namaDevice,
            'number' => $id,
            'text' => $isi,
        ]), 'saluran');
    }

    /**
     * Selaraskan status seluruh device sekaligus.
     *
     * Satu panggilan mengembalikan semua device, jadi jauh lebih hemat daripada
     * menanyai satu per satu — penting karena gerbang membatasi 60 permintaan
     * per menit per IP untuk SEMUA endpoint.
     *
     * @return array<string, string> nama device => status ("Connected"/"Disconnect")
     */
    /**
     * Daftar grup yang diikuti satu device (backend-getgroups, read-only).
     * Dipakai halaman Grup; pola panggilan sama dengan grup-kelola.py.
     *
     * @return array{ok: bool, grup: list<array>, pesan: ?string}
     */
    public function daftarGrup(string $namaDevice): array
    {
        if (! $this->modeLangsung()) {
            return ['ok' => false, 'grup' => [], 'pesan' => 'Mode gerbang langsung tidak aktif.'];
        }

        $response = $this->gerbang('/backend-getgroups', ['token' => $namaDevice]);
        $data = $this->payload($response);
        // Gateway membalas daftar grup di kunci `data` (handleResponSendMessage);
        // terima juga daftar telanjang untuk berjaga-jaga.
        $grup = $data['data'] ?? (array_is_list($data) ? $data : null);

        if (! $response->successful() || ! is_array($grup)) {
            return ['ok' => false, 'grup' => [], 'pesan' => 'Gerbang tidak mengembalikan daftar grup.'];
        }

        return ['ok' => true, 'grup' => array_values(array_filter($grup, 'is_array')), 'pesan' => null];
    }

    /**
     * Link undangan grup saat ini (backend-group-invite-code, READ-ONLY,
     * tidak mereset). Hasilnya RAHASIA grup: jangan dicatat ke log/audit.
     *
     * @return array{ok: bool, link: ?string, pesan: ?string}
     */
    public function linkGrup(string $namaDevice, string $grupJid): array
    {
        return $this->tautanGrup('/backend-group-invite-code', $namaDevice, $grupJid);
    }

    /**
     * Regenerasi link undangan (backend-group-invite-revoke): link lama
     * langsung mati. Panel mewajibkan konfirmasi 2 langkah + audit.
     *
     * @return array{ok: bool, link: ?string, pesan: ?string}
     */
    public function regenerasiLinkGrup(string $namaDevice, string $grupJid): array
    {
        return $this->tautanGrup('/backend-group-invite-revoke', $namaDevice, $grupJid);
    }

    private function tautanGrup(string $path, string $namaDevice, string $grupJid): array
    {
        if (! $this->modeLangsung()) {
            return ['ok' => false, 'link' => null, 'pesan' => 'Mode gerbang langsung tidak aktif.'];
        }
        $data = $this->payload($this->gerbang($path, ['token' => $namaDevice, 'number' => $grupJid]));
        $link = $data['data']['invite_link'] ?? null;
        if (! ($data['status'] ?? false) || ! is_string($link) || $link === '') {
            return ['ok' => false, 'link' => null, 'pesan' => $data['message'] ?? 'Gerbang tidak mengembalikan link undangan.'];
        }

        return ['ok' => true, 'link' => $link, 'pesan' => null];
    }

    /**
     * Pratinjau grup dari link undangan TANPA bergabung
     * (backend-group-invite-info, read-only).
     *
     * @return array{ok: bool, info: ?array, pesan: ?string}
     */
    public function infoLinkGrup(string $namaDevice, string $link): array
    {
        if (! $this->modeLangsung()) {
            return ['ok' => false, 'info' => null, 'pesan' => 'Mode gerbang langsung tidak aktif.'];
        }
        $data = $this->payload($this->gerbang('/backend-group-invite-info', [
            'token' => $namaDevice, 'invite_link' => $link,
        ]));
        $info = is_array($data['data'] ?? null) ? $data['data'] : null;
        if (! ($data['status'] ?? false) || $info === null || ! ($info['ok'] ?? false)) {
            return ['ok' => false, 'info' => $info, 'pesan' => $data['message'] ?? ($info['error'] ?? 'Link tidak bisa dibaca gerbang.')];
        }

        return ['ok' => true, 'info' => $info, 'pesan' => null];
    }

    /**
     * Bergabung ke grup lewat link undangan (backend-join-group).
     * Satu panggilan = satu grup; panel menegakkan konfirmasi + throttle.
     *
     * @return array{ok: bool, info: ?array, pesan: ?string}
     */
    public function gabungGrup(string $namaDevice, string $link): array
    {
        if (! $this->modeLangsung()) {
            return ['ok' => false, 'info' => null, 'pesan' => 'Mode gerbang langsung tidak aktif.'];
        }
        $data = $this->payload($this->gerbang('/backend-join-group', [
            'token' => $namaDevice, 'invite_link' => $link,
        ]));
        $info = is_array($data['data'] ?? null) ? $data['data'] : null;
        if (! ($data['status'] ?? false) || $info === null || ! ($info['ok'] ?? false)) {
            return ['ok' => false, 'info' => $info, 'pesan' => $data['message'] ?? ($info['error'] ?? 'Gagal bergabung ke grup.')];
        }

        return ['ok' => true, 'info' => $info, 'pesan' => null];
    }

    public function statusSemuaDevice(): array
    {
        $hasil = [];

        foreach ($this->semuaDevice() as $info) {
            if (isset($info['body'])) {
                $hasil[$info['body']] = (string) ($info['status'] ?? '');
            }
        }

        return $hasil;
    }

    /**
     * Jalankan satu permintaan ke gerbang, dan JANGAN pernah melempar.
     *
     * Gerbang bisa mati, di-restart, atau tidak terjangkau jaringan — kejadian
     * yang WAJAR, bukan luar biasa. Tanpa penangkap ini, ConnectionException
     * merambat ke pemanggil dan tiap pemanggil rusak dengan caranya sendiri:
     *   KirimSatuPesanJob : job gagal, `dijadwalkan_pada` tetap terisi, sasaran
     *                       tertahan sampai masa tenggang habis
     *   ValidasiKontakJob : putaran validasi berhenti di tengah
     *   PemeriksaNomor    : tombol Periksa membalas 500 ke peramban
     *   SelaraskanNomor   : perintah terjadwal gagal diam-diam tiap menit
     *
     * Yang lebih berbahaya: tidak satu pun menyampaikan "belum bisa dipastikan"
     * ke lapisan yang mengambil keputusan PERMANEN atas nomor orang. Itu kelas
     * kesalahan yang sama dengan bug semantik cekNomor.
     *
     * Karena itu kegagalan transport dipetakan ke balasan 503 buatan. 503 sudah
     * ada di daftar "gerbang menolak menjawab" milik PemeriksaNomor, jadi
     * seluruh logika yang ada menanganinya dengan benar TANPA diubah: vonisnya
     * TIDAK_DIUJI, status nomor tidak diturunkan, jatah percobaan tidak
     * terbakar.
     */
    private function tembak(callable $panggil): Response
    {
        try {
            return $panggil($this->request());
        } catch (ConnectionException $e) {
            // ConnectionException menutupi DUA keadaan: gerbang tidak bisa
            // dihubungi, dan gerbang terhubung tapi tidak menjawab sebelum
            // batas waktu. Bedanya penting saat mendiagnosis — yang kedua
            // biasanya berarti gerbang sedang menunggu WhatsApp, mis. karena
            // `checkDestination` mencoba menyambungkan device yang sudah mati.
            $timeout = str_contains(mb_strtolower($e->getMessage()), 'timed out')
                || str_contains(mb_strtolower($e->getMessage()), 'timeout');

            $pesan = $timeout
                ? 'Gerbang tidak menjawab dalam batas waktu.'
                : 'Gerbang tidak dapat dihubungi.';

            Log::warning($pesan, [
                'base_url' => $this->baseUrl,
                'pesan' => $e->getMessage(),
            ]);

            return new Response(new PsrResponse(
                503,
                ['Content-Type' => 'application/json'],
                json_encode(['status' => false, 'msg' => $pesan])
            ));
        }
    }

    /**
     * MODE LANGSUNG (DANWA): bicara ke proses Node tanpa perantara PHP MPWA.
     *
     * Di DANWA aplikasi PHP MPWA tidak ada lagi. Yang tersisa hanya dua pihak:
     * aplikasi ini dan proses Node di `gateway/`. Perantara yang dulu berdiri di
     * antaranya cuma menerjemahkan bentuk balasan — dan menjadi tempat empat
     * penulis tabel device yang membuat penggabungan skema rumit.
     *
     * Mode ini bisa dimatikan lewat config supaya repo yang sama tetap bisa
     * dipasang ke produksi lama yang masih memakai perantara itu.
     */
    /**
     * Klaim gerbang tentang sebuah nomor, dibaca dari basis data DANWA.
     *
     * KENAPA INI TETAP KLAIM INDEPENDEN — dan karena itu tidak melanggar aturan
     * "jangan baca status dari kolom milik sendiri":
     *
     * Yang dibaca adalah `status_gerbang`, kolom yang HANYA ditulis proses Node
     * (lihat gateway/server/database/index.js). Kolom `status` milik aplikasi
     * tidak disentuh sama sekali di sini. Jadi pemiliknya tetap pihak lain —
     * yang hilang cuma satu loncatan HTTP, bukan independensinya.
     *
     * Dan seperti sebelumnya, klaim ini TIDAK dipercaya sendirian:
     * PemeriksaNomor membuktikannya dengan `check-number` yang harus menempuh
     * sesi WhatsApp sungguhan.
     */
    private function infoDeviceLokal(string $namaDevice): array
    {
        $d = WaDevice::query()
            ->where('nama', $namaDevice)
            ->first(['nama', 'status_gerbang', 'webhook']);

        if (! $d) {
            return ['ok' => false, 'status' => null, 'webhook' => null, 'kode' => 404, 'mentah' => []];
        }

        return [
            'ok' => true,
            'status' => $d->status_gerbang,
            'webhook' => $d->webhook,
            'kode' => 200,
            'mentah' => ['body' => $d->nama, 'status' => $d->status_gerbang, 'webhook' => $d->webhook],
        ];
    }

    private function modeLangsung(): bool
    {
        return $this->langsung && $this->gerbangUrl !== '';
    }

    /**
     * Permintaan ke endpoint /backend-* milik proses Node.
     *
     * Memakai `tembak()` yang sama dengan jalur lama, jadi gerbang mati tetap
     * dipetakan ke 503 alih-alih melempar.
     */
    private function gerbang(string $path, array $data, bool $sebagaiJson = false): Response
    {
        return $this->tembak(function (PendingRequest $r) use ($path, $data, $sebagaiJson) {
            if ($this->gerbangSecret !== '') {
                $r = $r->withHeaders(['X-Gerbang-Secret' => $this->gerbangSecret]);
            }

            // Bakunya tetap form-urlencoded seperti sejak awal. JSON dipakai
            // hanya untuk endpoint yang menuntut ANGKA sungguhan (lokasi,
            // polling): lewat form semua nilai tiba sebagai string, dan Baileys
            // menolaknya saat menyandi proto.
            $r = $sebagaiJson ? $r->asJson() : $r->asForm();

            return $r->post(rtrim($this->gerbangUrl, '/').$path, $data);
        });
    }

    /**
     * Terjemahkan balasan endpoint kirim ke bentuk baku
     * ['ok' => bool, 'pesan' => ?string, 'mentah' => array].
     */
    private function hasilKirim(Response $response, string $jenis): array
    {
        $data = $this->payload($response);

        // Balasan NON-JSON bukan kasus langka di sini. Tiga endpoint kirim
        // (media, stiker, tombol) tidak punya try/catch sama sekali, jadi URL
        // media yang mati, gambar rusak, atau sesi yang belum hidup melempar
        // sampai ke Express — dan Express 5 membalas HTTP 500 ber-body HTML.
        // payload() memetakannya ke array kosong; tanpa pesan pengganti,
        // pemanggil cuma melihat "gagal" tanpa sebab, dan itu persis kegagalan
        // senyap yang membuat kampanye mustahil ditelusuri.
        if ($data === []) {
            return [
                'ok' => false,
                'pesan' => "Gerbang gagal memproses {$jenis} (HTTP {$response->status()}). Periksa URL/berkas yang dikirim dan sesi nomor pengirim.",
                'mentah' => [],
            ];
        }

        return [
            'ok' => $response->successful() && (bool) ($data['status'] ?? false),
            'pesan' => $data['msg'] ?? $data['message'] ?? null,
            'mentah' => $data,
        ];
    }

    /**
     * Penolakan sebelum gerbang ditembak.
     *
     * Bentuknya sengaja sama persis dengan balasan sukses/gagal dari gerbang,
     * supaya pemanggil tidak perlu membedakan "ditolak validasi" dari "gerbang
     * menolak": dua-duanya `ok:false` berikut kalimat Bahasa Indonesia yang
     * bisa langsung ditampilkan ke pengguna.
     */
    private function tolak(string $pesan): array
    {
        return ['ok' => false, 'pesan' => $pesan, 'mentah' => []];
    }

    /**
     * Jenis pesan selain teks TIDAK dilayani lewat perantara MPWA lama.
     *
     * KENAPA DITOLAK, BUKAN DITEBAK. Seluruh kontrak yang dipakai kelas ini
     * dibaca dari sumber gerbang yang ada di repo ini (gateway/). Untuk
     * perantara PHP MPWA lama tidak ada sumber yang bisa dibaca, jadi nama
     * field-nya cuma bisa dikira-kira. Tebakan yang salah TIDAK muncul sebagai
     * galat: MPWA membalas HTTP 200 dengan status:false — atau lebih buruk,
     * mengirim pesan dengan isi yang tidak sesuai ke pelanggan. Kegagalan yang
     * jujur dan langsung terbaca jauh lebih murah daripada kampanye yang
     * terlihat "terkirim".
     *
     * Ini juga bukan jalur yang dipakai produksi: DANWA berjalan dengan
     * whatsapp.gerbang.langsung menyala, dan kirimTeks() tetap melayani kedua
     * jalur seperti sebelumnya — jadi tidak ada yang mundur karena penolakan
     * ini.
     */
    private function tanpaPerantara(string $jenis): array
    {
        return $this->tolak(
            "Kirim {$jenis} hanya tersedia lewat gerbang langsung. Nyalakan WA_GERBANG_LANGSUNG dan isi WA_GERBANG_URL."
        );
    }

    /**
     * Penjagaan yang sama untuk semua endpoint kirim.
     *
     * Dijadikan satu tempat karena keduanya jatuh ke guard truthiness yang sama
     * di gerbang, dan balasannya di sana cuma 'Check your parameter' — tanpa
     * menyebut field mana yang kosong.
     *
     * @return array{ok: bool, pesan: ?string, mentah: array}|null
     */
    private function periksaSasaran(string $namaDevice, string $tujuan): ?array
    {
        if (trim($namaDevice) === '') {
            return $this->tolak('Nama device pengirim wajib diisi.');
        }

        if (trim($tujuan) === '') {
            return $this->tolak('Nomor tujuan wajib diisi.');
        }

        return null;
    }

    /**
     * Apakah URL ini aman diserahkan ke gerbang.
     *
     * Isinya ada di App\Support\UrlGerbangAman, bukan di sini: aturan validasi
     * API harus memakai penilaian yang PERSIS sama, sementara kelas ini rutin
     * di-mock di tes — dan penjagaan keamanan yang ikut hilang bersama mock-nya
     * bukan penjagaan.
     */
    private function urlWeb(string $url): bool
    {
        return UrlGerbangAman::periksa($url);
    }

    /**
     * Nama berkas untuk lampiran dokumen.
     *
     * SELALU dikirim, tidak pernah dibiarkan ditebak gerbang — alasannya
     * ditulis di kirimMedia(). Karakter di luar huruf/angka/spasi/._- dibuang
     * supaya nama berkas tidak bisa dipakai menyamarkan jenis lampiran di
     * tampilan penerima.
     */
    private function namaBerkasDari(string $url): string
    {
        $nama = urldecode(basename((string) parse_url(trim($url), PHP_URL_PATH)));
        $nama = trim(preg_replace('/[^\p{L}\p{N}\s._-]+/u', '', $nama) ?? '');

        return $nama !== '' ? mb_substr($nama, 0, 120) : 'dokumen';
    }

    /**
     * Gambar header untuk pesan tombol dan daftar.
     *
     * Gerbang MEWAJIBKAN `image` di kedua endpoint itu — ikut diperiksa di
     * if-guard — padahal tombol maupun daftar tidak butuh gambar apa pun.
     * Tanpa field ini balasannya cuma 'Check your parameterr', yang tidak
     * menyebut field mana yang kurang.
     *
     * Urutan pilihan: gambar dari pemanggil, lalu config
     * `whatsapp.gerbang.gambar_header`, baru placeholder bawaan. Placeholder
     * itu layanan PUBLIK, artinya gerbang harus bisa menjangkau internet saat
     * mengirim tombol — kalau tidak bisa, atau kebijakan melarang menembak
     * layanan luar, salah satu dari dua pilihan pertama harus diisi.
     */
    private function gambarHeader(?string $gambar = null): string
    {
        $url = trim((string) ($gambar ?? ''));

        if ($url === '') {
            $url = trim((string) config('whatsapp.gerbang.gambar_header', ''));
        }

        return $url !== '' ? $url : self::GAMBAR_HEADER_BAWAAN;
    }

    /**
     * Ambil nilai pertama yang terisi dari beberapa nama kunci.
     *
     * Ada dua penamaan yang beredar di pemanggil: Bahasa Indonesia dari sisi
     * UI, dan nama field gerbang yang berbahasa Inggris. Menerima keduanya di
     * satu tempat jauh lebih murah daripada kegagalan senyap "kunci tidak
     * dikenal, field dikirim kosong".
     *
     * @param  array<string, mixed>  $sumber
     * @param  array<int, string>  $kunci
     */
    private function ambil(array $sumber, array $kunci, string $bawaan = ''): string
    {
        foreach ($kunci as $k) {
            if (! isset($sumber[$k]) || (! is_string($sumber[$k]) && ! is_numeric($sumber[$k]))) {
                continue;
            }

            $nilai = trim((string) $sumber[$k]);

            if ($nilai !== '') {
                return $nilai;
            }
        }

        return $bawaan;
    }

    /**
     * Ubah daftar tombol dari pemanggil menjadi bentuk yang dimengerti gerbang.
     *
     * @param  array<int, mixed>  $tombol
     * @return array{0: array<int, array<string, string>>, 1: ?string} [tombol siap kirim, pesan galat]
     */
    private function susunTombol(array $tombol): array
    {
        $hasil = [];

        foreach (array_values($tombol) as $i => $t) {
            $no = $i + 1;

            // Bentuk yang paling sering dipakai: sekadar daftar teks balasan.
            $t = is_string($t) ? ['teks' => $t] : $t;

            if (! is_array($t)) {
                return [[], "Tombol ke-{$no} tidak dikenali bentuknya."];
            }

            $teks = $this->ambil($t, ['teks', 'label', 'displayText', 'display_text', 'judul']);

            if ($teks === '') {
                return [[], "Tombol ke-{$no} belum punya teks."];
            }

            $tipe = self::TIPE_TOMBOL[mb_strtolower($this->ambil($t, ['tipe', 'type'], 'balas'))] ?? null;

            if ($tipe === null) {
                return [[], "Tipe tombol ke-{$no} tidak dikenali. Pilih: balas, tautan, salin, atau telepon."];
            }

            $satu = ['type' => $tipe, 'displayText' => $teks];

            if ($tipe === 'reply') {
                // `id` boleh kosong — gerbang mengisinya dengan ulid acak. Tapi
                // id itulah yang kembali saat pengguna menekan tombol, jadi
                // jawaban baru bisa dikenali kalau pemanggil menentukannya.
                $id = $this->ambil($t, ['id']);

                if ($id !== '') {
                    $satu['id'] = $id;
                }
            }

            if ($tipe === 'url') {
                $url = $this->ambil($t, ['url', 'tautan']);

                if (! $this->urlWeb($url)) {
                    return [[], "Tombol ke-{$no} bertipe tautan tapi URL-nya tidak sah."];
                }

                $satu['url'] = $url;
            }

            if ($tipe === 'copy') {
                $kode = $this->ambil($t, ['kode', 'copyCode', 'copy_code']);

                if ($kode === '') {
                    return [[], "Tombol ke-{$no} bertipe salin tapi kodenya kosong."];
                }

                $satu['copyCode'] = $kode;
            }

            if ($tipe === 'call') {
                $nomor = NomorWhatsApp::normalisasi($this->ambil($t, ['nomor', 'phoneNumber', 'phone_number']));

                if ($nomor['nomor'] === null) {
                    return [[], "Nomor pada tombol ke-{$no} tidak valid: ".($nomor['alasan'] ?? 'wajib diisi.')];
                }

                $satu['phoneNumber'] = $nomor['nomor'];
            }

            $hasil[] = $satu;
        }

        return [$hasil, null];
    }

    /**
     * Ubah bagian daftar dari pemanggil menjadi bentuk section gerbang.
     *
     * @param  array<int, mixed>  $bagian
     * @return array{0: array<int, array<string, mixed>>, 1: ?string} [bagian siap kirim, pesan galat]
     */
    private function susunBagian(array $bagian): array
    {
        $hasil = [];

        foreach (array_values($bagian) as $i => $b) {
            $no = $i + 1;

            if (! is_array($b)) {
                return [[], "Bagian ke-{$no} tidak dikenali bentuknya."];
            }

            $baris = $b['baris'] ?? $b['rows'] ?? $b['daftar'] ?? null;

            if (! is_array($baris) || $baris === []) {
                return [[], "Bagian ke-{$no} belum punya baris pilihan."];
            }

            $barisSiap = [];

            foreach (array_values($baris) as $j => $r) {
                $noBaris = $j + 1;
                $r = is_string($r) ? ['judul' => $r] : $r;

                if (! is_array($r)) {
                    return [[], "Baris ke-{$noBaris} pada bagian ke-{$no} tidak dikenali bentuknya."];
                }

                $judulBaris = $this->ambil($r, ['judul', 'title', 'teks', 'label']);

                if ($judulBaris === '') {
                    return [[], "Baris ke-{$noBaris} pada bagian ke-{$no} belum punya judul."];
                }

                $satu = ['title' => $judulBaris];

                $deskripsi = $this->ambil($r, ['deskripsi', 'description', 'keterangan']);

                if ($deskripsi !== '') {
                    $satu['description'] = $deskripsi;
                }

                // Sama seperti tombol balas: tanpa id, gerbang memberi ulid acak
                // yang tidak berarti apa pun saat jawabannya kembali.
                $id = $this->ambil($r, ['id']);

                if ($id !== '') {
                    $satu['id'] = $id;
                }

                $barisSiap[] = $satu;
            }

            $hasil[] = [
                'title' => $this->ambil($b, ['judul', 'title']),
                'rows' => $barisSiap,
            ];
        }

        return [$hasil, null];
    }

    private function request(): PendingRequest
    {
        return Http::timeout($this->timeout)
            ->connectTimeout(min(5, $this->timeout))
            ->acceptJson();
    }

    private function url(string $path): string
    {
        return $this->baseUrl.$path;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Response $response): array
    {
        try {
            $data = $response->json();
        } catch (\Throwable $e) {
            $data = null;
        }

        if (! is_array($data)) {
            Log::warning('MPWA membalas non-JSON', [
                'status' => $response->status(),
                'cuplikan' => mb_substr((string) $response->body(), 0, 200),
            ]);

            return [];
        }

        return $data;
    }

    private function mengandung(?string $teks, string $cari): bool
    {
        return $teks !== null && str_contains(mb_strtolower($teks), mb_strtolower($cari));
    }
}
