<?php

namespace App\Http\Controllers;

use App\Enums\Area;
use App\Models\MediaPesan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Menerima berkas yang akan dikirim sebagai pesan non-teks.
 *
 * KENAPA BERKASNYA HARUS PUBLIK, PADAHAL UNGGAHAN KONTAK TIDAK
 *
 * Daftar kontak disimpan di disk `local` karena isinya data pribadi orang lain.
 * Media pesan tidak bisa: seluruh endpoint `/backend-send-media` dan
 * `/backend-send-sticker` menerima **URL**, lalu gerbang sendiri yang menembak
 * HEAD + GET ke URL itu untuk menebak mimetype dan mengunduh isinya. Gerbang
 * tidak membawa sesi login aplikasi ini, jadi berkas di disk privat akan
 * dijawab 403 dan pengiriman gagal tanpa pesan yang jelas — `wa.sendMedia` di
 * gerbang TIDAK punya try/catch, jadi URL yang tak terbaca melempar dan
 * Express 5 membalas HTTP 500 berisi HTML, bukan JSON.
 *
 * Konsekuensinya diterima secara sadar: apa pun yang diunggah lewat sini bisa
 * dibuka siapa saja yang menebak URL-nya. Karena itu nama berkasnya diacak 40
 * karakter (bukan sekadar "jangan pakai nama asli"): tanpa nama yang bisa
 * ditebak, tautannya praktis hanya diketahui yang mengunggah dan penerima.
 *
 * TIGA LAPIS PENJAGAAN, DAN KENAPA KETIGANYA PERLU
 *
 *  1. Ekstensi yang DIKLAIM pengguna harus ada di daftar putih kategorinya.
 *  2. Mimetype hasil BACA ISI berkas (finfo) harus ada di daftar putih yang
 *     sama. Lapis 1 saja tidak cukup — nama berkas sepenuhnya milik penyerang.
 *  3. Ekstensi yang DISIMPAN diambil dari peta mimetype, bukan dari nama yang
 *     dikirim. Ini yang benar-benar menutup unggahan `.php`: sekalipun lapis 1
 *     dan 2 suatu saat bocor, berkasnya mendarat sebagai `.jpg` di folder
 *     statis dan tidak pernah bisa dieksekusi.
 */
class MediaController extends Controller
{
    /**
     * Daftar putih per kategori.
     *
     * Batas ukuran mengikuti dua sumber yang berbeda, jadi jangan disamakan:
     *  - gambar 5 MB dan dokumen 10 MB berasal dari aturan keamanan proyek.
     *  - video & audio 16 MB adalah batas WhatsApp sendiri; menaikkannya cuma
     *    memindahkan kegagalan ke tempat yang lebih sulit dibaca (gerbang mati
     *    saat mengunduh, bukan penolakan yang rapi di sini).
     *  - stiker sengaja paling kecil. Berkas non-.webp dipaksa lewat Jimp di
     *    gerbang (resize 512x512 lalu encode webp) — itu proses CPU sinkron
     *    yang menahan seluruh proses Node, jadi stiker besar menghambat
     *    pengiriman kampanye yang sedang berjalan.
     *
     * @var array<string, array{maks_kb: int, ekstensi: list<string>, mime: array<string, string>}>
     */
    private const KATEGORI = [
        'gambar' => [
            'maks_kb' => 5120,
            'ekstensi' => ['jpg', 'jpeg', 'png', 'webp', 'gif'],
            'mime' => [
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
                'image/gif' => 'gif',
            ],
        ],

        'stiker' => [
            'maks_kb' => 2048,
            'ekstensi' => ['webp', 'png', 'jpg', 'jpeg'],
            'mime' => [
                'image/webp' => 'webp',
                'image/png' => 'png',
                'image/jpeg' => 'jpg',
            ],
        ],

        'video' => [
            'maks_kb' => 16384,
            'ekstensi' => ['mp4', '3gp', 'mov'],
            'mime' => [
                'video/mp4' => 'mp4',
                'video/3gpp' => '3gp',
                'video/quicktime' => 'mov',
            ],
        ],

        'audio' => [
            'maks_kb' => 16384,
            'ekstensi' => ['mp3', 'ogg', 'opus', 'm4a', 'aac'],
            'mime' => [
                'audio/mpeg' => 'mp3',
                'audio/ogg' => 'ogg',
                'audio/opus' => 'opus',
                'audio/mp4' => 'm4a',
                'audio/x-m4a' => 'm4a',
                'audio/aac' => 'aac',
            ],
        ],

        'dokumen' => [
            'maks_kb' => 10240,
            'ekstensi' => ['pdf', 'xlsx', 'xls', 'docx', 'doc', 'csv', 'txt'],
            'mime' => [
                'application/pdf' => 'pdf',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
                'application/vnd.ms-excel' => 'xls',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
                'application/msword' => 'doc',
                'text/csv' => 'csv',
                'text/plain' => 'txt',
            ],
        ],
    ];

    public function store(Request $request): JsonResponse
    {
        // Unggahan ini dipakai dari DUA area (Kampanye dan Inbox), jadi tidak
        // ada satu `akses:<area>` yang benar untuk semuanya: memasang
        // `akses:kampanye` mengunci Agen yang cuma punya Inbox, dan sebaliknya.
        // Penjagaannya dipindah ke sini, membaca matriks peran yang sama.
        $pengguna = $request->user();

        abort_unless(
            $pengguna && ($pengguna->boleh(Area::KAMPANYE) || $pengguna->boleh(Area::INBOX)),
            403,
            'Kamu tidak punya akses untuk mengunggah media pesan.'
        );

        $request->validate([
            'kategori' => ['required', 'string', Rule::in(array_keys(self::KATEGORI))],
            'berkas' => ['required', 'file'],
        ], [
            'kategori.in' => 'Kategori media tidak dikenal.',
            'berkas.required' => 'Berkas belum dipilih.',
        ]);

        $kategori = $request->string('kategori')->toString();
        $aturan = self::KATEGORI[$kategori];

        /** @var UploadedFile $berkas */
        $berkas = $request->file('berkas');

        $mime = $this->periksa($berkas, $kategori, $aturan);

        // Nama berkas SEPENUHNYA dibuang. Bukan sekadar "jangan pakai nama
        // asli": nama unggahan orang kerap membocorkan isi yang tak berniat
        // dibagi (mis. "Harga Distributor 2026.xlsx") padahal berkasnya mendarat
        // di folder yang bisa dibuka publik. Ekstensinya pun diambil dari peta
        // mimetype, jadi tidak ada satu pun karakter dari pengguna yang ikut
        // masuk ke path.
        $namaSimpan = Str::random(40).'.'.$aturan['mime'][$mime];

        // Dipisah per bulan supaya satu folder tidak menampung puluhan ribu
        // berkas — itu membuat pembersihan berkala dan `ls` di server tidak
        // bisa dipakai lagi.
        $path = $berkas->storeAs("media/{$kategori}/".now()->format('Y/m'), $namaSimpan, 'public');

        $url = Storage::disk('public')->url($path);

        $this->ingatkanBilaTautanStorageHilang();

        $media = MediaPesan::create([
            'kategori' => $kategori,
            'path' => $path,
            'url' => $url,
            'nama_asli' => $this->namaAsliAman($berkas),
            'mime' => $mime,
            'ukuran' => (int) $berkas->getSize(),
            'diunggah_oleh' => $pengguna->id,
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $media->id,
                'url' => $url,
                'kategori' => $kategori,
                'mime' => $mime,
                'ukuran' => $media->ukuran,
                'nama_asli' => $media->nama_asli,
            ],
            'message' => 'Berkas terunggah.',
        ], 201);
    }

    /**
     * Tiga lapis pemeriksaan; mengembalikan mimetype yang sudah terbukti.
     *
     * @param  array{maks_kb: int, ekstensi: list<string>, mime: array<string, string>}  $aturan
     *
     * @throws ValidationException
     */
    private function periksa(UploadedFile $berkas, string $kategori, array $aturan): string
    {
        $maksBytes = $aturan['maks_kb'] * 1024;

        if ($berkas->getSize() > $maksBytes) {
            $maksMb = round($aturan['maks_kb'] / 1024, 1);

            throw ValidationException::withMessages([
                'berkas' => "Ukuran berkas maksimal {$maksMb} MB untuk kategori {$kategori}.",
            ]);
        }

        $ekstensi = mb_strtolower($berkas->getClientOriginalExtension());

        if (! in_array($ekstensi, $aturan['ekstensi'], true)) {
            throw ValidationException::withMessages([
                'berkas' => 'Jenis berkas tidak diizinkan. Untuk '.$kategori.' pakai: '
                    .implode(', ', $aturan['ekstensi']).'.',
            ]);
        }

        // `getMimeType()` MEMBACA ISI berkas (finfo), bukan header yang dikirim
        // peramban — header `Content-Type` pada bagian multipart sepenuhnya
        // dikendalikan pengirim dan tidak boleh dipercaya. Karena itu berkas
        // bernama `.jpg` yang isinya skrip PHP tetap tertangkap di sini.
        $mime = mb_strtolower((string) $berkas->getMimeType());

        if (! isset($aturan['mime'][$mime])) {
            throw ValidationException::withMessages([
                'berkas' => 'Isi berkas tidak cocok dengan jenis yang diizinkan untuk '.$kategori.'.',
            ]);
        }

        return $mime;
    }

    /**
     * Nama asli disimpan untuk jejak audit dan ditampilkan kembali ke
     * pengunggah, jadi ia HARUS dijinakkan dulu: nama berkas adalah masukan
     * pengguna yang paling sering lolos tanpa diperiksa. Pemisah path dibuang
     * supaya tidak ada `../` yang ikut tersimpan, dan tag HTML dibuang supaya
     * tidak ada yang terbawa ke antarmuka.
     */
    private function namaAsliAman(UploadedFile $berkas): string
    {
        $nama = basename(str_replace('\\', '/', $berkas->getClientOriginalName()));
        $nama = preg_replace('/[\x00-\x1F\x7F<>"\']/u', '', $nama) ?? '';

        return mb_substr(trim($nama), 0, 180) ?: 'berkas';
    }

    /**
     * `storage:link` yang belum dijalankan adalah kegagalan yang paling sulit
     * didiagnosis di fitur ini: unggahan sukses, URL terlihat benar, lalu
     * pengiriman gagal jauh di gerbang dengan pesan yang tidak menyebut berkas
     * sama sekali. Dicatat sebagai peringatan, bukan dijadikan galat, supaya
     * berkasnya tetap tersimpan dan tautannya hidup begitu symlink dibuat.
     */
    private function ingatkanBilaTautanStorageHilang(): void
    {
        $tautan = public_path('storage');

        if (is_link($tautan) || is_dir($tautan)) {
            return;
        }

        Log::warning('public/storage belum ditautkan — URL media tidak akan bisa dibaca gerbang. Jalankan `php artisan storage:link`.');
    }
}
