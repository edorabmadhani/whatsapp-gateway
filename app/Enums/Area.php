<?php

namespace App\Enums;

/**
 * Satu area = satu menu = satu grup rute.
 *
 * Enum ini adalah SATU-SATUNYA daftar area yang ada. Menu sidebar dibangkitkan
 * dari sini (lihat HandleInertiaRequests) dan penjaga rute juga memakai nilai
 * yang sama (middleware `akses:<value>`). Karena keduanya membaca sumber yang
 * sama, tidak mungkin ada menu yang tampil tapi rutenya tidak terjaga — atau
 * sebaliknya.
 *
 * Menambah menu baru: tambah case di sini, beri urlnya, lalu pasang
 * `->middleware('akses:<value>')` di grup rutenya. AksesPeranTest akan GAGAL
 * kalau langkah kedua terlupa.
 *
 * Urutan case = urutan menu sidebar. Area panel baru (Grup s.d. Kesehatan
 * Sistem, gelombang UI 2026-12-11) disisipkan mengikuti urutan rencana UI;
 * sub-halaman di dalam satu area adalah TAB di dalam halaman (komponen
 * PageShell), bukan menu sidebar tersendiri — sidebar tetap flat satu sumber.
 */
enum Area: string
{
    case DASHBOARD = 'dashboard';
    case NOMOR = 'nomor';
    case KONTAK = 'kontak';
    case INBOX = 'inbox';
    case GRUP = 'grup';
    case KAMPANYE = 'kampanye';
    case MODERASI = 'moderasi';
    case ASISTEN_AI = 'asisten-ai';
    case LAPORAN = 'laporan';
    case RIWAYAT = 'riwayat';
    case SINKRONISASI = 'sinkronisasi';
    case API = 'api-integrasi';
    case KESEHATAN = 'kesehatan';
    case PENGGUNA = 'pengguna';
    case PENGATURAN = 'pengaturan';

    public function judul(): string
    {
        return match ($this) {
            self::DASHBOARD => 'Dashboard',
            self::NOMOR => 'Nomor WhatsApp',
            self::KONTAK => 'Kontak',
            self::INBOX => 'Inbox',
            self::GRUP => 'Grup',
            self::KAMPANYE => 'Kampanye',
            self::MODERASI => 'Moderasi',
            self::ASISTEN_AI => 'Asisten AI',
            self::LAPORAN => 'Laporan Terjadwal',
            self::RIWAYAT => 'Riwayat Pesan',
            self::SINKRONISASI => 'Sinkronisasi Anggota',
            self::API => 'API & Integrasi',
            self::KESEHATAN => 'Kesehatan Sistem',
            self::PENGGUNA => 'Pengguna',
            self::PENGATURAN => 'Pengaturan',
        };
    }

    public function url(): string
    {
        return '/'.$this->value;
    }

    /** Nama ikon lucide-react; dipetakan ke komponennya di sidebar. */
    public function ikon(): string
    {
        return match ($this) {
            self::DASHBOARD => 'LayoutGrid',
            self::NOMOR => 'Smartphone',
            self::KONTAK => 'Users',
            self::INBOX => 'MessageSquare',
            self::GRUP => 'UsersRound',
            self::KAMPANYE => 'Megaphone',
            self::MODERASI => 'Shield',
            self::ASISTEN_AI => 'Bot',
            self::LAPORAN => 'CalendarClock',
            self::RIWAYAT => 'History',
            self::SINKRONISASI => 'RefreshCw',
            self::API => 'Plug',
            self::KESEHATAN => 'Activity',
            self::PENGGUNA => 'UserCog',
            self::PENGATURAN => 'SlidersHorizontal',
        };
    }

    /** Penjelasan singkat, dipakai di halaman Pengguna. */
    public function keterangan(): string
    {
        return match ($this) {
            self::DASHBOARD => 'Ringkasan',
            self::NOMOR => 'Tautkan & putuskan nomor WhatsApp',
            self::KONTAK => 'Unggah dan validasi daftar kontak',
            self::INBOX => 'Baca dan balas percakapan',
            self::GRUP => 'Daftar grup WhatsApp dan pesertanya',
            self::KAMPANYE => 'Buat dan jalankan broadcast',
            self::MODERASI => 'Log penghapusan spam/judol di grup komunitas',
            self::ASISTEN_AI => 'Richard, asisten AI yang menjawab saat di-mention',
            self::LAPORAN => 'Jadwal laporan otomatis ke grup',
            self::RIWAYAT => 'Lihat pesan yang pernah dikirim',
            self::SINKRONISASI => 'Sinkronisasi anggota situs komunitas ke kontak',
            self::API => 'Dokumentasi dan pemakaian API publik',
            self::KESEHATAN => 'Status layanan, tunnel, dan log sistem',
            self::PENGGUNA => 'Kelola akun dan peran',
            self::PENGATURAN => 'Kuota dan pemanasan untuk semua nomor',
        };
    }
}
