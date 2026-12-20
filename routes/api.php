<?php

use App\Support\DefinisiApiPublik;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API publik DANWA
|--------------------------------------------------------------------------
|
| Seluruh berkas ini berada di belakang `api.kunci` (CekApiKey): tanpa sesi,
| tanpa CSRF, tanpa cookie. Autentikasinya satu-satunya adalah header
| `X-Api-Key`, dan kuasanya mengikuti PERAN pemilik kunci — bukan peran
| tersendiri.
|
| Webhook masuk dari gerbang TIDAK ada di sini. Ia tetap di routes/web.php
| (`api/webhook/wa`) karena penjaganya berbeda: rahasia di query, bukan kunci
| pengguna, sebab gerbang tidak bisa menyetel header khusus.
|
| RUTE DIBANGKITKAN DARI DefinisiApiPublik (P1b): satu daftar yang juga
| dibaca halaman dokumentasi API & Integrasi, jadi docs tidak bisa
| menyimpang dari rute nyata. Perilaku sama persis dengan penulisan manual
| sebelumnya: dua grup middleware yang sama, nama rute yang sama.
|
| Batas laju `api-kirim` dan `api-baca` DIDAFTARKAN DI AppServiceProvider,
| bukan di sini. Berkas rute tidak pernah dimuat lagi setelah `route:cache`,
| sedangkan rute hasil cache tetap membawa `throttle:api-kirim` — limiter yang
| tidak terdaftar membuat seluruh API membalas 500 tanpa jejak yang jelas.
|
| KIRIM — dijaga `api.kunci:inbox`. Mengirim lewat API adalah kuasa yang sama
| persis dengan membalas dari Inbox; izinnya dibaca dari matriks yang sama
| (Peran::area()). Penaut tidak bisa mengirim lewat API sekali pun punya kunci.
|
| BACA — cukup `api.kunci`, tanpa area. Isinya hanya nomor yang memang sudah
| terlihat oleh pemegang kunci (scope `terlihatOleh`). Sengaja tanpa
| `akses:nomor`: Operator dan Agen boleh mengirim tapi tidak boleh membuka
| area Nomor — daftar ini cara mereka tahu nomor mana yang siap dipakai.
| Parameter nomor/{nama} adalah nama device, BUKAN id, dan sengaja string
| biasa bukan route-model binding (SubstituteBindings berjalan SEBELUM
| `api.kunci`; lihat ApiController::nomorPengirim).
*/

foreach (['kirim' => ['api.kunci:inbox', 'throttle:api-kirim'], 'baca' => ['api.kunci', 'throttle:api-baca']] as $grup => $middleware) {
    Route::middleware($middleware)->group(function () use ($grup) {
        foreach (DefinisiApiPublik::semua() as $e) {
            if ($e['grup'] !== $grup) {
                continue;
            }
            $tujuan = $e['aksi'] === null ? $e['controller'] : [$e['controller'], $e['aksi']];
            Route::match([$e['metode']], $e['uri'], $tujuan)->name($e['nama']);
        }
    });
}
