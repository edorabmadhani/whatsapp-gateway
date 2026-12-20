<?php

namespace App\Services\Kirim;

enum VonisNomor: string
{
    /** Sesi menjawab lewat jalur WhatsApp sungguhan. */
    case AKTIF = 'aktif';

    /** Gerbang mengaku tersambung, tapi sesinya tidak menjawab saat diuji. */
    case MERAGUKAN = 'meragukan';

    /** Gerbang sendiri mengaku nomornya tidak tersambung. */
    case TERPUTUS = 'terputus';

    /** Belum ada identitas nomor, jadi tidak ada sasaran uji yang aman. */
    case TIDAK_DIUJI = 'tidak_diuji';

    /**
     * Apakah nomornya patut dianggap tidak bisa dipakai mengirim.
     *
     * `MERAGUKAN` ikut dihitung DI SINI, tapi hanya dipakai mesin kirim —
     * di sana ada bukti tambahan yang tidak dimiliki tombol manual: sebuah
     * pengiriman baru saja gagal. Gagal kirim DAN gagal diuji, dua sinyal yang
     * saling bebas, sudah cukup untuk menepikan nomor itu daripada membiarkan
     * seluruh kampanye berhenti karenanya.
     */
    public function nomornyaBermasalah(): bool
    {
        return $this === self::TERPUTUS || $this === self::MERAGUKAN;
    }
}
