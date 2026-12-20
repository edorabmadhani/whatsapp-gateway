<?php

namespace App\Http\Controllers;

use App\Models\Pengaturan;
use App\Models\WaDevice;
use App\Services\Kirim\PemeriksaNomor;
use App\Services\Mpwa\MpwaClient;
use App\Support\NomorWhatsApp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class DeviceController extends Controller
{
    public function __construct(private readonly MpwaClient $mpwa) {}

    public function index(Request $request): Response
    {
        // Penaut hanya melihat nomor yang ia tautkan sendiri; Pemilik & Admin
        // melihat seluruh kolam karena merekalah yang menjalankan kampanye.
        $devices = WaDevice::terlihatOleh($request->user())
            ->orderBy('nama')->get()->map(fn (WaDevice $d) => $this->bentuk($d));

        return Inertia::render('devices/index', [
            'devices' => $devices,
            'targetWarmup' => Pengaturan::warmupTarget(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            // Nama = token device di gerbang. Dibatasi ke karakter aman URL karena
            // ikut dikirim sebagai query string ke MPWA.
            'nama' => ['required', 'string', 'max:60', 'regex:/^[A-Za-z0-9._-]+$/', Rule::unique('wa_devices', 'nama')],
            'label' => ['nullable', 'string', 'max:100'],
            'kuota_harian' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'mulai_warmup' => ['nullable', 'boolean'],
        ], [
            'nama.regex' => 'Nama hanya boleh huruf, angka, titik, garis bawah, dan strip.',
        ]);

        $device = WaDevice::create([
            'nama' => $data['nama'],
            'label' => $data['label'] ?? null,
            // Baku diambil dari halaman Pengaturan supaya nomor baru langsung
            // ikut aturan yang sama, tanpa perlu diatur satu per satu.
            'kuota_harian' => $data['kuota_harian'] ?? Pengaturan::kuotaBaku(),
            'status' => WaDevice::STATUS_PENDING,
            'warmup_mulai' => ($data['mulai_warmup'] ?? Pengaturan::warmupOtomatis())
                ? now()->toDateString()
                : null,
            // Penanda kepemilikan. Tanpa ini, nomor yang baru saja ditambahkan
            // Penaut langsung hilang dari daftarnya sendiri.
            'dibuat_oleh' => $request->user()?->id,
        ]);

        // Daftarkan juga di gerbang. Penautan lewat socket.io (`StartConnection`)
        // mencari device di database gerbang dan BERHENTI DIAM-DIAM kalau tidak
        // ketemu — tanpa mengirim event apa pun, sehingga dialog scan berputar
        // selamanya. Satu-satunya cara membuat device di gerbang lewat API
        // adalah `/generate-qr` dengan `force`.
        $this->mpwa->generateQr($device->nama, force: true, webhook: $this->urlWebhook($device));

        return back()->with('success', "Nomor {$device->nama} ditambahkan. Klik Scan untuk menautkan.");
    }

    public function update(Request $request, WaDevice $device): RedirectResponse
    {
        $data = $request->validate([
            'label' => ['nullable', 'string', 'max:100'],
            'kuota_harian' => ['required', 'integer', 'min:0', 'max:1000'],
            'aktif' => ['required', 'boolean'],
            'warmup' => ['required', 'boolean'],
        ]);

        $device->fill([
            'label' => $data['label'] ?? null,
            'kuota_harian' => $data['kuota_harian'],
            'aktif' => $data['aktif'],
        ]);

        // Menyalakan warmup pada nomor yang sudah berjalan akan MENURUNKAN
        // batasnya drastis (kembali ke hari ke-1), jadi hanya di-set kalau
        // sebelumnya memang mati.
        if ($data['warmup'] && ! $device->warmup_mulai) {
            $device->warmup_mulai = now()->toDateString();
        } elseif (! $data['warmup']) {
            $device->warmup_mulai = null;
        }

        $device->save();

        return back()->with('success', 'Pengaturan nomor disimpan.');
    }

    /**
     * Ambil QR untuk menautkan nomor.
     *
     * SATU TEMBAKAN: tiap panggilan memulai sesi pemasangan BARU di gerbang.
     * Antarmuka tidak boleh memanggil ini berulang untuk menyegarkan QR —
     * pakai `status()` untuk memantau, dan minta QR baru hanya kalau pengguna
     * menekan tombol lagi.
     */
    public function qr(WaDevice $device): JsonResponse
    {
        $hasil = $this->mpwa->generateQr($device->nama);

        if ($hasil['terhubung']) {
            $device->update([
                'status' => WaDevice::STATUS_CONNECTED,
                'terakhir_terhubung_at' => now(),
            ]);

            return response()->json([
                'ok' => true,
                'terhubung' => true,
                'qr' => null,
                'pesan' => 'Nomor ini sudah tertaut.',
            ]);
        }

        if (! $hasil['ok'] || ! $hasil['qr']) {
            return response()->json([
                'ok' => false,
                'terhubung' => false,
                'qr' => null,
                'pesan' => $hasil['pesan'] ?? 'Gerbang tidak mengembalikan QR. Coba lagi.',
            ], 502);
        }

        return response()->json([
            'ok' => true,
            'terhubung' => false,
            'qr' => $hasil['qr'],
            'pesan' => 'Scan dalam 20 detik. Buka WhatsApp → Perangkat tertaut → Tautkan perangkat.',
        ]);
    }

    /**
     * Pastikan device ini ada di database gerbang sebelum penautan dimulai.
     *
     * Dipanggil dialog scan tepat sebelum mengirim `StartConnection`. Diperlukan
     * karena device bisa hilang dari gerbang tanpa hilang dari sini — misalnya
     * setelah dihapus dari gerbang, atau untuk device yang dibuat sebelum
     * pendaftaran otomatis ini ada.
     */
    public function siapkan(WaDevice $device): JsonResponse
    {
        $info = $this->mpwa->infoDevice($device->nama);

        // JANGAN panggil generate-qr kalau tidak perlu. Panggilan itu MEMULAI
        // sesi pemasangan baru di gerbang — kalau dilakukan tepat sebelum
        // penautan lewat socket.io, hasilnya dua sesi bertabrakan dan pairing
        // gagal. Jadi hanya dipanggil kalau device memang belum terdaftar,
        // atau webhook-nya belum terpasang.
        $perluDidaftarkan = ! $info['ok'];
        $webhookKosong = trim((string) ($info['webhook'] ?? '')) === '';

        if ($perluDidaftarkan || $webhookKosong) {
            $hasil = $this->mpwa->generateQr($device->nama, force: true, webhook: $this->urlWebhook($device));

            return response()->json([
                'ok' => $hasil['ok'] || $hasil['terhubung'],
                'terhubung' => $hasil['terhubung'],
                'disentuh' => true,
                'pesan' => $hasil['pesan'],
            ]);
        }

        return response()->json([
            'ok' => true,
            'terhubung' => Str::lower((string) $info['status']) === 'connected',
            'disentuh' => false,
            'pesan' => null,
        ]);
    }

    /**
     * Rapikan nomor sebelum dipakai menautkan.
     *
     * Sebelumnya peramban hanya membuang karakter non-angka, sehingga
     * `081200001234` dikirim apa adanya ke gerbang dan pairing selalu gagal —
     * nomor untuk WhatsApp harus berkode negara (`628…`).
     *
     * Memakai `NomorWhatsApp`, BUKAN `NomorIndonesia`. Perangkat pengirim boleh
     * dari negara mana saja: sistem ini sudah memakai nomor Brasil (+55)
     * berdampingan dengan nomor Indonesia. Aturan ketat "harus nomor Indonesia"
     * tetap dipakai di impor kontak, karena di sana ia berfungsi sebagai jaring
     * pengaman terhadap salah ketik — bukan sebagai batasan.
     */
    public function normalisasiNomor(Request $request): JsonResponse
    {
        $hasil = NomorWhatsApp::normalisasi((string) $request->input('nomor'));

        return response()->json([
            'ok' => $hasil['nomor'] !== null,
            'nomor' => $hasil['nomor'],
            'alasan' => $hasil['alasan'],
        ]);
    }

    /**
     * Simpan identitas WhatsApp asli dari nomor yang baru tertaut.
     *
     * Datanya datang dari event `connection-open` gerbang, yang membawa
     * `user.id` (nomor), `user.name` (nama profil), dan `ppUrl` (foto).
     * Tidak ada endpoint HTTP MPWA yang menyediakan ini — hanya socket.io —
     * jadi peramban yang meneruskannya ke sini.
     */
    public function profil(Request $request, WaDevice $device): JsonResponse
    {
        $data = $request->validate([
            'nomor' => ['nullable', 'string', 'max:32'],
            'nama_profil' => ['nullable', 'string', 'max:190'],
            'avatar' => ['nullable', 'string', 'max:1024'],
        ]);

        // `user.id` berbentuk "6281234567890:24@s.whatsapp.net" — ambil nomornya saja.
        $nomor = $data['nomor'] ?? null;
        if ($nomor) {
            $nomor = preg_replace('/\D+/', '', explode(':', explode('@', $nomor)[0])[0]);
        }

        // SATU AKUN WHATSAPP = SATU NOMOR PENGIRIM.
        //
        // Nama device di gerbang bebas, jadi akun yang sama bisa tertaut dua
        // kali dengan nama berbeda tanpa ada yang sadar — dan baru ketahuan saat
        // kampanye mengirim ke orang yang sama dua kali dari "dua" nomor yang
        // sebenarnya satu. Lebih buruk lagi, WhatsApp membatasi jumlah perangkat
        // tertaut per akun: tautan baru MENGUSIR yang lama, dan itu muncul
        // sebagai `conflict/device_removed` yang mudah disalahartikan sebagai
        // pemblokiran.
        //
        // Identitasnya baru diketahui SESUDAH tertaut, jadi penjagaannya memang
        // harus di sini, bukan saat nomor dibuat.
        if ($nomor) {
            $kembar = WaDevice::query()
                ->where('nomor', $nomor)
                ->whereKeyNot($device->id)
                ->get();

            $kembarHidup = $kembar->filter(fn (WaDevice $d) => $d->aktif && $d->terhubung());

            if ($kembarHidup->isNotEmpty()) {
                // KLAIMNYA DIBUKTIKAN DULU SEBELUM ADA YANG DIMATIKAN.
                //
                // Identitas di sini datang dari peramban (event socket gerbang
                // diteruskan apa adanya), jadi isinya tidak dijamin benar.
                // Sejak penolakan ini ikut MENONAKTIFKAN device, klaim palsu
                // berubah dari sekadar mengotori data menjadi cara mematikan
                // penautan yang sah: sebut saja nomor milik orang lain, dan
                // device penautnya ikut mati.
                //
                // Gerbang tidak punya endpoint yang menyebutkan nomor sebuah
                // sesi, jadi yang bisa dibuktikan cuma satu: device ini memang
                // BENAR-BENAR tertaut. Itu sudah cukup menutup klaim dari
                // device yang bahkan belum pernah discan.
                $info = $this->mpwa->infoDevice($device->nama);
                $benarTertaut = $info['ok'] && Str::lower((string) $info['status']) === 'connected';

                if (! $benarTertaut) {
                    Log::warning("Klaim identitas ditolak: device {$device->nama} mengaku nomor {$nomor} padahal tidak tertaut di gerbang.");

                    return response()->json([
                        'ok' => false,
                        'pesan' => 'Nomor ini belum benar-benar tertaut di gerbang, jadi identitasnya tidak bisa disimpan.',
                    ], 409);
                }

                // MENOLAK MENCATAT SAJA TIDAK CUKUP. Tanpa baris di bawah,
                // device ini tetap duduk di kolam pengirim dan tetap dipakai
                // kampanye — jadi akun yang sama tetap mengirim dari dua jalur,
                // persis yang mau dicegah. Yang BARU ditepikan, bukan yang lama,
                // supaya nomor yang sudah bekerja tidak ikut mati.
                $device->update(['aktif' => false]);

                // Identitas device lain tidak selalu boleh dilihat pemanggil
                // ini. Namanya cuma disebut kalau memang terlihat olehnya;
                // kalau tidak, cukup dikatakan bentroknya ada.
                $terlihat = $pengguna = request()->user();
                $bolehLihat = $terlihat
                    ? $kembarHidup->first(fn (WaDevice $d) => WaDevice::query()->whereKey($d->id)->terlihatOleh($pengguna)->exists())
                    : null;

                $pesan = $bolehLihat
                    ? "Akun WhatsApp ini sudah ditautkan sebagai \"{$bolehLihat->nama}\". Satu akun hanya boleh dipakai satu nomor pengirim, jadi \"{$device->nama}\" dinonaktifkan."
                    : "Akun WhatsApp ini sudah ditautkan di nomor lain. Satu akun hanya boleh dipakai satu nomor pengirim, jadi \"{$device->nama}\" dinonaktifkan.";

                Log::warning("Akun WhatsApp kembar: device {$device->nama} dinonaktifkan karena bentrok dengan ".$kembarHidup->pluck('nama')->implode(', '));

                return response()->json(['ok' => false, 'pesan' => $pesan], 409);
            }

            // Kembar yang sudah MATI (tidak aktif / tidak tersambung) tidak boleh
            // mengunci penautan yang sah. Tanpa jalan keluar ini, sebuah nomor
            // yang pernah tertaut lalu ditinggalkan akan memblokir akun itu
            // SELAMANYA — dan pengguna tidak punya cara memperbaikinya dari
            // antarmuka. Identitasnya dilepas dari baris lama supaya tetap ada
            // satu pemilik yang jelas.
            if ($kembar->isNotEmpty()) {
                WaDevice::query()->whereIn('id', $kembar->pluck('id'))->update(['nomor' => null]);

                Log::info("Identitas {$nomor} dialihkan ke {$device->nama} dari ".$kembar->pluck('nama')->implode(', ').' (sudah tidak aktif).');
            }
        }

        $device->update(array_filter([
            'nomor' => $nomor ?: null,
            'nama_profil' => $data['nama_profil'] ?? null,
            'avatar' => $data['avatar'] ?? null,
        ], fn ($v) => $v !== null));

        return response()->json(['ok' => true, 'device' => $this->bentuk($device->fresh())]);
    }

    /**
     * Polling status. Read-only di sisi gerbang, jadi aman dipanggil tiap 3 detik.
     */
    /**
     * Periksa apakah nomor ini SUNGGUH masih hidup.
     *
     * Ini bukan `status()`. `status()` hanya menanyakan klaim gerbang, dan klaim
     * itu terbukti bisa bohong: pernah kejadian `/info-devices` dan
     * `/generate-qr` sama-sama melaporkan "Connected" padahal kredensialnya
     * sudah tidak ada di disk dan SETIAP kiriman ditolak "Check your
     * connection". Tombol yang cuma membaca status justru meyakinkan pengguna
     * bahwa semuanya baik-baik saja tepat ketika tidak.
     *
     * Karena itu klaim gerbang di sini DIBUKTIKAN: kalau ia bilang tersambung,
     * kita suruh sesi itu benar-benar bekerja lewat `check-number` ke nomornya
     * sendiri. Panggilan itu harus menempuh jalur WhatsApp yang sesungguhnya,
     * jadi sesi yang mati tidak akan bisa menjawabnya — dan tidak ada pesan apa
     * pun yang terkirim ke siapa pun.
     */
    public function periksa(WaDevice $device, PemeriksaNomor $pemeriksa): JsonResponse
    {
        $hasil = $pemeriksa->periksa($device);

        return response()->json([
            'hasil' => $hasil->vonis->value,
            'pesan' => $hasil->pesan,
            'device' => $this->bentuk($device->fresh()),
        ]);
    }

    public function status(WaDevice $device): JsonResponse
    {
        $info = $this->mpwa->infoDevice($device->nama);

        if ($info['ok']) {
            $terhubung = Str::lower((string) $info['status']) === 'connected';

            $device->update([
                'status' => $terhubung ? WaDevice::STATUS_CONNECTED : WaDevice::STATUS_DISCONNECTED,
                'terakhir_terhubung_at' => $terhubung ? now() : $device->terakhir_terhubung_at,
            ]);
        }

        return response()->json([
            'ok' => $info['ok'],
            'status' => $device->fresh()->status,
            'device' => $this->bentuk($device->fresh()),
        ]);
    }

    /**
     * PERHATIAN: `/logout-device` di MPWA memanggil `deleteCredentials()` —
     * kredensial sesinya DIHAPUS dari disk, bukan cuma diputus. Nomor harus
     * discan ulang setelah ini. Namanya menyesatkan, perilakunya destruktif.
     */
    public function logout(WaDevice $device): RedirectResponse
    {
        $this->mpwa->logoutDevice($device->nama);
        $device->update(['status' => WaDevice::STATUS_DISCONNECTED]);

        return back()->with('success', "Sesi {$device->nama} dihapus di gerbang. Scan ulang untuk memakainya lagi.");
    }

    public function destroy(WaDevice $device): RedirectResponse
    {
        // Hapus di gerbang dulu supaya kredensial sesinya ikut bersih; kalau
        // gerbang gagal, catatan lokal tetap dihapus agar tidak jadi hantu.
        $this->mpwa->hapusDevice($device->nama);
        $nama = $device->nama;
        $device->delete();

        return back()->with('success', "Nomor {$nama} dihapus.");
    }

    /**
     * URL webhook khusus device ini.
     *
     * Nama device disisipkan di query karena kiriman webhook MPWA TIDAK memuat
     * penanda device apa pun — tanpa ini, pesan dari beberapa nomor tak bisa
     * dibedakan asalnya.
     */
    private function urlWebhook(WaDevice $device): string
    {
        // WA_WEBHOOK_BASE_URL (opsional): alamat panel yang dijangkau gateway
        // dari mesin yang sama, mis. http://127.0.0.1:8080. Webhook lewat URL
        // publik (Cloudflare) terbukti hilang-hilang; kosong = URL publik.
        $akar = rtrim((string) config('services.mpwa.webhook_base_url'), '/');

        return ($akar !== '' ? $akar.'/api/webhook/wa' : url('/api/webhook/wa')).'?'.http_build_query([
            'rahasia' => (string) config('services.mpwa.webhook_secret'),
            'device' => $device->nama,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function bentuk(WaDevice $d): array
    {
        $warmup = $d->statusWarmup();
        $kuota = $d->kuotaEfektif();
        $terpakai = $d->terpakaiHariIni();

        return [
            'id' => $d->id,
            'nama' => $d->nama,
            'label' => $d->label,
            'nomor' => $d->nomor,
            'nama_profil' => $d->nama_profil,
            'avatar' => $d->avatar,
            'status' => $d->status,
            'aktif' => $d->aktif,
            'kuota_harian' => $d->kuota_harian,
            'kuota_efektif' => $kuota,
            'terpakai_hari_ini' => $terpakai,
            'sisa_hari_ini' => $kuota === 0 ? null : max(0, $kuota - $terpakai),
            'warmup' => $warmup,
            'terakhir_kirim_at' => $d->terakhir_kirim_at?->toIso8601String(),
            'terakhir_terhubung_at' => $d->terakhir_terhubung_at?->toIso8601String(),
        ];
    }
}
