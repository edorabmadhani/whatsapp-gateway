<?php

use App\Http\Controllers\ApiKeyController;
use App\Http\Controllers\Panel\ApiIntegrasiController;
use App\Http\Controllers\Panel\AsistenAiController;
use App\Http\Controllers\Panel\GrupController;
use App\Http\Controllers\Panel\KesehatanController;
use App\Http\Controllers\Panel\LaporanController;
use App\Http\Controllers\Panel\ModerasiController;
use App\Http\Controllers\Panel\SinkronisasiController;
use Illuminate\Support\Facades\Route;

/*
 * Rute panel baru (gelombang UI 2026-12-11: fondasi P0, lanjut P1/P2).
 *
 * Berkas ini di-require DI DALAM grup `auth` routes/web.php. Setiap area
 * wajib `akses:<value Area>` (AksesPeranTest gagal bila lupa); endpoint tulis
 * konfigurasi wajib tambahan `aksi:panel_kelola` (Pemilik+Admin).
 * Sub-halaman satu area = tab di dalam halaman (PageShell), bukan rute menu
 * baru — kecuali tab butuh URL sendiri, tetap di bawah prefix area yang sama.
 */

Route::prefix('grup')->name('grup.')->middleware('akses:grup')->group(function () {
    Route::get('/', [GrupController::class, 'index'])->name('index');
    // P1b Aksi asistif — kick/invite TIDAK punya rute eksekusi (manual).
    Route::post('aksi/link', [GrupController::class, 'link'])
        ->middleware('aksi:panel_kelola')->name('aksi.link');
    Route::post('aksi/link/regenerasi', [GrupController::class, 'regenerasiLink'])
        ->middleware('aksi:panel_kelola')->name('aksi.link.regenerasi');
    Route::post('aksi/cek-link', [GrupController::class, 'cekLink'])
        ->middleware('aksi:panel_kelola')->name('aksi.cek-link');
    Route::post('aksi/gabung', [GrupController::class, 'gabung'])
        ->middleware('aksi:panel_kelola')->name('aksi.gabung');
    // Multi-nomor: matriks kapabilitas (menyalakan = Pemilik, guard di
    // RegistryGrup), sinkron registry per device, klasifikasi staging.
    Route::post('kapabilitas', [GrupController::class, 'kapabilitas'])
        ->middleware(['aksi:panel_kelola', 'throttle:60,1'])->name('kapabilitas');
    Route::post('sinkron-registry', [GrupController::class, 'sinkronRegistry'])
        ->middleware(['aksi:panel_kelola', 'throttle:12,1'])->name('sinkron-registry');
    Route::post('klasifikasi', [GrupController::class, 'klasifikasi'])
        ->middleware(['aksi:panel_kelola', 'throttle:30,1'])->name('klasifikasi');
});

Route::prefix('moderasi')->name('moderasi.')->middleware('akses:moderasi')->group(function () {
    Route::get('/', [ModerasiController::class, 'index'])->name('index');
    Route::post('{log}/false-positive', [ModerasiController::class, 'tandaiFalsePositive'])
        ->middleware('aksi:panel_kelola')->name('false-positive');
    // P1a: Bank Kata & Domain + Persetujuan Auto-Learning.
    Route::post('bank/tambah', [ModerasiController::class, 'bankTambah'])
        ->middleware('aksi:panel_kelola')->name('bank.tambah');
    Route::post('bank/aktif', [ModerasiController::class, 'bankAktif'])
        ->middleware('aksi:panel_kelola')->name('bank.aktif');
    Route::post('bank/hapus', [ModerasiController::class, 'bankHapus'])
        ->middleware('aksi:panel_kelola')->name('bank.hapus');
    Route::post('bank/muat-ulang', [ModerasiController::class, 'bankMuatUlang'])
        ->middleware('aksi:panel_kelola')->name('bank.muat-ulang');
    Route::post('persetujuan/keputusan', [ModerasiController::class, 'keputusan'])
        ->middleware('aksi:panel_kelola')->name('persetujuan.keputusan');
    // P2: Stiker & Laporan Anggota + Pengaturan Deteksi.
    Route::get('stiker/gambar/{berkas}', [ModerasiController::class, 'gambarStiker'])
        ->where('berkas', '[A-Za-z0-9_-]+\.webp')->name('stiker.gambar');
    Route::post('stiker/blokir', [ModerasiController::class, 'stikerBlokir'])
        ->middleware(['aksi:panel_kelola', 'throttle:30,1'])->name('stiker.blokir');
    Route::post('stiker/lepas-blokir', [ModerasiController::class, 'stikerLepasBlokir'])
        ->middleware(['aksi:panel_kelola', 'throttle:30,1'])->name('stiker.lepas-blokir');
    Route::post('stiker/abaikan', [ModerasiController::class, 'stikerAbaikan'])
        ->middleware('aksi:panel_kelola')->name('stiker.abaikan');
    Route::post('laporan-anggota/tandai', [ModerasiController::class, 'laporanTandai'])
        ->middleware('aksi:panel_kelola')->name('laporan-anggota.tandai');
    Route::post('deteksi/kategori', [ModerasiController::class, 'deteksiKategori'])
        ->middleware(['aksi:panel_kelola', 'throttle:60,1'])->name('deteksi.kategori');
    Route::post('deteksi/admin', [ModerasiController::class, 'deteksiAdmin'])
        ->middleware(['aksi:panel_kelola', 'throttle:10,1'])->name('deteksi.admin');
});

Route::prefix('asisten-ai')->name('asisten_ai.')->middleware('akses:asisten-ai')->group(function () {
    Route::get('/', [AsistenAiController::class, 'index'])->name('index');
    Route::post('config', [AsistenAiController::class, 'simpanConfig'])
        ->middleware('aksi:panel_kelola')->name('config.simpan');
    Route::post('log/tandai-buruk', [AsistenAiController::class, 'tandaiBuruk'])
        ->middleware('aksi:panel_kelola')->name('log.tandai-buruk');
});

Route::get('kesehatan', [KesehatanController::class, 'index'])
    ->middleware('akses:kesehatan')->name('kesehatan.index');
Route::post('kesehatan/kill-switch', [KesehatanController::class, 'killSwitch'])
    ->middleware(['akses:kesehatan', 'aksi:panel_kelola'])->name('kesehatan.kill-switch');
Route::post('kesehatan/device-kill-switch', [KesehatanController::class, 'killSwitchDevice'])
    ->middleware(['akses:kesehatan', 'aksi:panel_kelola', 'throttle:30,1'])->name('kesehatan.device-kill-switch');

// P1b: Laporan Terjadwal (Jadwal + Riwayat & Draf), Sinkronisasi
// Anggota read-only, API & Integrasi (khusus Pemilik via matriks Peran).
Route::prefix('laporan')->name('laporan.')->middleware('akses:laporan')->group(function () {
    Route::get('/', [LaporanController::class, 'index'])->name('index');
    Route::post('toggle', [LaporanController::class, 'toggle'])
        ->middleware('aksi:panel_kelola')->name('toggle');
    Route::post('kirim-ulang', [LaporanController::class, 'kirimUlang'])
        ->middleware('aksi:panel_kelola')->name('kirim-ulang');
    // P2: Template Laporan.
    Route::post('template', [LaporanController::class, 'simpanTemplate'])
        ->middleware(['aksi:panel_kelola', 'throttle:30,1'])->name('template.simpan');
});

Route::get('sinkronisasi', [SinkronisasiController::class, 'index'])
    ->middleware('akses:sinkronisasi')->name('sinkronisasi.index');
// P2: trigger manual (antrean permintaan + segarkan peserta; throttle
// keras di controller: 1/jam + satu pending).
Route::post('sinkronisasi/trigger', [SinkronisasiController::class, 'trigger'])
    ->middleware(['akses:sinkronisasi', 'aksi:panel_kelola', 'throttle:6,1'])->name('sinkronisasi.trigger');

Route::get('api-integrasi', [ApiIntegrasiController::class, 'index'])
    ->middleware('akses:api-integrasi')->name('api_integrasi.index');
// P2: rotate/revoke kunci dari halaman API (Pemilik saja via area;
// modal ketik ulang nama + audit di ApiKeyController).
Route::post('api-integrasi/{pengguna}/rotate', [ApiKeyController::class, 'rotate'])
    ->middleware(['akses:api-integrasi', 'aksi:panel_kelola', 'throttle:10,1'])->name('api_integrasi.rotate');
Route::post('api-integrasi/{pengguna}/revoke', [ApiKeyController::class, 'cabutPanel'])
    ->middleware(['akses:api-integrasi', 'aksi:panel_kelola', 'throttle:10,1'])->name('api_integrasi.revoke');
