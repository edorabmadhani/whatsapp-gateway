# Catatan Insiden & Jebakan DANWA di VM Muse

> Riwayat pengalaman deploy nyata. Prosedur pemasangan terbaru ada di
> [DEPLOY-MUSE.md](DEPLOY-MUSE.md); dokumen ini menjelaskan *kenapa* skripnya
> berbentuk seperti itu. Beberapa nama berkas lama (mis. `proxy.js`,
> `setup3-chroot.sh`) kini menjadi `proxy.cjs`, `install.sh`, `provision-chroot.sh`.

Panduan lengkap menjalankan DANWA (panel Laravel 12 + gateway WhatsApp
Baileys) di VM sandbox Muse, ditulis dari pengalaman deploy nyata
2026-11-30 s.d. 2026-12-03 — termasuk semua jebakan yang pernah bikin
situs mati dan cara menghindarinya sejak awal.

Target akhir: **https://wa.domainanda.com** menyajikan panel
DANWA, gateway WhatsApp tersambung tanpa QR ulang, dan seluruh tumpukan
**sembuh sendiri** bila proses mati atau VM diganti platform.

---

## 1. Arsitektur

Docker tidak bisa dipakai (sandbox melarang operasi netns), jadi stack
berjalan di **chroot rootfs** dari layer image resmi `php:8.4-cli`
(PHP 8.4 wajib: composer.lock butuh >= 8.4.1).

```
Internet ── Cloudflare Tunnel ──> localhost:8080
                                                        │ proxy.js
                          ┌─────────────────────────────┴─────────────┐
                          │ /gerbang/socket.io*  → gateway :13715     │
                          │ (prefix /gerbang DIBUANG)                 │
                          │ selain itu           → panel php -S :8081 │
                          └───────────────────────────────────────────┘
Panel (Laravel) ── MySQL/MariaDB 11.8 (di chroot, db `danwa`) ── Gateway
```

Lokasi penting di VM (`~/workspace/danwa-deploy/`):

| Path | Isi |
|---|---|
| `rootfs/` | rootfs chroot (kode aplikasi di `rootfs/app/`) |
| `data/` | state persisten, di-bind-mount ke chroot: `.env`, `storage/`, `credentials/` (sesi WA), `cloudflared-token.txt` |
| `start-danwa.sh` | satu-satunya pintu masuk menyalakan seluruh stack |
| `danwa-ctl.sh` | kontrol layanan aplikasi: `status\|stop\|restart [gateway queue proxy panel]` |
| `tunnel-loop.sh` | supervisor mini-dns / edge-forwarder / cloudflared |
| `tunnel-watchdog.sh` | penjaga tunnel (cek metrik cloudflared tiap 60 detik) |

Layanan aplikasi (sejak PR #6) berjalan di bawah
`rootfs/app/service-loop.sh`: identitas layanan = **flock + pidfile** di
`/run/danwa/<nama>.lock`, BUKAN pencocokan teks proses.

## 2. Aturan Emas (melewatkan satu saja = stack mati)

1. **Nyalakan seluruh stack dalam SATU exec** lewat `start-danwa.sh`.
   Bind mount dibuat di mount namespace exec yang menjalankannya;
   proses dari exec lain masuk namespace baru TANPA bind (melihat .env/
   db/storage placeholder → Laravel 500 tanpa log). Jangan pernah
   menyalakan layanan satu-satu dari exec terpisah.
2. **JANGAN PERNAH `pkill -f` untuk layanan aplikasi.** Pola teksnya
   mencocokkan command line shell agen sendiri (host /proc ter-mount di
   chroot) — sudah 3x mematikan shell sendiri. Pakai HANYA
   `danwa-ctl.sh`. Jangan juga membunuh MariaDB (port 3306): entrypoint
   mengecek socket-nya dan memakai instance yang sudah jalan.
3. **Edit `data/.env` HANYA in-place** (mis. python `open(path,'w')`,
   inode sama). `sed -i`/rename mengganti inode → bind mount putus dan
   stack yang jalan tetap membaca file lama. Gateway membaca .env yang
   sama sebagai satu-satunya sumber kebenaran.
4. **Database WAJIB MySQL/MariaDB**, dipakai bersama panel + gateway.
   SQLite tidak bisa: gateway mencari device di MySQL; bila tidak
   ketemu, pairing mati diam-diam ("database tidak dapat dibaca…
   penautan dibatalkan").
5. **`rootfs/etc/resolv.conf` harus tetap**
   `nameserver 127.0.0.2` + `options use-vc timeout:5 attempts:3`.
   JANGAN menyalin resolv.conf host ke rootfs — pernah membunuh
   cloudflared dan situs publik 502.
6. **Panel dijalankan `php -S` langsung** (cwd `/app/public`, router
   `server.php`), BUKAN `php artisan serve` — artisan serve menyaring
   env yang diteruskan ke anak `php -S`, sehingga variabel proxy hilang
   dan login Google rusak diam-diam (cURL error 35/6) padahal tes CLI
   lolos. Verifikasi env selalu lewat `/proc/<pid>/environ`, bukan CLI.

## 3. Tunnel (penyebab historis Error 530 / 1033)

Sandbox memblokir semua UDP dan DNS SRV SERVFAIL, jadi tunnel dirangkai
manual:

- **mini-dns.py** — DNS TCP di `127.0.0.2:53`: record SRV/A argotunnel
  dijawab lokal, sisanya via DoH. Query DoH memakai proxy **tanpa auth**
  secara eksplisit.
- **edge-forwarder.py** — listener `127.0.0.1:7844`, meneruskan ke edge
  Cloudflare lewat HTTP CONNECT ke egress proxy sandbox
  (`hatch-egress-proxy:3128`). Mencoba **CONNECT tanpa auth dulu**,
  auth env sebagai cadangan; semua hasil CONNECT dicatat dengan cap
  waktu.
- **cloudflared** di chroot dengan `--protocol http2`, tunnel
  DANWA, ingress → `http://localhost:8080`.

**Pelajaran termahal (insiden 530 berkala 2026-12-01→02):** kredensial
di env `https_proxy` sesi agen adalah **token runtime per-sesi yang
BEROTASI sendiri**. Proses berumur panjang yang memegang token lama
akhirnya kena **407 Proxy Authentication Required** di CONNECT baru —
situs publik 530 tiap ±20 menit padahal lokal sehat. Faktanya proxy
egress menerima CONNECT **tanpa auth** dari dalam sandbox, dan bentuk
tanpa kredensial (seperti di `/etc/profile.d/hatch-egress.sh`) adalah
yang tahan lama. Karena itu `start-danwa.sh` **membuang userinfo** dari
URL proxy saat menulis `rootfs/app/egress-proxy.env`, dan hanya
menulis ulang file itu bila `HTTPS_PROXY` pemanggil tidak kosong.
Fallback bila platform suatu hari mewajibkan token lagi: kode refresh
token 60 detik dari PR #4 (tersimpan di `refs/pull/4/head`).

Supervisi tunnel:

- Ketiga komponen jalan di bawah `tunnel-loop.sh` (restart 5 detik
  setelah mati). Log APPEND — jangan pernah truncate (pernah menghapus
  bukti insiden semalaman).
- `tunnel-watchdog.sh` mengecek metrik cloudflared
  `http://127.0.0.1:20241/metrics` tiap 60 detik: `ha_connections=0`
  dua kali berturut-turut → matikan cloudflared + forwarder agar loop
  menyalakannya bersih; juga memprobe CONNECT tanpa auth dan mencatat
  perubahan status.
- Hasil terbukti: komponen tunnel dibunuh manual → pulih penuh ±22
  detik; gangguan platform 2026-12-02 09:12 → seluruh stack pulih
  sendiri tanpa campur tangan dalam ±2 menit. Error 530 singkat
  (±20 detik) selama reconnect Cloudflare memang bawaan arsitektur.

**Jebakan pgrep:** guard di `start-danwa.sh` bisa mencocokkan command
line pemanggilnya sendiri bila perintah pemanggil memuat literal
'mini-dns.py'/'edge-forwarder.py' (termasuk di heredoc). Panggil script
dari command line yang bersih dari literal itu, atau nyalakan loop-nya
langsung.

## 4. Front Proxy (tanpanya QR tidak pernah muncul)

`rootfs/app/proxy.js` (Node, nol dependensi) memiliki port 8080:

- `/gerbang/socket.io*` → gateway `:13715` dengan prefix `/gerbang`
  **dibuang** (gateway mendengarkan di path baku `/socket.io`), HTTP +
  WebSocket upgrade.
- Semua selain itu → panel `:8081`.

Tanpa pembuangan prefix, `StartConnection` dari browser tidak pernah
sampai ke gateway dan QR tidak muncul — padahal
`POST /backend-generate-qr` terlihat bekerja.

`WA_SOCKET_SECRET` di `data/.env` mengaktifkan auth socket gateway;
panel menerbitkan token HMAC yang cocok lewat `/gerbang/token`
(auth.js ↔ GerbangTokenController). Secret backend antar-proses:
header `X-Gerbang-Secret` dari `WA_BACKEND_SECRET`.

## 5. Gateway WhatsApp / Baileys

Patch hidup HANYA di copy deploy `rootfs/app/gateway/server/whatsapp.js`
(kini sudah masuk repo ini):

1. **Proxy egress**: Baileys/Node mengabaikan env proxy secara bawaan.
   Pasang `HttpsProxyAgent` dari `https-proxy-agent` v5 sebagai
   **default import** (named import membuat loader ESM crash), lalu
   berikan sebagai `agent` + `fetchAgent` di connectionOptions.
   Gejala bila hilang: TLS ke WhatsApp mati `EPROTO "wrong version
   number"` (TLS langsung dicegat).
2. **Pin versi WA**: fallback `[2, 3000, 1056554060]` bila
   `fetchLatestBaileysVersion` gagal/mengembalikan versi bawaan yang
   lebih tua. Gejala versi kedaluwarsa: disconnect **405**. Segarkan
   pin dari `versions.json` wppconnect-team/wa-version. Gejala lain:
   **428** = connection replaced (dua socket balapan — jangan pernah
   menjalankan dua gateway untuk nomor yang sama).

PHP di chroot juga tidak punya egress langsung: HTTPS keluar butuh env
`HTTPS_PROXY` DAN CA bundle egress (`/run/hatch/egress-tls/ca-bundle.pem`
disalin ke rootfs) — drop-in php.ini
`rootfs/usr/local/etc/php/conf.d/99-egress-ca.ini` (curl.cainfo +
openssl.cafile) dan konfigurasi guzzle di services.php (proxy + verify).
Go (cloudflared) membaca `SSL_CERT_FILE` sendiri; Node/curl CLI membaca
env.

Fitur grup yang menempel di `gateway/server/controllers/incomingMessage.js`
(salinan persis ada di repo): penanda reply (→ `storage/reply-events.jsonl`),
penanda mention (→ `storage/mention-events.jsonl`), dan moderasi grup
(detektor `gateway/server/lib/moderasi.js`, log
`storage/moderation-log.jsonl`; hanya menghapus bila device admin grup).

## 6. Urutan Deploy dari Nol

1. Siapkan rootfs dari layer image `php:8.4-cli`; salin aplikasi ke
   `rootfs/app/` (panel di root, gateway di `rootfs/app/gateway/`).
2. Siapkan `data/`: `.env` (DB MySQL, `WA_SOCKET_SECRET`,
   `WA_BACKEND_SECRET`, Google OAuth, `MPWA_BASE_URL=http://127.0.0.1:13715`),
   `storage/`, `credentials/` (kosong = pairing baru), token tunnel.
3. Pastikan `rootfs/etc/resolv.conf` versi mini-dns (aturan emas 5) dan
   drop-in CA egress terpasang.
4. MariaDB di chroot: buat db `danwa`, jalankan migrasi Laravel.
5. DNS: zona Cloudflare aktif; tunnel DANWA dengan
   ingress → `http://localhost:8080`; subdomain CNAME ke tunnel.
6. Jalankan `start-danwa.sh` **dalam satu exec**. Entrypoint menyalakan:
   MariaDB → migrasi → gateway (`node server.js`, :13715) → queue:work
   → proxy (:8080) → panel `php -S` (:8081), semuanya di bawah
   service-loop; tunnel-loop + watchdog menyala dari script yang sama.
7. Pairing: buka panel, StartConnection, pindai QR dengan nomor
   WA-Asisten. Sesi tersimpan di `data/credentials/` — restart sesudah
   itu tersambung sendiri tanpa QR.
8. Webhook device di panel diarahkan ke
   `http://127.0.0.1:8080/api/webhook/wa` (URL lokal, BUKAN publik —
   webhook publik hilang-hilang lewat Cloudflare).

## 7. Verifikasi Sehat (cek cepat)

```bash
~/workspace/danwa-deploy/danwa-ctl.sh status          # 4 layanan hidup
curl -s -o /dev/null -w '%{http_code}' https://wa.domainanda.com/   # 200
curl -s http://127.0.0.1:20241/metrics | grep ha_connections   # >= 1 (ideal 2)
cat data/storage/wa-status/WA-Asisten.json            # state: connected
tail data/storage/logs/*.log                          # panel.log terpisah dari danwa.log
```

Hook `danwa-health` (runtime Muse) mengecek URL publik + handshake
socket.io publik tiap 60 detik dan memicu pemulihan otomatis
(`start-danwa.sh`) saat turun.

## 8. Sinkronisasi Kode

Sumber kebenaran sekarang adalah repo ini. Ubah kode di repo, lalu
terapkan ke VM dengan `deploy/muse/update.sh`. Jangan mengedit
`rootfs/app` langsung di VM, karena update berikutnya menimpanya.

## 9. Daftar Jebakan (ringkasan satu baris)

- Proses dari exec lain = namespace tanpa bind mount → Laravel 500.
- `pkill -f` layanan aplikasi = membunuh shell sendiri.
- `sed -i` pada `data/.env` = bind mount putus diam-diam.
- resolv.conf host di rootfs = tunnel mati, situs 502.
- Token proxy di env sesi = berotasi → 407 → 530 berkala; pakai no-auth.
- `artisan serve` = env proxy tersaring → login Google rusak.
- Lupa strip prefix `/gerbang` = QR tidak muncul.
- Baileys tanpa HttpsProxyAgent = EPROTO; pin versi basi = 405;
  dua gateway satu nomor = 428.
- Webhook device ke URL publik = rekaman grup hilang-hilang.
- Log di-truncate = bukti insiden hilang; semua log harus append.
