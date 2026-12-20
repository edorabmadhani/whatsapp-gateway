<?php

use App\Http\Controllers\ApiKeyController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\GerbangSocketController;
use App\Http\Controllers\GerbangTokenController;
use App\Http\Controllers\InboxController;
use App\Http\Controllers\KampanyeController;
use App\Http\Controllers\KontakController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\PengaturanController;
use App\Http\Controllers\PenggunaController;
use App\Http\Controllers\RiwayatController;
use App\Http\Controllers\WebhookWaController;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('welcome');
})->name('home');

Route::middleware(['auth'])->group(function () {
    // Semua peran boleh membuka dashboard, tapi penjaganya tetap dipasang:
    // kalau suatu saat matriks di Peran::area() berubah, halaman ini ikut
    // menyesuaikan sendiri tanpa perlu diingat.
    Route::get('dashboard', [DashboardController::class, 'index'])
        ->middleware('akses:dashboard')->name('dashboard');

    Route::prefix('nomor')->name('devices.')->middleware('akses:nomor')->group(function () {
        Route::get('/', [DeviceController::class, 'index'])->name('index');
        Route::post('/', [DeviceController::class, 'store'])->name('store');

        // Membongkar nomor yang SUDAH ada — bukan menambah. Peran Penaut boleh
        // masuk halaman ini untuk menautkan nomor baru, tapi tidak boleh
        // mengubah kuota/warmup, memutus, atau menghapus nomor milik kampanye
        // yang sedang berjalan.
        Route::put('{device}', [DeviceController::class, 'update'])
            ->middleware('aksi:nomor_kelola')->name('update');
        Route::delete('{device}', [DeviceController::class, 'destroy'])
            ->middleware('aksi:nomor_kelola')->name('destroy');

        // Meminta QR berarti MEMULAI sesi pemasangan baru di gerbang, jadi
        // dibatasi lajunya supaya tidak terpanggil beruntun karena klik ganda.
        Route::post('normalisasi-nomor', [DeviceController::class, 'normalisasiNomor'])->name('normalisasi');

        Route::post('{device}/siapkan', [DeviceController::class, 'siapkan'])
            ->middleware('throttle:20,1')->name('siapkan');

        Route::post('{device}/qr', [DeviceController::class, 'qr'])
            ->middleware('throttle:10,1')->name('qr');

        // Read-only di sisi gerbang — dipanggil tiap 3 detik saat menunggu scan.
        Route::get('{device}/status', [DeviceController::class, 'status'])
            ->middleware('throttle:120,1')->name('status');

        // Pemeriksaan sungguhan: membuktikan sesi masih hidup, bukan sekadar
        // membaca klaim gerbang. Dua panggilan gerbang per nomor dan salah
        // satunya menempuh jalur WhatsApp, jadi batasnya lebih ketat daripada
        // /status — cukup untuk beberapa kali "Periksa semua" per menit.
        Route::post('{device}/periksa', [DeviceController::class, 'periksa'])
            ->middleware('throttle:60,1')->name('periksa');

        Route::post('{device}/profil', [DeviceController::class, 'profil'])->name('profil');

        Route::post('{device}/logout', [DeviceController::class, 'logout'])
            ->middleware('aksi:nomor_kelola')->name('logout');
    });

    Route::prefix('kontak')->name('kontak.')->middleware('akses:kontak')->group(function () {
        Route::get('/', [KontakController::class, 'index'])->name('index');
        Route::post('/', [KontakController::class, 'store'])->name('store');
        Route::get('{daftar}', [KontakController::class, 'show'])->name('show');
        Route::get('{daftar}/unduh', [KontakController::class, 'unduh'])->name('unduh');
        Route::post('{daftar}/validasi', [KontakController::class, 'validasi'])->name('validasi');
        Route::post('{daftar}/impor-ulang', [KontakController::class, 'imporUlang'])->name('impor-ulang');
        Route::post('{daftar}/tanpa-cek', [KontakController::class, 'pakaiTanpaCek'])->name('tanpa-cek');
        Route::delete('{daftar}', [KontakController::class, 'destroy'])->name('destroy');
    });

    // Unggahan media pesan (gambar, video, audio, dokumen, stiker).
    //
    // Dijaga DUA area sekaligus karena endpoint ini dipakai dari Kampanye DAN
    // dari Inbox: memasang `akses:kampanye` mengunci Agen yang cuma punya
    // Inbox, dan `akses:inbox` mengunci peran yang cuma menyusun kampanye.
    //
    // Lajunya dibatasi karena tiap panggilan menulis berkas ke disk publik.
    Route::post('media', [MediaController::class, 'store'])
        ->middleware(['akses:kampanye,inbox', 'throttle:30,1'])->name('media.store');

    Route::prefix('inbox')->name('inbox.')->middleware('akses:inbox')->group(function () {
        Route::get('/', [InboxController::class, 'index'])->name('index');
        Route::get('daftar', [InboxController::class, 'daftarJson'])->name('daftar');

        // Dipanggil dari layout di halaman mana pun, tiap 10 detik per tab.
        // Batasnya dilonggarkan karena satu orang bisa membuka beberapa tab.
        Route::get('lonceng', [InboxController::class, 'lonceng'])
            ->middleware('throttle:120,1')->name('lonceng');
        Route::get('{percakapan}/thread', [InboxController::class, 'thread'])->name('thread');
        // Throttle kirim (P2 kirim kaya): satu percakapan per aksi,
        // maks 60 balasan/menit per pengguna — jauh di atas ketik manusia,
        // cukup untuk menjegal loop/skrip dari sesi panel.
        Route::post('{percakapan}/balas', [InboxController::class, 'balas'])
            ->middleware('throttle:60,1')->name('balas');
    });

    // Riwayat pesan terkirim: satu-satunya cara melihat APA yang sudah dikirim,
    // dari nomor mana, dan kenapa gagal. Ekspor CSV dijaga penjaga yang SAMA —
    // berkasnya memuat isi pesan dan nomor tujuan, persis data yang ditutup
    // halaman daftarnya, jadi penjaganya tidak boleh lebih longgar.
    Route::prefix('riwayat')->name('riwayat.')->middleware('akses:riwayat')->group(function () {
        Route::get('/', [RiwayatController::class, 'index'])->name('index');
        Route::get('ekspor', [RiwayatController::class, 'ekspor'])->name('ekspor');
    });

    Route::prefix('kampanye')->name('kampanye.')->middleware('akses:kampanye')->group(function () {
        Route::get('/', [KampanyeController::class, 'index'])->name('index');
        Route::get('baru', [KampanyeController::class, 'create'])->name('create');
        Route::post('/', [KampanyeController::class, 'store'])->name('store');
        Route::post('pratinjau', [KampanyeController::class, 'pratinjau'])->name('pratinjau');
        Route::get('{kampanye}', [KampanyeController::class, 'show'])->name('show');

        // Hanya untuk kampanye yang masih draf — dijaga di controller, karena
        // status kampanyenya baru diketahui setelah modelnya dimuat.
        Route::get('{kampanye}/edit', [KampanyeController::class, 'edit'])->name('edit');
        Route::put('{kampanye}', [KampanyeController::class, 'update'])->name('update');
        Route::post('{kampanye}/jalankan', [KampanyeController::class, 'jalankan'])->name('jalankan');
        Route::post('{kampanye}/jeda', [KampanyeController::class, 'jeda'])->name('jeda');
        Route::post('{kampanye}/hentikan', [KampanyeController::class, 'hentikan'])->name('hentikan');
        Route::post('{kampanye}/balasan', [KampanyeController::class, 'simpanBalasan'])->name('balasan');
        Route::delete('{kampanye}', [KampanyeController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('pengguna')->name('pengguna.')->middleware('akses:pengguna')->group(function () {
        Route::get('/', [PenggunaController::class, 'index'])->name('index');
        Route::post('/', [PenggunaController::class, 'store'])->name('store');
        Route::post('{pengguna}/sandi', [PenggunaController::class, 'ubahSandi'])->name('sandi');
        Route::post('{pengguna}/peran', [PenggunaController::class, 'ubahPeran'])->name('peran');

        // Kunci API bisa mengirim WhatsApp tanpa layar dan tanpa penonton,
        // jadi penerbitannya duduk di area Pengguna — area yang hanya boleh
        // dibuka Pemilik, tempat peran dan sandi orang lain juga diatur.
        Route::post('{pengguna}/api-key', [ApiKeyController::class, 'terbitkan'])->name('api-key.terbit');
        Route::delete('{pengguna}/api-key', [ApiKeyController::class, 'cabut'])->name('api-key.cabut');
        Route::delete('{pengguna}', [PenggunaController::class, 'destroy'])->name('destroy');
    });

    Route::prefix('pengaturan')->name('pengaturan.')->middleware('akses:pengaturan')->group(function () {
        Route::get('/', [PengaturanController::class, 'index'])->name('index');
        Route::post('/', [PengaturanController::class, 'simpan'])->name('simpan');

        // Mengubah batas kirim nomor yang mungkin sedang dipakai kampanye
        // berjalan, jadi dijaga izin yang sama dengan mengelola nomor.
        Route::post('terapkan', [PengaturanController::class, 'terapkanKeSemua'])
            ->middleware('aksi:nomor_kelola')->name('terapkan');
    });

    // Panel baru gelombang UI 2026-12-11 (Grup/Moderasi/Asisten AI/Laporan/
    // Sinkronisasi/API/Kesehatan) — rute-rutenya di berkas tersendiri.
    require __DIR__.'/panel-baru.php';

    // Dipanggil nginx (auth_request) sebelum meneruskan koneksi socket.io ke
    // gerbang. Tidak pernah dibuka langsung oleh peramban.
    //
    // Dijaga `akses:nomor` — bukan sekadar `auth`. Socket.io gerbang tidak punya
    // autentikasi sendiri, jadi siapa pun yang lolos ke sana bisa memicu
    // LogoutDevice dan menghapus kredensial nomor mana pun yang ia tahu
    // namanya. Itu persis kuasa yang tidak boleh dipegang Operator dan Agen.
    Route::get('gerbang/auth', GerbangSocketController::class)
        ->middleware('akses:nomor')->name('gerbang.auth');

    // Menerbitkan token socket.io (HMAC) yang membatasi pemegangnya ke nomor yang
    // terlihat olehnya. Karena nginx aaPanel tak punya auth_request, INILAH gerbang
    // socket yang sebenarnya — dijaga `akses:nomor`, sama dengan halaman Nomor.
    Route::get('gerbang/token', GerbangTokenController::class)
        ->middleware('akses:nomor')->name('gerbang.token');
});

// Dipanggil gerbang MPWA, bukan peramban: tanpa sesi, tanpa CSRF.
// Dijaga rahasia di query karena gerbang tidak bisa menyetel header khusus.
Route::post('api/webhook/wa', WebhookWaController::class)
    ->middleware('throttle:300,1')
    ->withoutMiddleware([ValidateCsrfToken::class])
    ->name('webhook.wa');

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';


