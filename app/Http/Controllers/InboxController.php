<?php

namespace App\Http\Controllers;

use App\Models\Percakapan;
use App\Models\Pesan;
use App\Models\WaSendLog;
use App\Services\Mpwa\MpwaClient;
use App\Services\Panel\AuditPanel;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class InboxController extends Controller
{
    /**
     * Jenis pesan yang balas() benar-benar bisa kirim.
     *
     * Antarmuka memakai daftar ini untuk memutuskan tombol jenis mana yang
     * ditampilkan, dan bakunya di React cuma ['teks']. Menambah nilai di sini
     * tanpa menambah cabangnya di balas() membuat pesan terkirim sebagai teks
     * ringkasan kepada orang yang mengira akan menerima gambar.
     */
    private const JENIS_DIDUKUNG = ['teks', 'media', 'stiker', 'lokasi', 'vcard', 'polling', 'tombol', 'daftar', 'produk', 'saluran'];

    public function __construct(private readonly MpwaClient $mpwa) {}

    public function index(Request $request): Response
    {
        return Inertia::render('inbox/index', [
            'percakapan' => $this->daftar($request),
            'terpilih' => $request->integer('percakapan') ?: null,
            'cari' => $request->string('cari')->toString(),
            'jenisDidukung' => self::JENIS_DIDUKUNG,
        ]);
    }

    /** Daftar percakapan — dipanggil ulang berkala oleh peramban. */
    public function daftarJson(Request $request): JsonResponse
    {
        return response()->json(['percakapan' => $this->daftar($request)]);
    }

    /**
     * Penanda ringan untuk lonceng notifikasi dan lencana sidebar.
     *
     * Dipanggil dari layout tiap 10 detik di HALAMAN MANA PUN, jadi sengaja
     * dibuat semurah mungkin: dua agregat, tanpa memuat satu baris pun.
     * Jangan pakai /inbox/daftar untuk ini — endpoint itu menarik sampai 100
     * percakapan beserta relasinya.
     */
    public function lonceng(): JsonResponse
    {
        // Hanya pesan MASUK yang layak membunyikan lonceng. Kampanye mengirim
        // ratusan pesan keluar; kalau ikut dihitung, loncengnya berbunyi terus
        // tanpa ada seorang pun yang membalas.
        $terbaru = Pesan::where('arah', Pesan::MASUK)->max('pada');

        return response()->json([
            // WAJIB ISO8601 lengkap dengan offset. `max()` melewati cast model
            // dan mengembalikan string mentah "Y-m-d H:i:s" — bentuk berspasi
            // tanpa zona waktu itu diperlakukan berbeda-beda oleh peramban
            // (Safari bisa menghasilkan Invalid Date), dan seluruh lonceng
            // bergantung pada hasil parsing tanggal ini.
            'terbaru' => $terbaru ? Carbon::parse($terbaru)->toIso8601String() : null,
            'belum_dibaca' => (int) Percakapan::sum('belum_dibaca'),
        ]);
    }

    /** Isi satu thread. Membukanya sekaligus menandai sudah dibaca. */
    public function thread(Request $request, Percakapan $percakapan): JsonResponse
    {
        $percakapan->update(['belum_dibaca' => 0]);

        return response()->json([
            'percakapan' => [
                'id' => $percakapan->id,
                'nomor' => $percakapan->nomor,
                'nama' => $percakapan->nama,
                'device' => $percakapan->device?->nama,
                'kampanye' => $percakapan->kampanye?->nama,
            ],
            'pesan' => $percakapan->pesan()->orderBy('id')->limit(300)->get()
                ->map(fn (Pesan $p) => [
                    'id' => $p->id,
                    'arah' => $p->arah,
                    'isi' => $p->isi,
                    'sumber' => $p->sumber,
                    'tipe' => $p->tipe,
                    'media_url' => $p->media_url,
                    'pada' => $p->pada?->toIso8601String(),
                ]),
        ]);
    }

    public function balas(Request $request, Percakapan $percakapan): RedirectResponse
    {
        $data = $request->validate([
            'isi' => ['required', 'string', 'max:4000'],
            // SOMETIMES, bukan required: pemanggil lama hanya mengirim `isi`,
            // dan dua tes yang menjaga pengaman anti-ban ikut begitu.
            'jenis_pesan' => ['sometimes', Rule::in(self::JENIS_DIDUKUNG)],
            'pesan_media' => ['nullable', 'array'],

            // Tiap kunci dipagari TIPENYA, bukan cuma bentuk luarnya.
            // `pesan_media` yang cuma bertipe `array` meloloskan
            // `pesan_media[gambar][]=x`, dan array yang dioper ke parameter
            // `?string $gambar` melempar TypeError — 500 berisi jejak galat,
            // bukan pesan validasi.
            'pesan_media.url' => ['nullable', 'string', 'max:2048'],
            'pesan_media.tipe' => ['nullable', 'string', 'max:20'],
            'pesan_media.caption' => ['nullable', 'string', 'max:1024'],
            'pesan_media.gambar' => ['nullable', 'string', 'max:2048'],
            'pesan_media.footer' => ['nullable', 'string', 'max:200'],
            'pesan_media.latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'pesan_media.longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'pesan_media.nama' => ['nullable', 'string', 'max:120'],
            'pesan_media.telepon' => ['nullable', 'string', 'max:32'],
            'pesan_media.pertanyaan' => ['nullable', 'string', 'max:255'],
            'pesan_media.pilihan' => ['nullable', 'array', 'max:12'],
            'pesan_media.pilihan.*' => ['string', 'max:100'],
            'pesan_media.boleh_banyak' => ['nullable', 'boolean'],
            'pesan_media.label_tombol' => ['nullable', 'string', 'max:24'],
            'pesan_media.tombol' => ['nullable', 'array', 'max:3'],
            'pesan_media.tombol.*.teks' => ['nullable', 'string', 'max:100'],
            'pesan_media.tombol.*.tipe' => ['nullable', 'string', 'max:20'],
            'pesan_media.tombol.*.url' => ['nullable', 'string', 'max:2048'],
            'pesan_media.tombol.*.kode' => ['nullable', 'string', 'max:100'],
            'pesan_media.tombol.*.nomor' => ['nullable', 'string', 'max:32'],
            'pesan_media.bagian' => ['nullable', 'array', 'max:10'],
            'pesan_media.bagian.*.judul' => ['nullable', 'string', 'max:100'],
            'pesan_media.bagian.*.baris' => ['nullable', 'array', 'max:10'],
            'pesan_media.bagian.*.baris.*.judul' => ['nullable', 'string', 'max:100'],
            'pesan_media.bagian.*.baris.*.keterangan' => ['nullable', 'string', 'max:200'],
            // Produk (P2): id produk + nomor toko wajib; harga angka >= 0
            // divalidasi ulang MpwaClient::kirimProduk.
            'pesan_media.id_produk' => ['nullable', 'string', 'max:64'],
            'pesan_media.nomor_toko' => ['nullable', 'string', 'max:32'],
            'pesan_media.judul_produk' => ['nullable', 'string', 'max:120'],
            'pesan_media.perusahaan' => ['nullable', 'string', 'max:120'],
            'pesan_media.deskripsi' => ['nullable', 'string', 'max:1000'],
            'pesan_media.harga' => ['nullable', 'numeric', 'min:0'],
            'pesan_media.harga_coret' => ['nullable', 'numeric', 'min:0'],
            'pesan_media.mata_uang' => ['nullable', 'string', 'max:3'],
            // Saluran (P2): id digit atau JID @newsletter; satu saluran
            // per aksi, device dari percakapan terpilih.
            'pesan_media.saluran' => ['nullable', 'string', 'max:64', 'regex:/^\d{10,25}(@newsletter)?$/i'],
        ]);

        $device = $percakapan->device;

        if (! $device || ! $device->terhubung()) {
            return back()->with('error', 'Nomor pengirim percakapan ini sedang tidak tersambung.');
        }

        $jenis = $data['jenis_pesan'] ?? 'teks';
        $m = $data['pesan_media'] ?? [];
        $footer = isset($m['footer']) && $m['footer'] !== '' ? (string) $m['footer'] : null;

        $hasil = match ($jenis) {
            // Caption cuma diteruskan kalau memang diisi: untuk media tanpa
            // caption, `isi` berisi ringkasan "[gambar] https://…" yang hanya
            // untuk riwayat, bukan untuk dibaca penerima.
            'media' => $this->mpwa->kirimMedia(
                $device->nama, $percakapan->nomor,
                (string) ($m['url'] ?? ''), (string) ($m['tipe'] ?? 'image'),
                trim((string) ($m['caption'] ?? '')) !== '' ? $data['isi'] : null,
            ),
            'stiker' => $this->mpwa->kirimStiker($device->nama, $percakapan->nomor, (string) ($m['url'] ?? '')),
            'lokasi' => $this->mpwa->kirimLokasi($device->nama, $percakapan->nomor,
                (float) ($m['latitude'] ?? 0), (float) ($m['longitude'] ?? 0),
                isset($m['nama']) && trim((string) $m['nama']) !== '' ? (string) $m['nama'] : null),
            'vcard' => $this->mpwa->kirimVcard($device->nama, $percakapan->nomor,
                (string) ($m['nama'] ?? ''), (string) ($m['telepon'] ?? '')),
            'polling' => $this->mpwa->kirimPolling($device->nama, $percakapan->nomor,
                (string) ($m['pertanyaan'] ?? ''), (array) ($m['pilihan'] ?? []), (bool) ($m['boleh_banyak'] ?? false)),
            'tombol' => $this->mpwa->kirimTombol($device->nama, $percakapan->nomor,
                $data['isi'], (array) ($m['tombol'] ?? []), $footer, $m['gambar'] ?? null),
            'daftar' => $this->mpwa->kirimDaftar($device->nama, $percakapan->nomor,
                $data['isi'], (array) ($m['bagian'] ?? []), (string) ($m['label_tombol'] ?? ''), $footer, $m['gambar'] ?? null),
            'produk' => $this->mpwa->kirimProduk($device->nama, $percakapan->nomor, [
                'id_produk' => (string) ($m['id_produk'] ?? ''),
                'nomor_toko' => (string) ($m['nomor_toko'] ?? ''),
                'judul' => (string) ($m['judul_produk'] ?? ''),
                'perusahaan' => (string) ($m['perusahaan'] ?? ''),
                'deskripsi' => (string) ($m['deskripsi'] ?? ''),
                'harga' => isset($m['harga']) && $m['harga'] !== null ? (string) $m['harga'] : '',
                'harga_coret' => isset($m['harga_coret']) && $m['harga_coret'] !== null ? (string) $m['harga_coret'] : '',
                'mata_uang' => (string) ($m['mata_uang'] ?? ''),
                'gambar' => (string) ($m['gambar'] ?? ''),
                'pesan' => $footer ?? '',
            ]),
            // Saluran: tujuan bukan lawan bicara percakapan ini, melainkan
            // satu saluran yang diisi eksplisit; device tetap dari
            // percakapan terpilih. Tidak dicatat ke thread (bukan pesan
            // ke orang ini) — lihat di bawah.
            'saluran' => $this->mpwa->kirimSaluran($device->nama, (string) ($m['saluran'] ?? ''), $data['isi']),
            default => $this->mpwa->kirimTeks($device->nama, $percakapan->nomor, $data['isi']),
        };

        if (! $hasil['ok']) {
            return back()->with('error', 'Gagal mengirim: '.($hasil['pesan'] ?? 'gerbang menolak.'));
        }

        // BALASAN MANUAL WAJIB MEMOTONG KUOTA.
        //
        // `wa_send_logs` adalah SATU-SATUNYA sumber kebenaran kuota harian dan
        // pemanasan (dokumen bagian 5) — `WaDevice::terpakaiHariIni()` menghitung
        // dari sana, bukan dari kolom penghitung.
        //
        // Sebelum ini, balasan dari Inbox mengirim pesan sungguhan lewat nomor
        // yang sama dengan kampanye TANPA mencatat satu baris pun. Akibatnya
        // seluruh pengaman anti-ban buta terhadapnya: nomor yang sudah membalas
        // 30 chat manual tetap dianggap belum mengirim apa-apa, lalu kampanye
        // menambahkan jatah penuhnya di atas itu.
        //
        // Ini cacat bawaan basis lama, bukan akibat penggabungan — tapi cutover
        // memperbesarnya, karena sesudah itu tidak ada lagi `message_histories`
        // milik MPWA yang diam-diam mencatat kiriman ini.
        //
        // `terakhir_kirim_at` ikut diperbarui supaya pemilih nomor melihat
        // nomor ini memang baru saja dipakai.
        WaSendLog::create([
            'wa_device_id' => $device->id,
            'tujuan' => $jenis === 'saluran'
                ? preg_replace('/@newsletter$/i', '', trim((string) ($m['saluran'] ?? ''))).'@newsletter'
                : $percakapan->nomor,
            'isi' => $data['isi'],
            'tipe' => match ($jenis) {
                'media' => WaSendLog::TIPE_MEDIA,
                'stiker' => WaSendLog::TIPE_STIKER,
                'lokasi' => WaSendLog::TIPE_LOKASI,
                'vcard' => WaSendLog::TIPE_VCARD,
                'polling' => WaSendLog::TIPE_POLLING,
                'tombol' => WaSendLog::TIPE_TOMBOL,
                'daftar' => WaSendLog::TIPE_DAFTAR,
                'produk' => WaSendLog::TIPE_PRODUK,
                'saluran' => WaSendLog::TIPE_SALURAN,
                default => WaSendLog::TIPE_TEKS,
            },
            'asal' => WaSendLog::ASAL_INBOX,
            'status' => WaSendLog::STATUS_SENT,
            'dikirim_at' => now(),
        ]);

        $device->update(['terakhir_kirim_at' => now()]);

        $mediaUrl = match ($jenis) {
            'media', 'stiker' => (string) ($m['url'] ?? '') ?: null,
            'tombol', 'daftar' => (string) ($m['gambar'] ?? '') ?: null,
            default => null,
        };

        if ($jenis !== 'teks') {
            // Audit kirim kaya: jenis + tujuan tersensor saja, tanpa isi.
            AuditPanel::catat($request, 'inbox.kirim.'.$jenis, (string) $percakapan->id, [
                'tujuan_akhir' => $jenis === 'saluran'
                    ? 'saluran:'.substr(preg_replace('/\D/', '', (string) ($m['saluran'] ?? '')), -4)
                    : '•••'.substr(preg_replace('/\D/', '', $percakapan->nomor), -4),
                'device' => $device->nama,
            ]);
        }

        if ($jenis === 'saluran') {
            return back()->with('success', 'Pesan terkirim ke saluran '.trim((string) ($m['saluran'] ?? '')).' (bukan ke percakapan ini).');
        }

        $percakapan->catat(Pesan::KELUAR, $data['isi'], Pesan::SUMBER_MANUAL, null, $jenis, $mediaUrl);

        return back();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function daftar(Request $request)
    {
        return Percakapan::with('device')
            ->when($request->string('cari')->toString(), function ($q, $cari) {
                $q->where(fn ($w) => $w->where('nama', 'like', "%{$cari}%")
                    ->orWhere('nomor', 'like', "%{$cari}%"));
            })
            ->orderByDesc('pesan_terakhir_pada')
            ->limit(100)
            ->get()
            ->map(fn (Percakapan $p) => [
                'id' => $p->id,
                'nomor' => $p->nomor,
                'nama' => $p->nama,
                'device' => $p->device?->nama,
                'cuplikan' => $p->cuplikan_terakhir,
                'pada' => $p->pesan_terakhir_pada?->toIso8601String(),
                'belum_dibaca' => $p->belum_dibaca,
            ]);
    }
}
