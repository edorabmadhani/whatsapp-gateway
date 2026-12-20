/**
 * Supervisor gerbang DANWA.
 *
 * MEMAKAI PM2, BUKAN systemd — meski rencana awal menyiapkan unit systemd
 * (docs/patch-produksi/danwa-gerbang.service, kini tidak dipakai).
 *
 * Alasannya ditemukan saat cutover: PM2 sudah menyupervisi `wa-dandy-queue`
 * milik DANWA sendiri, plus dua proses lain di mesin yang sama, dan
 * `pm2-root.service` sudah aktif saat boot. Menaruh gerbang di systemd akan
 * membuat dua komponen DANWA hidup di bawah dua supervisor berbeda — status
 * proses harus dicari di dua tempat, dan pola itulah yang bikin gerbang lama
 * sempat dikira "tidak disupervisi" (`command -v pm2` gagal karena pm2 ada di
 * bawah nvm, di luar PATH root).
 *
 * Berkas `.cjs`: package.json gerbang memakai "type": "module", sedangkan PM2
 * membaca berkas konfigurasi sebagai CommonJS.
 */
module.exports = {
  apps: [
    {
      name: 'danwa-gerbang',
      script: 'server.js',
      cwd: '/var/www/danwa/gateway',
      interpreter: '/www/server/nvm/versions/node/v24.14.1/bin/node',

      // Satu proses saja. Sesi Baileys eksklusif — dua salinan atas kredensial
      // yang sama membuat WhatsApp mencabut perangkat tertaut.
      instances: 1,
      exec_mode: 'fork',

      // Daemon PM2 milik root, tapi prosesnya WAJIB turun ke `www` — sama
      // seperti gerbang lama. Folder credentials/ dimiliki www:www; kalau
      // gerbang jalan sebagai root, setiap sesi baru yang discan menulis berkas
      // milik root ke sana, dan gerbang berikutnya (yang jalan sebagai www)
      // tidak bisa memperbaruinya lagi.
      //
      // Namanya `uid`/`gid`, bukan `user` — `user` diam-diam diabaikan.
      uid: 'www',
      gid: 'www',

      // Gerbang tidak punya alasan sah untuk berhenti sendiri.
      autorestart: true,
      restart_delay: 5000,

      // RAM mesin 2,4 GB dan dipakai bersama. Puluhan sesi Baileys menumbuhkan
      // cache Signal terus-menerus; tanpa batas, satu kebocoran mencekik semua.
      max_memory_restart: '700M',

      // Waktu tunggu sesudah SIGINT sebelum PM2 memaksa SIGKILL.
      //
      // Bakunya 1.600 ms — terlalu pendek. Penutupan rapi di server.js menutup
      // setiap soket WhatsApp supaya server MELEPAS sesinya sekarang juga;
      // kalau prosesnya dibunuh di tengah jalan, sesi yang belum sempat ditutup
      // tetap dianggap hidup oleh WhatsApp, dan koneksi berikutnya bentrok
      // dengannya — conflict, device_removed, scan ulang.
      //
      // 12 detik memberi ruang untuk batas 8 detik di dalam tutupRapi().
      kill_timeout: 12000,

      // Gerbang membaca .env milik Laravel lewat server/lib/env.js, jadi tidak
      // ada berkas konfigurasi kedua yang perlu diselaraskan. Yang di bawah ini
      // hanya penegasan agar tetap benar walau dijalankan dari cwd lain.
      env: {
        NODE_ENV: 'production',
      },

      merge_logs: true,
      time: true,
    },
  ],
};
