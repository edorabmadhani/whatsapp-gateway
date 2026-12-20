<?php

namespace App\Http\Controllers\Api;

use App\Models\WaDevice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Daftar dan status nomor pengirim.
 *
 * Ini bukan sekadar kenyamanan. Endpoint kirim menolak nomor yang tidak
 * tersambung atau yang kuotanya habis, dan tanpa cara MEMBACA keadaan itu lebih
 * dulu, satu-satunya cara pemanggil mengetahuinya adalah dengan mencoba
 * mengirim — yaitu dengan menembak endpoint yang paling mahal dan paling
 * dibatasi lajunya.
 *
 * Yang terlihat dibatasi scope `terlihatOleh`: pemegang kunci tanpa izin
 * NOMOR_SEMUA hanya melihat nomor yang ia tautkan sendiri, persis seperti di
 * layar.
 */
class NomorController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $nomor = WaDevice::terlihatOleh($request->user())
            ->orderBy('nama')
            ->get()
            ->map(fn (WaDevice $d) => $this->bentuk($d));

        return $this->sukses($nomor, 'Ada '.$nomor->count().' nomor.');
    }

    /**
     * Dicari lewat NAMA, bukan id.
     *
     * Nama device adalah satu-satunya penanda yang dipegang pemanggil API — ia
     * juga yang dikirim sebagai `pengirim` saat kirim. Memaksanya memakai id
     * berarti ia harus menyimpan dua penanda untuk benda yang sama.
     *
     * Sengaja TANPA route-model binding `{device:nama}`: lihat alasannya di
     * ApiController::nomorPengirim — bindingnya berjalan sebelum kunci diperiksa,
     * jadi penjagaan kepemilikan yang menempel di sana tidak menutup apa pun.
     */
    public function show(Request $request, string $nama): JsonResponse
    {
        $device = $this->nomorPengirim($request, $nama);

        return $this->sukses($this->bentuk($device), "Status nomor {$device->nama}.");
    }

    /**
     * @return array<string, mixed>
     */
    private function bentuk(WaDevice $d): array
    {
        $kuota = $d->kuotaEfektif();
        $terpakai = $d->terpakaiHariIni();

        return [
            'nama' => $d->nama,
            'label' => $d->label,
            'nomor' => $d->nomor,
            'status' => $d->status,
            'aktif' => (bool) $d->aktif,
            // `siap` menjawab satu-satunya pertanyaan yang benar-benar ingin
            // ditanyakan pemanggil: boleh saya pakai nomor ini sekarang?
            // Menyusunnya sendiri dari tiga kolom di atas mudah salah, dan
            // salahnya baru ketahuan saat pesan tidak terkirim.
            // `masihAdaKuota()` SENGAJA tidak dipanggil di sini: di dalamnya ia
            // menjalankan terpakaiHariIni() sekali lagi, jadi tiap nomor
            // membayar DUA COUNT ke wa_send_logs untuk angka yang sama. Pada
            // armada 40 nomor yang di-polling tiap detik, itu ~90 kueri per
            // detik ke tabel yang sama yang dibaca kampanye tiap kali memutuskan
            // boleh-kirim-atau-tidak. Perbandingannya dilakukan langsung dari
            // dua angka yang SUDAH dihitung di atas.
            'siap' => $d->aktif && $d->terhubung() && ($kuota === 0 || $terpakai < $kuota),
            'kuota_harian' => $kuota,
            'terpakai_hari_ini' => $terpakai,
            // `null` berarti tanpa batas — bukan nol. Membedakan keduanya
            // penting: nol berarti "jangan kirim lagi hari ini".
            'sisa_hari_ini' => $kuota === 0 ? null : max(0, $kuota - $terpakai),
            'warmup' => $d->statusWarmup(),
            'terakhir_kirim_at' => $d->terakhir_kirim_at?->toIso8601String(),
        ];
    }
}
