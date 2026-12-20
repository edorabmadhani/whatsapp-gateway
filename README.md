# whatsapp-gateway (DANWA)

Panel Laravel 12 + gateway WhatsApp multi-device (Baileys, Node 22) dalam satu repo.
Fitur: multi-nomor, inbox, kampanye terjadwal, moderasi grup (spam/judol/scam,
bank kata, auto-learning), asisten AI di grup, laporan terjadwal, API publik,
status WhatsApp per device, dan pemulihan otomatis setelah restart.

## Tampilan

| | |
|---|---|
| ![Login](docs/screenshots/01-login.png) | ![Dashboard](docs/screenshots/02-dashboard.png) |
| **Login** | **Dashboard** |
| ![Nomor WhatsApp](docs/screenshots/03-nomor.png) | ![Inbox](docs/screenshots/04-inbox.png) |
| **Nomor WhatsApp** (tambah nomor + scan QR) | **Inbox** |
| ![Grup](docs/screenshots/05-grup.png) | ![Moderasi](docs/screenshots/06-moderasi.png) |
| **Grup** | **Moderasi** (log, bank kata, auto-learning, stiker) |
| ![Asisten AI](docs/screenshots/07-asisten-ai.png) | ![Kampanye](docs/screenshots/08-kampanye.png) |
| **Asisten AI** | **Kampanye baru** |
| ![API & Integrasi](docs/screenshots/09-api-integrasi.png) | ![Kesehatan Sistem](docs/screenshots/10-kesehatan.png) |
| **API & Integrasi** | **Kesehatan Sistem** (status layanan, MariaDB, tunnel) |

Diambil dari instalasi baru hasil `deploy/vps/install.sh` (belum ada nomor tersambung).

## Deploy

| Target | Panduan | Satu perintah |
|---|---|---|
| VPS (Docker Compose) | [docs/DEPLOY-VPS.md](docs/DEPLOY-VPS.md) | `bash deploy/vps/install.sh --url https://wa.domain.com --caddy wa.domain.com --email admin@domain.com` |
| VM Muse (chroot) | [docs/DEPLOY-MUSE.md](docs/DEPLOY-MUSE.md) | `bash deploy/muse/install.sh --url https://wa.domain.com --tunnel-token eyJ... --email admin@domain.com` |

Kedua target memakai topologi proses yang sama:

```
:8080 proxy.cjs ─┬─ /gerbang/socket.io* ─> gateway Node :13715 (prefix /gerbang dibuang)
                 └─ selain itu ──────────> panel php -S :8081
queue:work · schedule:work · MariaDB (satu database untuk panel + gateway)
```

## Struktur

| Path | Isi |
|---|---|
| `app/ routes/ resources/ database/ config/` | panel Laravel (Inertia + React) |
| `gateway/` | gateway WhatsApp Node/Baileys (`gateway/server.js`) |
| `deploy/common/` | `proxy.cjs` dan `service-loop.sh` (penjaga proses), dipakai kedua target |
| `deploy/vps/` | entrypoint container, installer, update, backup |
| `deploy/muse/` | rootfs chroot, provision, start/ctl/update, tunnel (mini-dns, edge-forwarder, watchdog), hook kesehatan |
| `deploy/env.production.example` | template `.env` produksi (diisi installer) |
| `docs/MUSE-RUNBOOK-INSIDEN.md` | catatan insiden & jebakan dari deploy nyata di Muse |

## Konfigurasi penting (`.env`)

| Kunci | Fungsi |
|---|---|
| `DB_CONNECTION=mysql` | wajib MySQL/MariaDB: gateway membaca `wa_devices` dari database yang sama |
| `MPWA_WEBHOOK_SECRET` | rahasia webhook pesan masuk; kosong = pesan masuk dibuang |
| `WA_GERBANG_LANGSUNG=true` | panel bicara langsung ke gateway lokal |
| `WA_BACKEND_SECRET` / `WA_SOCKET_SECRET` | penjaga endpoint `/backend-*` dan handshake socket.io |
| `WA_WEBHOOK_BASE_URL` | basis URL webhook untuk gateway (baku `http://127.0.0.1:8080`) |
| `RUN_SCHEDULER` | `false` = jangan jalankan kampanye terjadwal |
| `WA_GRUP_KOMUNITAS`, `WA_GRUP_UTAMA`, ... | grup komunitas untuk moderasi, laporan, dan asisten AI (lihat `deploy/env.production.example`) |

Gateway membaca `.env` yang sama dengan Laravel (`gateway/server/lib/env.js`).

## Pengembangan lokal

```bash
composer install && npm ci && npm run build
cd gateway && npm ci && cd ..
cp .env.example .env && php artisan key:generate   # isi DB_* MySQL + variabel gerbang
php artisan migrate
php artisan serve & node gateway/server.js & php artisan queue:work
```

Rahasia (`.env`, `credentials/`, `data/`) tidak pernah masuk repo.

## Hak Cipta

Copyright (c) 2026 **Edo Rabmadhani**
Email: edo.rabmadhani@gmail.com · Telepon/WhatsApp: +6281333489098

Hak cipta dilindungi. Penggunaan, penyalinan, atau distribusi memerlukan izin tertulis. Lihat [LICENSE](LICENSE).
