<?php

namespace App\Services\Kirim;

use App\Models\WaDevice;
use App\Services\Mpwa\MpwaClient;
use Illuminate\Support\Str;

/**
 * Membuktikan sebuah nomor masih benar-benar hidup.
 *
 * Dipakai dua tempat dengan alasan yang sama: tombol "Periksa" di halaman
 * nomor, dan mesin kirim ketika sebuah pengiriman gagal.
 *
 * KENAPA TIDAK MEMBACA PESAN ERROR SAJA. Dulu mesin kirim menebak dari teks
 * balasan gerbang — nomor dianggap mati kalau pesannya memuat "check your
 * connection". Tebakan itu meleset: gerbang hanya mengucapkan kalimat itu
 * ketika ada exception. Sesi yang mati diam-diam menempuh jalur normal dan
 * membalas "Failed to send message!" saja, yang tidak cocok pola mana pun.
 * Akibatnya nomor mati tetap tertulis tersambung, terus terpilih sebagai
 * pengirim, dan seluruh kampanye berhenti oleh circuit breaker alih-alih
 * berpindah ke nomor lain.
 *
 * Karena itu di sini gerbang DITANYA, bukan ditebak — dan klaimnya pun
 * dibuktikan, karena klaim "Connected" terbukti bisa bohong.
 */
class PemeriksaNomor
{
    public function __construct(private readonly MpwaClient $mpwa) {}

    public function periksa(WaDevice $device): HasilPeriksaNomor
    {
        $info = $this->mpwa->infoDevice($device->nama);

        $diklaimHidup = $info['ok'] && Str::lower((string) $info['status']) === 'connected';

        // Gerbang MENOLAK MENJAWAB itu bukan pengakuan bahwa nomornya mati.
        // Batasnya 60 permintaan/menit untuk semua endpoint sekaligus, jadi
        // pada laju kirim tinggi penolakan 429 lumrah terjadi — dan kalau itu
        // dibaca sebagai "terputus", satu lonjakan laju bisa menepikan
        // BELASAN nomor yang sebenarnya sehat sekaligus.
        //
        // 401/403 ikut di sini sejak penjagaan rahasia dipasang di gerbang
        // (X-Gerbang-Secret). Rahasia yang salah ketik di salah satu sisi
        // membuat SETIAP permintaan ditolak — dan tanpa baris ini, penolakan
        // itu terbaca sebagai "semua nomor mati" lalu SELURUH armada ditandai
        // terputus sekaligus. Kesalahan konfigurasi tidak boleh bisa menghapus
        // kolam pengirim.
        if (in_array((int) ($info['kode'] ?? 0), [401, 403, 429, 500, 502, 503, 504], true)) {
            return new HasilPeriksaNomor(
                VonisNomor::TIDAK_DIUJI,
                'Gerbang sedang menolak permintaan (kode '.$info['kode'].') — status nomor ini belum bisa dipastikan.',
            );
        }

        if (! $diklaimHidup) {
            // Pengakuan "saya tidak tersambung" layak dipercaya — yang tidak
            // layak dipercaya justru klaim sebaliknya. Device yang belum pernah
            // ditautkan tetap "pending": belum pernah hidup berbeda artinya
            // dari sudah mati.
            if ($device->status !== WaDevice::STATUS_PENDING) {
                $device->update(['status' => WaDevice::STATUS_DISCONNECTED]);
            }

            return new HasilPeriksaNomor(
                VonisNomor::TERPUTUS,
                'Gerbang melaporkan nomor ini tidak tersambung. Perlu ditautkan ulang.',
            );
        }

        if (! $device->nomor) {
            // Identitas nomor baru diketahui lewat event socket saat penautan.
            // Tanpa itu tidak ada sasaran yang aman untuk diuji.
            return new HasilPeriksaNomor(
                VonisNomor::TIDAK_DIUJI,
                'Gerbang bilang tersambung, tapi nomornya belum diketahui sehingga tidak bisa diuji. Tautkan ulang untuk mengambil identitasnya.',
            );
        }

        // `check-number` harus menempuh jalur WhatsApp yang sesungguhnya, jadi
        // sesi yang mati tidak akan bisa menjawabnya — dan tidak ada pesan apa
        // pun yang terkirim ke siapa pun.
        $uji = $this->mpwa->cekNomorRinci($device->nama, $device->nomor);

        // Sama seperti di atas: gerbang yang menolak menjawab BUKAN bukti sesi
        // mati. Tanpa pemeriksaan ini, satu lonjakan laju kirim menepikan nomor
        // sehat satu per satu — terbukti di lapangan pada jeda 2 detik.
        //
        // 401/403 ikut di sini sejak penjagaan rahasia dipasang di gerbang
        // (X-Gerbang-Secret). Rahasia yang salah ketik di salah satu sisi
        // membuat SETIAP permintaan ditolak — dan tanpa baris ini, penolakan
        // itu terbaca sebagai "semua nomor mati" lalu SELURUH armada ditandai
        // terputus sekaligus. Kesalahan konfigurasi tidak boleh bisa menghapus
        // kolam pengirim.
        if (in_array((int) $uji['kode'], [401, 403, 429, 500, 502, 503, 504], true)) {
            return new HasilPeriksaNomor(
                VonisNomor::TIDAK_DIUJI,
                'Gerbang sedang menolak permintaan (kode '.$uji['kode'].') — status nomor ini belum bisa dipastikan.',
            );
        }

        // Dibedakan dari "sesi bisu": kalau gerbang menandai masalahnya ada di
        // sisi PENGIRIM (sesinya bahkan tidak bisa disambung), pesannya harus
        // menyebut itu. Vonisnya sama-sama MERAGUKAN — status TIDAK diturunkan
        // dari sini — tapi orang yang membaca layar berhak tahu bedanya.
        if (($uji['pengirim_bermasalah'] ?? false) === true) {
            return new HasilPeriksaNomor(
                VonisNomor::MERAGUKAN,
                'Sesi nomor ini tidak bisa disambung saat diuji. Kemungkinan besar sudah mati — sebaiknya tautkan ulang sebelum dipakai kampanye.',
            );
        }

        if ($uji['ada'] === null) {
            // Gerbang bilang hidup, tapi sesinya bisu. Status TIDAK diubah di
            // sini: satu pemeriksaan yang meleset tidak boleh membuang nomor
            // sehat dari kolam kampanye. Pemanggilnya yang memutuskan — mesin
            // kirim punya bukti tambahan (pengirimannya barusan juga gagal),
            // tombol manual tidak.
            return new HasilPeriksaNomor(
                VonisNomor::MERAGUKAN,
                'Gerbang bilang tersambung, tapi sesinya tidak menjawab saat diuji. Kemungkinan besar sudah mati — sebaiknya tautkan ulang sebelum dipakai kampanye.',
            );
        }

        $device->update([
            'status' => WaDevice::STATUS_CONNECTED,
            'terakhir_terhubung_at' => now(),
        ]);

        return new HasilPeriksaNomor(
            VonisNomor::AKTIF,
            'Sesi menjawab — nomor ini benar-benar siap dipakai.',
        );
    }
}
