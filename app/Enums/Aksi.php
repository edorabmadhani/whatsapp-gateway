<?php

namespace App\Enums;

/**
 * Izin yang lebih halus daripada Area.
 *
 * Area menjawab "boleh buka menu ini?". Aksi menjawab "boleh melakukan hal
 * berbahaya ini DI DALAM menu yang sudah boleh dibuka?".
 *
 * Lapis ini ada karena "boleh menambah" dan "boleh membongkar" bukan hal yang
 * sama. Peran Penaut perlu masuk ke area Nomor untuk menautkan nomor baru, tapi
 * memberinya kuasa penuh di sana berarti ia juga bisa memutus sesi nomor yang
 * sedang dipakai kampanye orang lain.
 *
 * Jangan menambah Aksi untuk hal yang sudah cukup dijaga di tingkat Area —
 * setiap lapis tambahan adalah satu tempat lagi yang bisa lupa dipasang.
 */
enum Aksi: string
{
    /**
     * Mengubah pengaturan, memutus (logout), dan menghapus nomor yang SUDAH
     * ada. Ketiganya merusak: logout menuntut scan ulang, hapus ikut membuang
     * kredensial di gerbang, dan mengubah warmup pada nomor yang sudah berjalan
     * menurunkan batas kirimnya kembali ke hari pertama.
     */
    case NOMOR_KELOLA = 'nomor_kelola';

    /**
     * Melihat dan menyentuh SEMUA nomor, bukan hanya yang ia tautkan sendiri.
     *
     * Sengaja terpisah dari NOMOR_KELOLA: "boleh membongkar" dan "boleh melihat
     * milik orang lain" dua pertanyaan berbeda, dan menggabungkannya akan salah
     * begitu ada peran yang butuh salah satunya saja.
     *
     * Tanpa izin ini, seseorang hanya melihat nomor dengan `dibuat_oleh` = dia.
     * Nomor lama (tanpa pemilik) ikut tersembunyi — itu disengaja: kalau tidak,
     * pemisahannya bocor untuk setiap nomor yang dibuat sebelum kolom itu ada.
     */
    case NOMOR_SEMUA = 'nomor_semua';

    /**
     * Menulis konfigurasi panel baru (gelombang UI 2026-12-11): menandai
     * false-positive moderasi, dan di gelombang berikut bank kata, persona
     * Richard, jadwal laporan, kill switch. Membaca halamannya cukup dijaga
     * Area; mengubah perilakunya butuh izin ini. Pemilik + Admin saja —
     * Operator/Agen/Penaut tidak memegang area panel baru sama sekali.
     */
    case PANEL_KELOLA = 'panel_kelola';

    public function judul(): string
    {
        return match ($this) {
            self::NOMOR_KELOLA => 'Kelola nomor yang sudah ada',
            self::NOMOR_SEMUA => 'Lihat semua nomor, bukan hanya miliknya',
            self::PANEL_KELOLA => 'Mengubah konfigurasi panel (moderasi, asisten AI, laporan)',
        };
    }
}
