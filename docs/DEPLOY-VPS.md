# Deploy DANWA di VPS (Docker Compose)

Panduan ini memasang DANWA (panel Laravel 12 dan gateway WhatsApp Baileys) di
VPS Linux mana pun yang bisa menjalankan Docker. Satu perintah membuat `.env`
berisi rahasia acak, membangun image, menyalakan database, menjalankan migrasi,
dan membuat akun pemilik.

## Yang terpasang

```
Internet ── Caddy (HTTPS) / Cloudflare Tunnel / Nginx ──> 127.0.0.1:8080
                                                            │
  container app ──────────────────────────────────────────────┤
    proxy.cjs :8080  /gerbang/socket.io* → gateway :13715 (prefix dibuang)
                     selain itu          → panel php -S :8081
    gateway   node gateway/server.js (Baileys, 127.0.0.1:13715)
    queue     php artisan queue:work
    scheduler php artisan schedule:work (kampanye + selaraskan status nomor)
  container db ── MariaDB 11.8 (satu database untuk panel + gateway)
```

Data persisten ada di folder `data/` di samping repo:

| Path | Isi | Hilang = |
|---|---|---|
| `.env` | konfigurasi + semua rahasia | harus dibuat ulang, sesi lama tidak terbaca |
| `data/credentials/` | sesi WhatsApp per nomor | semua nomor scan QR ulang |
| `data/mysql/` | database MariaDB | semua data panel hilang |
| `data/storage/` | log, unggahan, berkas event | riwayat log/unggahan hilang |

## Kebutuhan

- VPS Ubuntu 22.04/24.04 atau Debian 12, minimal 2 vCPU, 2 GB RAM (build
  pertama butuh sekitar 2 GB; tambahkan swap bila RAM 1 GB), disk 10 GB.
- Akses root lewat SSH (login langsung sebagai root), atau user yang sudah
  menjadi anggota grup `docker`.
- Domain, misalnya `wa.domainanda.com`, bila panel mau diakses publik.

## 1. Pasang Docker

Login sebagai root, lalu:

```bash
curl -fsSL https://get.docker.com | sh
docker compose version     # harus v2.x atau lebih baru
```

Bila login memakai user biasa, minta admin server memasukkan user itu ke grup
`docker`, lalu logout dan login lagi.

## 2. Ambil kode

```bash
cd /opt
git clone https://github.com/edorabmadhani/whatsapp-gateway.git danwa
cd /opt/danwa
```

## 3. Pasang

Pilih cara membuka panel ke internet.

**A. Caddy, HTTPS otomatis.** Buat dulu DNS A record `wa.domainanda.com` ke
IP VPS, dan buka port 80 dan 443 di firewall.

```bash
bash deploy/vps/install.sh \
  --url https://wa.domainanda.com \
  --caddy wa.domainanda.com \
  --email admin@domainanda.com
```

**B. Cloudflare Tunnel, tanpa membuka port.** Buat tunnel di Cloudflare Zero
Trust > Networks > Tunnels, salin tokennya, lalu tambahkan Public Hostname
`wa.domainanda.com` dengan service `http://app:8080`.

```bash
bash deploy/vps/install.sh \
  --url https://wa.domainanda.com \
  --tunnel "eyJhIjoi...token..." \
  --email admin@domainanda.com
```

**C. Nginx yang sudah ada di VPS.** Jalankan installer tanpa `--caddy` atau
`--tunnel`, lalu pakai konfigurasi di bagian [Nginx](#nginx-sebagai-reverse-proxy).

```bash
bash deploy/vps/install.sh --url https://wa.domainanda.com --email admin@domainanda.com
```

Installer mencetak email dan sandi akun pemilik di akhir. Simpan sandinya,
lalu ganti setelah login pertama.

## 4. Sambungkan nomor WhatsApp

1. Buka `https://wa.domainanda.com`, lalu login.
2. Buka menu **Nomor** dan tambah nomor.
3. Di HP, buka WhatsApp > Perangkat tertaut > Tautkan perangkat, lalu pindai QR.
4. Status berubah jadi *Connected*. Sesi tersimpan di `data/credentials/`, jadi
   restart sesudahnya tersambung lagi tanpa QR.

Webhook pesan masuk otomatis memakai `WA_WEBHOOK_BASE_URL=http://127.0.0.1:8080`
(gateway memanggil panel di dalam container yang sama, tanpa lewat internet).

## Operasi harian

```bash
cd /opt/danwa
docker compose ps                                # status container
docker compose logs -f app                       # log gabungan
docker compose exec app danwa-ctl status         # status 5 layanan di dalam app
docker compose exec app danwa-ctl restart gateway
docker compose exec app php artisan migrate:status
docker compose exec app php artisan wa:user staf@domain.com --peran=operator
tail -f data/storage/logs/gateway.log            # log per layanan
```

Setelah mengedit `.env`, jalankan `docker compose restart app`. Bila memakai
profil Caddy atau Tunnel, sertakan juga profilnya saat menjalankan `up`/`down`:
`docker compose --profile caddy up -d`.

### Update ke versi terbaru

```bash
cd /opt/danwa && bash deploy/vps/update.sh
```

Skrip ini mencadangkan data, menjalankan `git pull`, membangun ulang image,
lalu menyalakan ulang container. Migrasi berjalan otomatis. Sesi WhatsApp tetap.

### Cadangan

```bash
bash deploy/vps/backup.sh            # hasil di ./backups, 14 terakhir disimpan
```

Contoh cron harian jam 02:30 (`crontab -e` sebagai root):

```
30 2 * * * cd /opt/danwa && bash deploy/vps/backup.sh >> backups/cron.log 2>&1
```

Salin folder `backups/` ke luar VPS. Isinya rahasia: sesi WhatsApp dan sandi database.

**Pulihkan dari cadangan** (misalnya di VPS baru, setelah langkah 1 dan 2):

```bash
cd /opt/danwa
tar xzf files-YYYYMMDD-HHMMSS.tar.gz          # mengembalikan .env, data/credentials, data/storage
mkdir -p data/mysql
docker compose up -d db
sleep 20
gunzip -c db-YYYYMMDD-HHMMSS.sql.gz | docker compose exec -T db sh -c 'exec mariadb -u root -p"$MARIADB_ROOT_PASSWORD" "$MARIADB_DATABASE"'
bash deploy/vps/install.sh                     # .env sudah ada, jadi langsung build + nyalakan
```

## Nginx sebagai reverse proxy

WebSocket wajib diteruskan, karena QR dikirim lewat socket.io:

```nginx
server {
    listen 443 ssl http2;
    server_name wa.domainanda.com;
    # ssl_certificate ... (certbot)

    client_max_body_size 64m;

    location / {
        proxy_pass http://127.0.0.1:8080;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        proxy_set_header X-Forwarded-Proto $scheme;
        proxy_read_timeout 120s;
    }
}
```

## Pindah dari instalasi lama (VM Muse atau server lain)

1. Di server lama, hentikan gateway supaya sesi tidak dipakai dua tempat. Dua
   gateway untuk nomor yang sama saling menendang (kode 428).
2. Salin `credentials/` lama ke `data/credentials/` di VPS.
3. Dump database lama (`mariadb-dump danwa > danwa.sql`), lalu impor seperti
   pada langkah pemulihan di atas.
4. Samakan nilai `APP_KEY`, `MPWA_WEBHOOK_SECRET`, `WA_BACKEND_SECRET`, dan
   `WA_SOCKET_SECRET` di `.env` VPS dengan nilai lama, supaya data terenkripsi
   dan webhook yang tersimpan tetap valid.
5. Jalankan `docker compose up -d`, lalu cek `data/storage/wa-status/*.json`.

## Masalah umum

| Gejala | Penyebab dan solusi |
|---|---|
| `install.sh`: "Tidak bisa bicara ke daemon Docker" | Login sebagai root, atau masukkan user ke grup `docker`. |
| QR tidak muncul | Reverse proxy tidak meneruskan WebSocket. Pakai konfigurasi Nginx di atas, atau Caddy/Tunnel. |
| Disconnect kode **405** | Versi WA Web basi. Gateway mengambil versi terbaru otomatis; bila gagal, perbarui angka fallback di `gateway/server/whatsapp.js` (cari `1056554060`) dari [wa-version](https://raw.githubusercontent.com/wppconnect-team/wa-version/main/versions.json), lalu `update.sh --no-pull`. |
| Disconnect kode **428** | Nomor yang sama tersambung di dua gateway. Matikan yang lain. |
| Pesan masuk tidak tercatat di Inbox | `MPWA_WEBHOOK_SECRET` kosong atau webhook device salah. Cek kolom `webhook` di tabel `wa_devices`. |
| Panel 500 setelah ganti `.env` | Jalankan `docker compose restart app`, lalu cek `data/storage/logs/laravel-*.log`. |
| Login Google `redirect_uri_mismatch` | `APP_URL` harus https publik, dan redirect URI di Google Console harus `APP_URL/auth/google/callback`. |
