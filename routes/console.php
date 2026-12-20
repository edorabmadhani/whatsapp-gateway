<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Denyut pengiriman kampanye.
 *
 * Tiap menit, bukan tiap detik: jeda antar pesan yang aman berada di kisaran
 * puluhan detik sampai beberapa menit, jadi resolusi satu menit sudah cukup
 * dan jauh lebih hemat daripada proses yang terus berjalan.
 *
 * withoutOverlapping mencegah dua denyut berjalan bersamaan kalau satu tik
 * kebetulan lambat — tanpa itu, satu pesan bisa terkirim dua kali.
 */
Schedule::command('kampanye:jalankan')
    ->everyMinute()
    ->withoutOverlapping()
    ->runInBackground();

/*
 * Selaraskan status nomor dengan gerbang.
 *
 * Tiap menit: satu panggilan `/info-devices` mengembalikan semua device, jadi
 * biayanya tetap ringan berapa pun jumlah nomornya. Tanpa ini, nomor yang
 * putus tetap tertulis "Tersambung" dan terus dipilih sebagai pengirim.
 */
Schedule::command('nomor:selaraskan')
    ->everyMinute()
    ->withoutOverlapping();
