<?php

namespace App\Enums;

/**
 * Peran pengguna dan area yang boleh dibukanya.
 *
 * Matriks di `area()` adalah sumber kebenaran tunggal untuk seluruh sistem:
 * menu sidebar, penjaga rute, dan halaman Pengguna semuanya membacanya dari
 * sini. Jangan pernah menyalin daftar ini ke tempat lain — cukup panggil
 * `boleh()`.
 *
 * Urutan case = urutan keluasan akses, dari paling luas ke paling sempit.
 * Peran khusus satu-pekerjaan (Penaut) ditaruh paling akhir — ia bukan tingkat
 * di atas atau di bawah Agen, melainkan cabang tersendiri.
 */
enum Peran: string
{
    case PEMILIK = 'pemilik';
    case ADMIN = 'admin';
    case OPERATOR = 'operator';
    case AGEN = 'agen';
    case PENAUT = 'penaut';

    /**
     * Area yang boleh dibuka peran ini.
     *
     * @return list<Area>
     */
    public function area(): array
    {
        return match ($this) {
            // Satu-satunya peran yang boleh menyentuh menu Pengguna. Menaruh
            // kelola-akun di peran lain sama saja membuka jalan naik pangkat
            // sendiri: siapa pun yang bisa membuat akun bisa membuat Pemilik.
            self::PEMILIK => Area::cases(),

            // Semua operasional, tanpa kelola akun. Pengaturan ikut dipegang
            // karena isinya batas kirim — bagian dari menjaga nomor tetap sehat,
            // pekerjaan yang sama dengan mengelola nomor.
            // Area panel baru (2026-12-11) ikut dipegang Admin KECUALI API:
            // area API berisi kunci integrasi, khusus Pemilik seperti Pengguna.
            self::ADMIN => [Area::DASHBOARD, Area::NOMOR, Area::KONTAK, Area::INBOX, Area::GRUP, Area::KAMPANYE, Area::MODERASI, Area::ASISTEN_AI, Area::LAPORAN, Area::RIWAYAT, Area::SINKRONISASI, Area::KESEHATAN, Area::PENGATURAN],

            // Menjalankan kampanye, tapi tidak menyentuh sambungan nomor WA —
            // logout/hapus device di sana mematikan sesi yang perlu scan ulang.
            // Riwayat ikut dipegang karena dialah yang menjalankan kampanye dan
            // perlu tahu APA yang gagal. Riwayat sengaja tidak disaring per
            // pemilik nomor — Operator tidak punya nomor atas namanya, jadi
            // penyaringan begitu justru membuat halamannya kosong selamanya.
            self::OPERATOR => [Area::DASHBOARD, Area::KONTAK, Area::KAMPANYE, Area::INBOX, Area::RIWAYAT],

            // Orang CS: cukup membaca dan membalas chat masuk.
            self::AGEN => [Area::DASHBOARD, Area::INBOX],

            // Satu pekerjaan saja: menautkan nomor WhatsApp baru. Sengaja TANPA
            // Dashboard — "hanya nomor" berarti hanya nomor. Karena itu ia
            // mendarat langsung di /nomor setelah login (User::berandaUrl()).
            self::PENAUT => [Area::NOMOR],
        };
    }

    /**
     * Izin berbahaya di dalam area yang sudah boleh dibuka.
     *
     * @return list<Aksi>
     */
    public function aksi(): array
    {
        return match ($this) {
            self::PEMILIK, self::ADMIN => [Aksi::NOMOR_KELOLA, Aksi::NOMOR_SEMUA, Aksi::PANEL_KELOLA],

            // Penaut boleh MENAMBAH nomor, tidak membongkar yang sudah ada:
            // memutus atau menghapus nomor yang sedang dipakai kampanye orang
            // lain bukan bagian dari pekerjaannya. Dan tanpa NOMOR_SEMUA, ia
            // hanya melihat nomor yang ia tautkan sendiri — Penaut yang satu
            // tidak tahu-menahu soal nomor Penaut yang lain.
            self::OPERATOR, self::AGEN, self::PENAUT => [],
        };
    }

    public function boleh(Area $area): bool
    {
        return in_array($area, $this->area(), strict: true);
    }

    public function bolehAksi(Aksi $aksi): bool
    {
        return in_array($aksi, $this->aksi(), strict: true);
    }

    public function label(): string
    {
        return match ($this) {
            self::PEMILIK => 'Pemilik',
            self::ADMIN => 'Admin',
            self::OPERATOR => 'Operator',
            self::AGEN => 'Agen',
            self::PENAUT => 'Penaut Nomor',
        };
    }

    public function keterangan(): string
    {
        return match ($this) {
            self::PEMILIK => 'Akses penuh, termasuk mengelola akun dan peran.',
            self::ADMIN => 'Semua operasional. Tidak bisa mengelola akun.',
            self::OPERATOR => 'Kontak, kampanye, dan inbox. Tidak menyentuh nomor WhatsApp.',
            self::AGEN => 'Hanya membaca dan membalas inbox.',
            self::PENAUT => 'Hanya menautkan nomor WhatsApp baru. Tidak bisa mengubah pengaturan, memutus, atau menghapus nomor yang sudah ada.',
        };
    }

    /** Bentuk siap-kirim ke antarmuka (halaman Pengguna). */
    public static function daftar(): array
    {
        return array_map(fn (self $p) => [
            'nilai' => $p->value,
            'label' => $p->label(),
            'keterangan' => $p->keterangan(),
            'area' => array_map(fn (Area $a) => $a->judul(), $p->area()),
        ], self::cases());
    }
}
