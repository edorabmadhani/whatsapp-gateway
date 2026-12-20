<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WaDevice;
use App\Support\NomorWhatsApp;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Bentuk balasan bersama seluruh API publik.
 *
 * Klien API tidak punya layar yang bisa membaca pesan flash Laravel dan tidak
 * bisa disuruh menebak. Satu bentuk untuk semua balasan — sukses maupun gagal —
 * berarti ia cukup memeriksa `success` sekali, bukan menebak dari kode HTTP
 * sambil berharap badannya berisi apa yang ia kira.
 *
 * KENAPA VALIDASI GAGAL DIBALAS 400, BUKAN 422 BAWAAN LARAVEL
 *
 * .claude/rules/api.md mengunci 400 sebagai kode untuk validasi gagal, dan
 * kontrak yang ditulis di aturan proyek menang atas kebiasaan framework. Karena
 * ValidationException milik Laravel selalu menjadi 422 di penangan galat pusat,
 * penerjemahannya harus dilakukan DI SINI — penangan pusatnya ada di
 * bootstrap/app.php yang dipakai bersama seluruh aplikasi web.
 */
abstract class ApiController extends Controller
{
    /**
     * @param  array<string, mixed>|list<mixed>|null  $data
     */
    protected function sukses(mixed $data = null, string $pesan = '', int $kode = 200): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $data,
            'message' => $pesan,
        ], $kode);
    }

    protected function gagal(string $pesan, int $kode = 400, mixed $data = null): JsonResponse
    {
        return response()->json([
            'success' => false,
            'data' => $data,
            'message' => $pesan,
        ], $kode);
    }

    /**
     * Validasi yang membalas dalam bentuk API, bukan melempar 422.
     *
     * @param  array<string, mixed>  $aturan
     * @param  array<string, string>  $pesan
     * @return array<string, mixed>
     */
    protected function validasi(Request $request, array $aturan, array $pesan = []): array
    {
        try {
            return $request->validate($aturan, $pesan);
        } catch (ValidationException $e) {
            // Kesalahan per-kolom ikut dibawa di `data`: klien API menyusun
            // payloadnya sendiri, jadi "ada yang salah" tanpa menyebut yang mana
            // membuat ia harus menebak — dan menebak berarti mencoba berulang
            // kali, tepat pada endpoint yang paling mahal untuk dicoba-coba.
            throw new HttpResponseException(
                $this->gagal($e->validator->errors()->first(), 400, ['galat' => $e->errors()])
            );
        }
    }

    /**
     * Rapikan nomor tujuan, atau hentikan permintaan dengan 400.
     *
     * Memakai NomorWhatsApp — BUKAN NomorIndonesia. Penerima pesan lewat API
     * boleh dari negara mana pun; aturan ketat "harus nomor seluler Indonesia"
     * hanya berlaku di impor kontak, tempat ia berfungsi sebagai jaring pengaman
     * terhadap kolom yang tertukar, bukan sebagai batasan.
     *
     * Dinormalisasi, bukan sekadar divalidasi: `08123…` dan `+62 812-3…` adalah
     * orang yang sama, dan kalau keduanya masuk apa adanya, pengaman "satu nomor
     * cukup sekali sehari" tidak akan pernah melihatnya sebagai satu nomor.
     */
    protected function nomorTujuan(string $mentah): string
    {
        $hasil = NomorWhatsApp::normalisasi($mentah);

        if ($hasil['nomor'] === null) {
            throw new HttpResponseException(
                $this->gagal('Nomor tujuan tidak valid: '.$hasil['alasan'], 400)
            );
        }

        return $hasil['nomor'];
    }

    /**
     * Nomor pengirim yang boleh disentuh pemegang kunci ini, dicari lewat nama.
     *
     * JANGAN GANTI DENGAN ROUTE-MODEL BINDING `{device:nama}`. Terlihat lebih
     * rapi, tapi tidak menutup apa pun di sini: SubstituteBindings ikut dalam
     * grup middleware `api`, jadi ia berjalan SEBELUM `api.kunci` sempat
     * memeriksa kunci — dan pada saat itu `request()->user()` masih kosong,
     * sehingga scope `terlihatOleh` di WaDevice::resolveRouteBinding tidak
     * membatasi apa pun. Sempat terpasang, dan tesnya membuktikan seorang
     * Operator bisa membaca nomor milik orang lain lewat celah itu.
     *
     * 404 juga untuk nomor yang ADA tapi bukan miliknya. Membalas 403 mengakui
     * bahwa nama itu terpakai, dan dengan begitu seluruh daftar nomor bisa
     * dipetakan lewat tebakan nama — alasan yang sama dipakai
     * WaDevice::resolveRouteBinding.
     */
    protected function nomorPengirim(Request $request, string $nama): WaDevice
    {
        $device = WaDevice::query()
            ->where('nama', $nama)
            ->terlihatOleh($request->user())
            ->first();

        if (! $device) {
            throw new HttpResponseException(
                $this->gagal("Nomor pengirim \"{$nama}\" tidak ditemukan.", 404)
            );
        }

        return $device;
    }
}
