# Deploy DANWA di VM Muse (chroot, tanpa Docker)

VM Muse adalah sandbox. Docker dan podman tidak bisa jalan (overlayfs dan
namespace diblokir), semua UDP diblokir, dan DNS bawaannya SERVFAIL untuk SRV.
Karena itu DANWA berjalan di **chroot rootfs** dari image `php:8.4-cli`, dan
dipublikasikan lewat **Cloudflare Tunnel** yang dirangkai manual (mini-dns TCP
dan edge-forwarder lewat proxy egress). Latar belakang lengkap, beserta semua
insiden yang membentuk desain ini, ada di [MUSE-RUNBOOK-INSIDEN.md](MUSE-RUNBOOK-INSIDEN.md).

## Arsitektur

```
Internet ── Cloudflare Tunnel ──> cloudflared (chroot) ──> localhost:8080
              edge-forwarder 127.0.0.1:7844 ── CONNECT ──> hatch-egress-proxy:3128
              mini-dns 127.0.0.2:53 (TCP; SRV argotunnel lokal, sisanya DoH)

chroot rootfs/ (php:8.4-cli + MariaDB + Node 22)
  proxy.cjs :8080  /gerbang/socket.io* → gateway :13715, selain itu → panel :8081
  gateway   node gateway/server.js
  panel     php -S :8081            (bukan artisan serve: env proxy tersaring)
  queue     php artisan queue:work
  scheduler php artisan schedule:work
  MariaDB   127.0.0.1:3306, data di rootfs/var/lib/mysql
```

Folder deploy (`/home/hatch/workspace/danwa-deploy`, bisa diganti lewat env
`DANWA_DEPLOY`):

| Path | Isi |
|---|---|
| `rootfs/` | sistem chroot; kode aplikasi di `rootfs/app/`, database di `rootfs/var/lib/mysql/` |
| `data/.env` | konfigurasi + rahasia (bind mount ke `/app/.env`) |
| `data/credentials/` | sesi WhatsApp (bind mount ke `/app/credentials`) |
| `data/storage/` | log + berkas event (bind mount ke `/app/storage`) |
| `data/cloudflared-token.txt` | token tunnel |
| `start-danwa.sh` | satu-satunya pintu menyalakan atau memulihkan seluruh stack |
| `danwa-ctl.sh` | `status`, `stop`, atau `restart` layanan aplikasi |
| `danwa-artisan.sh` | menjalankan `php artisan ...` di dalam chroot |
| `update.sh` | menerapkan kode repo terbaru |

## Aturan emas (wajib dibaca sebelum menyentuh VM)

1. **Setiap perintah yang butuh `.env`, storage, atau credentials dijalankan
   dalam satu exec yang juga membuat bind mount.** Bind mount hanya berlaku di
   mount namespace exec yang membuatnya. Karena itu semua skrip memanggil
   `danwa_mount` sendiri. Jangan menjalankan `chroot ... php artisan` langsung;
   pakai `danwa-artisan.sh`.
2. **Jangan pernah `pkill -f` untuk layanan aplikasi.** Polanya ikut cocok
   dengan shell agen sendiri. Pakai `danwa-ctl.sh`.
3. **Edit `data/.env` hanya secara in-place**, misalnya dengan editor atau
   Python `open(path, 'r+')`. `sed -i` mengganti inode, sehingga bind mount
   putus diam-diam.
4. **Database wajib MariaDB/MySQL**, karena gateway membaca `wa_devices` dari
   database yang sama.
5. **`rootfs/etc/resolv.conf` harus menunjuk ke mini-dns** (`nameserver 127.0.0.2`,
   `options use-vc`). Skrip menulisnya otomatis. Jangan menyalin milik host.
6. **Jangan menjalankan dua gateway untuk nomor yang sama**, misalnya Muse dan
   VPS sekaligus, karena keduanya saling menendang (kode 428).

## A. Pasang dari nol

### 1. Siapkan Cloudflare Tunnel

1. Buka Cloudflare Zero Trust > Networks > Tunnels > Create tunnel (Cloudflared).
2. Salin token dari perintah instalasi yang ditampilkan (string `eyJ...`).
3. Tambahkan Public Hostname, misalnya `wa.domainanda.com`, dengan service
   `HTTP` dan URL `localhost:8080`.

### 2. Clone repo di VM Muse

Jalankan di VM Muse (lewat agen Muse atau shell VM):

```bash
cd /home/hatch/workspace
git clone https://github.com/edorabmadhani/whatsapp-gateway.git
cd whatsapp-gateway
```

### 3. Jalankan installer, dalam satu exec

```bash
cd /home/hatch/workspace/whatsapp-gateway && bash deploy/muse/install.sh \
  --url https://wa.domainanda.com \
  --tunnel-token "eyJhIjoi...token..." \
  --email admin@domainanda.com
```

Pemasangan pertama butuh 10 sampai 25 menit. Bila exec Muse dibatasi waktunya,
jalankan di latar dan pantau log-nya:

```bash
cd /home/hatch/workspace/whatsapp-gateway && setsid nohup bash deploy/muse/install.sh \
  --url https://wa.domainanda.com --tunnel-token "eyJ..." --email admin@domainanda.com \
  > /home/hatch/workspace/danwa-install.log 2>&1 &
tail -f /home/hatch/workspace/danwa-install.log
```

Installer mengerjakan langkah berikut secara berurutan:

1. Mengunduh rootfs `php:8.4-cli-bookworm` lewat Registry API (`fetch-rootfs.py`).
2. Membuat `data/.env` dengan rahasia acak, menulis token tunnel, dan menyiapkan `data/storage` dan `data/credentials`.
3. Menyalin kode ke `rootfs/app` (`sync-code.sh`).
4. Memasang paket di dalam chroot: ekstensi PHP, MariaDB, Node 22, dan Composer (`provision-chroot.sh`).
5. Menjalankan `composer install`, `npm run build`, dan `npm ci` untuk gateway.
6. Membuat database dan user MariaDB.
7. Memasang skrip runtime dan `cloudflared` ke folder deploy.
8. Menjalankan `start-danwa.sh`, menunggu `/up` sehat, lalu membuat akun pemilik.

Bila RAM VM sempit dan `npm run build` gagal karena kehabisan memori, bangun
asetnya di mesin lain (`npm ci && npm run build`), lalu salin folder
`public/build/` ke `rootfs/app/public/build/`.

### 4. Verifikasi

```bash
D=/home/hatch/workspace/danwa-deploy
bash $D/danwa-ctl.sh status                                   # 5 layanan: loop + proses
curl -s -o /dev/null -w '%{http_code}\n' --noproxy '*' http://127.0.0.1:8080/up   # 200
curl -s http://127.0.0.1:20241/metrics | grep ha_connections  # >= 1
curl -s -o /dev/null -w '%{http_code}\n' https://wa.domainanda.com/               # 200 atau 302
```

### 5. Sambungkan nomor

Login ke panel, buka menu Nomor, tambah nomor, lalu pindai QR dari WhatsApp >
Perangkat tertaut. Cek hasilnya dengan:

```bash
cat /home/hatch/workspace/danwa-deploy/data/storage/wa-status/*.json   # "state":"connected"
```

### 6. Pemulihan otomatis setelah VM restart

Hook dan cron didaftarkan di runtime Muse (bukan di VM), jadi tetap ada
setelah VM diganti. Minta agen Muse mendaftarkan dua hal ini:

- **Hook `danwa-health`**, poll tiap 60 detik, script
  `/home/hatch/workspace/danwa-deploy/danwa-health.sh` (disalin installer).
  Hook ini memeriksa `APP_URL` publik dan handshake
  `/gerbang/socket.io`, serta status WhatsApp per device di
  `data/storage/wa-status/`. Saat sehat hook diam. Saat panel atau gateway
  mati, hook membangunkan agen untuk menjalankan `start-danwa.sh`. Saat
  hanya WhatsApp yang putus, agen cukup melapor dan tidak me-restart apa pun
  (qr/401 = scan ulang, 405 = perbarui versi WA, 440 = klien ganda).
- **Cron `danwa-watchdog`**, tiap 20 menit. Cron ini memeriksa URL publik
  dan `http://127.0.0.1:8080/up`. Bila tidak sehat, cron menjalankan
  `bash /home/hatch/workspace/danwa-deploy/start-danwa.sh`, menunggu
  ±30 detik, memverifikasi ulang, lalu melapor hanya bila tadi mati.

## B. Update kode

```bash
cd /home/hatch/workspace/whatsapp-gateway && git pull && bash deploy/muse/update.sh
```

`update.sh` menjalankan langkah berikut:

1. Mencadangkan kode lama ke `danwa-deploy/backups/app-*.tar.gz` (5 terakhir disimpan).
2. Menyinkronkan kode dengan rsync. `.env`, storage, credentials, dan database dikecualikan.
3. Menjalankan composer, build aset, dan npm gateway.
4. Memperbarui skrip runtime.
5. Menjalankan `danwa-ctl.sh restart`. Entrypoint ikut menjalankan `migrate`.

Tunnel dan MariaDB tidak ikut di-restart.

Bila panel tidak sehat setelah update, kembalikan kode lama dengan:

```bash
D=/home/hatch/workspace/danwa-deploy
tar xzf $D/backups/app-YYYYMMDD-HHMMSS.tar.gz -C $D/rootfs && bash $D/danwa-ctl.sh restart
```

## C. Memindahkan deploy lama ke repo ini

Deploy chroot lama di `/home/hatch/workspace/danwa-deploy` memakai layout yang sama
(`rootfs/app` dan `data/`), jadi tidak perlu install ulang:

```bash
cd /home/hatch/workspace && git clone https://github.com/edorabmadhani/whatsapp-gateway.git
cd whatsapp-gateway && bash deploy/muse/update.sh
```

Perbedaan dibanding deploy lama, perlu dicek sekali setelah pindah:

- Proxy depan sekarang `proxy.cjs`, disalin otomatis oleh `start-danwa.sh`.
  `proxy.js` lama boleh dibiarkan.
- Ada layanan baru, **scheduler** (`schedule:work`). Layanan ini menjalankan
  `kampanye:jalankan` dan `nomor:selaraskan` tiap menit. Kampanye berstatus
  aktif di database akan mulai terkirim. Bila belum mau, tambahkan baris
  `RUN_SCHEDULER=false` ke `data/.env` (in-place) sebelum update.
- Tambahkan `WA_WEBHOOK_BASE_URL=http://127.0.0.1:8080` ke `data/.env`
  (in-place) agar QR baru otomatis memakai webhook lokal.
- `egress-proxy.env` sekarang juga memuat `NO_PROXY` (127.0.0.1 tidak lewat
  proxy) dan variabel CA egress.
- Bind `database.sqlite` tidak dipakai lagi (DANWA memakai MariaDB).

## Perintah harian

```bash
D=/home/hatch/workspace/danwa-deploy
bash $D/start-danwa.sh                         # nyalakan atau pulihkan (idempotent)
bash $D/danwa-ctl.sh status
bash $D/danwa-ctl.sh restart gateway
bash $D/danwa-artisan.sh migrate:status
bash $D/danwa-artisan.sh wa:user staf@domain.com --peran=operator
tail -f $D/data/storage/logs/gateway.log       # juga: panel, queue, scheduler, proxy
tail -f $D/cloudflared.log $D/tunnel-watchdog.log
```

## Cadangan

```bash
D=/home/hatch/workspace/danwa-deploy; TS=$(date +%Y%m%d-%H%M%S); mkdir -p $D/backups
chroot $D/rootfs mariadb-dump --single-transaction danwa | gzip > $D/backups/db-$TS.sql.gz
tar czf $D/backups/files-$TS.tar.gz -C $D data/.env data/credentials data/storage/wa-status
```

`mariadb-dump` lewat socket tidak butuh bind mount, jadi aman dijalankan dari
exec terpisah. Salin hasilnya keluar VM, karena isinya rahasia.

## Masalah umum

| Gejala | Penyebab dan solusi |
|---|---|
| Situs publik 530 atau 1033 | Tunnel putus. Cek `ha_connections` dan `tunnel-watchdog.log`, lalu `start-danwa.sh`. |
| 502 dari Cloudflare | proxy :8080 mati. Jalankan `danwa-ctl.sh status`, lalu `restart proxy`. |
| Laravel 500 tanpa log | Proses dijalankan dari exec tanpa bind mount. Jalankan `danwa-ctl.sh restart`. |
| Login Google cURL error 35/6 | Env proxy hilang di panel. Cek `/proc/<pid php -S>/environ`, lalu `start-danwa.sh` dari shell yang punya `HTTPS_PROXY`. |
| Disconnect 405 | Versi WA Web basi. Perbarui fallback di `gateway/server/whatsapp.js` dari wa-version, lalu jalankan update. |
| QR tidak muncul | Prefix `/gerbang` tidak dibuang. Pastikan proxy yang jalan adalah `proxy.cjs` (`danwa-ctl.sh status`). |
