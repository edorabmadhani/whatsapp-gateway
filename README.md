# whatsapp-gateway (DANWA)

A Laravel 12 admin panel and a multi-device WhatsApp gateway (Baileys, Node 22) in one repository.

Features:

- multiple WhatsApp numbers and a shared inbox
- scheduled campaigns
- group moderation: spam, gambling and scam filters, a word/domain bank, and auto-learning
- an AI assistant that answers in groups
- scheduled reports and a public API
- per-device WhatsApp connection status
- automatic recovery after a restart

The panel UI is in Indonesian.

## Screenshots

| | |
|---|---|
| ![Login](docs/screenshots/01-login.png) | ![Dashboard](docs/screenshots/02-dashboard.png) |
| **Login** | **Dashboard** |
| ![WhatsApp numbers](docs/screenshots/03-nomor.png) | ![Inbox](docs/screenshots/04-inbox.png) |
| **WhatsApp numbers** (add a number and scan the QR) | **Inbox** |
| ![Groups](docs/screenshots/05-grup.png) | ![Moderation](docs/screenshots/06-moderasi.png) |
| **Groups** | **Moderation** (log, word bank, auto-learning, stickers) |
| ![AI assistant](docs/screenshots/07-asisten-ai.png) | ![Campaigns](docs/screenshots/08-kampanye.png) |
| **AI assistant** | **New campaign** |
| ![API & integrations](docs/screenshots/09-api-integrasi.png) | ![System health](docs/screenshots/10-kesehatan.png) |
| **API & integrations** | **System health** (services, MariaDB, tunnel) |

The screenshots come from a fresh `deploy/vps/install.sh` install, with no number connected yet.

## Deployment

| Target | Guide (Indonesian) | One command |
|---|---|---|
| VPS (Docker Compose) | [docs/DEPLOY-VPS.md](docs/DEPLOY-VPS.md) | `bash deploy/vps/install.sh --url https://wa.domain.com --caddy wa.domain.com --email admin@domain.com` |
| Muse VM (chroot) | [docs/DEPLOY-MUSE.md](docs/DEPLOY-MUSE.md) | `bash deploy/muse/install.sh --url https://wa.domain.com --tunnel-token eyJ... --email admin@domain.com` |

Both targets run the same processes:

```
:8080 proxy.cjs ─┬─ /gerbang/socket.io* ─> Node gateway :13715 (/gerbang prefix stripped)
                 └─ everything else ─────> panel php -S :8081
queue:work · schedule:work · MariaDB (one database shared by panel and gateway)
```

## Repository layout

| Path | Contents |
|---|---|
| `app/ routes/ resources/ database/ config/` | Laravel panel (Inertia + React) |
| `gateway/` | Node/Baileys WhatsApp gateway (`gateway/server.js`) |
| `deploy/common/` | `proxy.cjs` and `service-loop.sh` (process supervisor), shared by both targets |
| `deploy/vps/` | container entrypoint, installer, update and backup scripts |
| `deploy/muse/` | chroot rootfs, provisioning, start/ctl/update scripts, tunnel (mini-dns, edge-forwarder, watchdog), health hook |
| `deploy/env.production.example` | production `.env` template, filled in by the installers |
| `docs/MUSE-RUNBOOK-INSIDEN.md` | incidents and pitfalls from real deployments on Muse |

## Key settings (`.env`)

| Key | Purpose |
|---|---|
| `DB_CONNECTION=mysql` | MySQL/MariaDB is required, because the gateway reads `wa_devices` from the same database |
| `MPWA_WEBHOOK_SECRET` | incoming-message webhook secret; if empty, incoming messages are dropped |
| `WA_GERBANG_LANGSUNG=true` | the panel talks directly to the local gateway |
| `WA_BACKEND_SECRET` / `WA_SOCKET_SECRET` | protect the `/backend-*` endpoints and the socket.io handshake |
| `WA_WEBHOOK_BASE_URL` | base URL the gateway uses to call the panel's webhook (default `http://127.0.0.1:8080`) |
| `RUN_SCHEDULER` | `false` disables scheduled campaigns |
| `WA_GRUP_KOMUNITAS`, `WA_GRUP_UTAMA`, ... | community groups for moderation, reports and the AI assistant (see `deploy/env.production.example`) |

The gateway reads the same `.env` file as Laravel (`gateway/server/lib/env.js`).

## Local development

```bash
composer install && npm ci && npm run build
cd gateway && npm ci && cd ..
cp .env.example .env && php artisan key:generate   # fill in the MySQL DB_* and gateway variables
php artisan migrate
php artisan serve & node gateway/server.js & php artisan queue:work
```

Secrets (`.env`, `credentials/`, `data/`) are never committed.

## License

[MIT](LICENSE) © 2026 Edo Rabmadhani

## Contact

**Edo Rabmadhani**
- Email: edo.rabmadhani@gmail.com
- Phone/WhatsApp: +6281333489098
