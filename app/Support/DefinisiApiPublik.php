<?php

namespace App\Support;

use App\Http\Controllers\Api\CekNomorController;
use App\Http\Controllers\Api\KirimController;
use App\Http\Controllers\Api\NomorController;

/**
 * SATU sumber definisi API publik (P1b, 2026-12-11).
 *
 * routes/api.php MEMBANGKITKAN rute dari daftar ini dan halaman
 * API & Integrasi menampilkan dokumentasi dari daftar yang sama —
 * dokumentasi tidak bisa menyimpang dari rute yang benar-benar terpasang.
 * Menambah endpoint = tambah satu entri di sini (+ metode controller).
 *
 * Catatan jumlah: rencana UI menyebut "13 endpoint"; routes/api.php yang
 * nyata berisi 11 (8 kirim + 2 nomor + 1 cek-nomor). Angka 13 tampaknya
 * ikut menghitung dua grup middleware. Yang didokumentasikan di sini
 * adalah 11 yang benar-benar ada.
 *
 * grup 'kirim' → middleware api.kunci:inbox + throttle:api-kirim
 * grup 'baca'  → middleware api.kunci + throttle:api-baca
 */
final class DefinisiApiPublik
{
    public const HEADER_KUNCI = 'X-Api-Key';

    /**
     * @return list<array{metode:string,uri:string,nama:string,grup:string,
     *     controller:class-string,aksi:?string,deskripsi:string,
     *     parameter:list<array{nama:string,wajib:bool,keterangan:string}>,balasan:string}>
     */
    public static function semua(): array
    {
        $umum = [
            ['nama' => 'pengirim', 'wajib' => true, 'keterangan' => 'Nama device/nomor pengirim (mis. WA-Asisten), bukan id.'],
            ['nama' => 'tujuan', 'wajib' => true, 'keterangan' => 'Nomor tujuan; format 08…, +62…, atau 62… dinormalisasi.'],
        ];

        return [
            [
                'metode' => 'POST', 'uri' => 'kirim/teks', 'nama' => 'api.kirim.teks', 'grup' => 'kirim',
                'controller' => KirimController::class, 'aksi' => 'teks',
                'deskripsi' => 'Kirim pesan teks.',
                'parameter' => [...$umum,
                    ['nama' => 'pesan', 'wajib' => true, 'keterangan' => 'Isi pesan, maks 4000 karakter.'],
                    ['nama' => 'footer', 'wajib' => false, 'keterangan' => 'Catatan kaki, maks 200 karakter.'],
                ],
                'balasan' => '201 {id, pengirim, tujuan, tipe, dikirim_at, kuota{terpakai_hari_ini, sisa_hari_ini}}',
            ],
            [
                'metode' => 'POST', 'uri' => 'kirim/media', 'nama' => 'api.kirim.media', 'grup' => 'kirim',
                'controller' => KirimController::class, 'aksi' => 'media',
                'deskripsi' => 'Kirim media dari URL yang bisa dijangkau server gerbang.',
                'parameter' => [...$umum,
                    ['nama' => 'url', 'wajib' => true, 'keterangan' => 'URL berkas media (maks 2048 karakter).'],
                    ['nama' => 'tipe', 'wajib' => true, 'keterangan' => 'image | video | audio | document.'],
                    ['nama' => 'caption', 'wajib' => false, 'keterangan' => 'Keterangan media, maks 1000 karakter.'],
                ],
                'balasan' => '201 seperti kirim/teks, tipe=media.',
            ],
            [
                'metode' => 'POST', 'uri' => 'kirim/stiker', 'nama' => 'api.kirim.stiker', 'grup' => 'kirim',
                'controller' => KirimController::class, 'aksi' => 'stiker',
                'deskripsi' => 'Kirim stiker dari URL berkas.',
                'parameter' => [...$umum,
                    ['nama' => 'url', 'wajib' => true, 'keterangan' => 'URL berkas stiker.'],
                ],
                'balasan' => '201 seperti kirim/teks, tipe=stiker.',
            ],
            [
                'metode' => 'POST', 'uri' => 'kirim/lokasi', 'nama' => 'api.kirim.lokasi', 'grup' => 'kirim',
                'controller' => KirimController::class, 'aksi' => 'lokasi',
                'deskripsi' => 'Kirim titik lokasi. Koordinat tepat 0 ditolak gerbang.',
                'parameter' => [...$umum,
                    ['nama' => 'latitude', 'wajib' => true, 'keterangan' => 'Angka -90..90, tidak boleh 0.'],
                    ['nama' => 'longitude', 'wajib' => true, 'keterangan' => 'Angka -180..180, tidak boleh 0.'],
                    ['nama' => 'nama', 'wajib' => false, 'keterangan' => 'Nama tempat, maks 120 karakter.'],
                ],
                'balasan' => '201 seperti kirim/teks, tipe=lokasi.',
            ],
            [
                'metode' => 'POST', 'uri' => 'kirim/vcard', 'nama' => 'api.kirim.vcard', 'grup' => 'kirim',
                'controller' => KirimController::class, 'aksi' => 'vcard',
                'deskripsi' => 'Kirim kartu kontak (vCard).',
                'parameter' => [...$umum,
                    ['nama' => 'nama', 'wajib' => true, 'keterangan' => 'Nama kontak, maks 120 karakter.'],
                    ['nama' => 'telepon', 'wajib' => true, 'keterangan' => 'Nomor telepon kontak.'],
                ],
                'balasan' => '201 seperti kirim/teks, tipe=vcard.',
            ],
            [
                'metode' => 'POST', 'uri' => 'kirim/polling', 'nama' => 'api.kirim.polling', 'grup' => 'kirim',
                'controller' => KirimController::class, 'aksi' => 'polling',
                'deskripsi' => 'Kirim polling. Pilihan harus unik (suara kembali sebagai hash teks).',
                'parameter' => [...$umum,
                    ['nama' => 'nama', 'wajib' => true, 'keterangan' => 'Pertanyaan polling, maks 200 karakter.'],
                    ['nama' => 'opsi', 'wajib' => true, 'keterangan' => 'Array 2–12 pilihan unik, tiap maks 100 karakter.'],
                    ['nama' => 'boleh_ganda', 'wajib' => false, 'keterangan' => 'Boolean: boleh memilih lebih dari satu.'],
                ],
                'balasan' => '201 seperti kirim/teks, tipe=polling.',
            ],
            [
                'metode' => 'POST', 'uri' => 'kirim/tombol', 'nama' => 'api.kirim.tombol', 'grup' => 'kirim',
                'controller' => KirimController::class, 'aksi' => 'tombol',
                'deskripsi' => 'Kirim pesan bertombol (maks 3, batas WhatsApp).',
                'parameter' => [...$umum,
                    ['nama' => 'pesan', 'wajib' => true, 'keterangan' => 'Isi pesan, maks 1000 karakter.'],
                    ['nama' => 'tombol', 'wajib' => true, 'keterangan' => 'Array 1–3 tombol (balas/tautan/salin/telepon).'],
                    ['nama' => 'footer', 'wajib' => false, 'keterangan' => 'Catatan kaki.'],
                    ['nama' => 'gambar', 'wajib' => false, 'keterangan' => 'URL gambar header; kosong = gambar bawaan.'],
                ],
                'balasan' => '201 seperti kirim/teks, tipe=tombol.',
            ],
            [
                'metode' => 'POST', 'uri' => 'kirim/daftar', 'nama' => 'api.kirim.daftar', 'grup' => 'kirim',
                'controller' => KirimController::class, 'aksi' => 'daftar',
                'deskripsi' => 'Kirim pesan daftar (list message).',
                'parameter' => [...$umum,
                    ['nama' => 'teks', 'wajib' => true, 'keterangan' => 'Isi pesan, maks 1000 karakter.'],
                    ['nama' => 'teks_tombol', 'wajib' => true, 'keterangan' => 'Label tombol pembuka daftar, maks 20 karakter.'],
                    ['nama' => 'daftar', 'wajib' => true, 'keterangan' => 'Array 1–10 bagian {judul?, baris[1–10]}.'],
                    ['nama' => 'footer', 'wajib' => false, 'keterangan' => 'Catatan kaki.'],
                    ['nama' => 'gambar', 'wajib' => false, 'keterangan' => 'URL gambar header.'],
                ],
                'balasan' => '201 seperti kirim/teks, tipe=daftar.',
            ],
            [
                'metode' => 'GET', 'uri' => 'nomor', 'nama' => 'api.nomor.index', 'grup' => 'baca',
                'controller' => NomorController::class, 'aksi' => 'index',
                'deskripsi' => 'Daftar nomor pengirim yang terlihat pemegang kunci, beserta kuota & kesiapan.',
                'parameter' => [],
                'balasan' => '200 daftar {nama, label, nomor, status, aktif, siap, kuota_harian, terpakai_hari_ini, sisa_hari_ini, warmup, terakhir_kirim_at}',
            ],
            [
                'metode' => 'GET', 'uri' => 'nomor/{nama}', 'nama' => 'api.nomor.show', 'grup' => 'baca',
                'controller' => NomorController::class, 'aksi' => 'show',
                'deskripsi' => 'Status satu nomor pengirim, dicari lewat nama device.',
                'parameter' => [
                    ['nama' => 'nama', 'wajib' => true, 'keterangan' => 'Nama device pada path (bukan id).'],
                ],
                'balasan' => '200 bentuk sama dengan satu baris GET nomor; 404 bila tidak ada/tidak terlihat.',
            ],
            [
                'metode' => 'POST', 'uri' => 'cek-nomor', 'nama' => 'api.cek-nomor', 'grup' => 'baca',
                'controller' => CekNomorController::class, 'aksi' => null,
                'deskripsi' => 'Periksa nomor terdaftar di WhatsApp. Jawaban hanya "terbukti ada" (terdaftar=true, pasti=true) atau "belum bisa dipastikan" (terdaftar=null) — tidak pernah vonis "tidak ada".',
                'parameter' => [
                    ['nama' => 'pengirim', 'wajib' => true, 'keterangan' => 'Nama device yang sesinya dipakai memeriksa.'],
                    ['nama' => 'nomor', 'wajib' => true, 'keterangan' => 'Nomor yang diperiksa.'],
                ],
                'balasan' => '200 {nomor, terdaftar: true|null, pasti, pengirim}',
            ],
        ];
    }

    /** Izin yang dituntut grup endpoint, untuk dokumentasi. */
    public static function izin(string $grup): string
    {
        return $grup === 'kirim'
            ? 'Kunci valid + peran pemilik kunci boleh area Inbox'
            : 'Kunci valid (peran apa pun yang aktif)';
    }
}
