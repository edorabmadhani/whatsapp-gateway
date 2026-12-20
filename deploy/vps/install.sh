#!/usr/bin/env bash
# Pasang DANWA di VPS dengan Docker Compose. Jalankan dari akar repo:
#
#   bash deploy/vps/install.sh --url https://wa.domainanda.com --email admin@domainanda.com
#
# Opsi:
#   --url URL          URL publik panel (wajib saat pemasangan pertama)
#   --email EMAIL      buat akun pemilik dengan sandi acak (dicetak di akhir)
#   --caddy DOMAIN     HTTPS otomatis via Caddy di port 80/443 (DNS A record harus ke VPS)
#   --tunnel TOKEN     publikasikan via Cloudflare Tunnel (tanpa membuka port)
#
# Aman diulang: .env yang sudah ada TIDAK ditimpa, data di ./data tidak disentuh.
# Tidak memakai sudo. Jalankan sebagai root atau user anggota grup docker.
set -euo pipefail
cd "$(dirname "$0")/../.."
ROOT="$(pwd)"

URL=""; EMAIL=""; CADDY=""; TUNNEL=""
while [ $# -gt 0 ]; do
  case "$1" in
    --url) URL="${2:?}"; shift 2 ;;
    --email) EMAIL="${2:?}"; shift 2 ;;
    --caddy) CADDY="${2:?}"; shift 2 ;;
    --tunnel) TUNNEL="${2:?}"; shift 2 ;;
    -h|--help) sed -n '2,14p' "$0"; exit 0 ;;
    *) echo "opsi tidak dikenal: $1" >&2; exit 2 ;;
  esac
done

say() { printf '\n==> %s\n' "$*"; }
die() { printf '\nGAGAL: %s\n' "$*" >&2; exit 1; }

say "Memeriksa Docker"
command -v docker >/dev/null || die "Docker belum terpasang. Pasang Docker Engine + plugin compose dulu (lihat docs/DEPLOY-VPS.md langkah 1)."
docker compose version >/dev/null 2>&1 || die "Plugin 'docker compose' (v2) tidak ada."
docker info >/dev/null 2>&1 || die "Tidak bisa bicara ke daemon Docker. Login sebagai root, atau minta admin memasukkan user ini ke grup docker."
command -v openssl >/dev/null || die "openssl tidak ada."

rand() { openssl rand -hex "${1:-24}"; }

if [ -f .env ]; then
  say ".env sudah ada, dipakai apa adanya"
else
  [ -n "$URL" ] || die "--url wajib saat pemasangan pertama (mis. --url https://wa.domainanda.com)"
  case "$URL" in http://*|https://*) ;; *) die "--url harus diawali http:// atau https://" ;; esac
  say "Membuat .env dari deploy/env.production.example"
  APP_KEY="base64:$(openssl rand -base64 32)"
  sed -e "s#__APP_URL__#${URL%/}#" \
      -e "s#__APP_KEY__#${APP_KEY}#" \
      -e "s#__DB_HOST__#db#" \
      -e "s#__DB_PASSWORD__#$(rand)#" \
      -e "s#__DB_ROOT_PASSWORD__#$(rand)#" \
      -e "s#__MPWA_WEBHOOK_SECRET__#$(rand)#" \
      -e "s#__WA_BACKEND_SECRET__#$(rand 32)#" \
      -e "s#__WA_SOCKET_SECRET__#$(rand 32)#" \
      deploy/env.production.example > .env
  chmod 600 .env
fi

setenv() {  # setenv KUNCI NILAI  (tulis in-place: inode .env tetap, bind mount aman)
  local tmp; tmp="$(mktemp)"
  awk -v k="$1" -v v="$2" 'BEGIN{d=0} index($0, k"=")==1 {print k"="v; d=1; next} {print} END{if(!d) print k"="v}' .env > "$tmp"
  cat "$tmp" > .env && rm -f "$tmp"
}

PROFILES=()
if [ -n "$CADDY" ]; then setenv DOMAIN "$CADDY"; fi
if [ -n "$TUNNEL" ]; then setenv CLOUDFLARE_TUNNEL_TOKEN "$TUNNEL"; fi
grep -qE '^DOMAIN=.+' .env && PROFILES+=(--profile caddy)
grep -qE '^CLOUDFLARE_TUNNEL_TOKEN=.+' .env && PROFILES+=(--profile tunnel)

say "Menyiapkan folder data/"
mkdir -p data/mysql data/storage data/credentials data/caddy

say "Build image + menyalakan (pertama kali butuh 5-10 menit)"
docker compose ${PROFILES[@]+"${PROFILES[@]}"} up -d --build

APP_PORT="$(grep -E '^APP_PORT=' .env | cut -d= -f2)"; APP_PORT="${APP_PORT:-8080}"
say "Menunggu aplikasi sehat di http://127.0.0.1:${APP_PORT}/up (maks 5 menit)"
ok=""
for _ in $(seq 1 100); do
  if curl -fsS -o /dev/null "http://127.0.0.1:${APP_PORT}/up" 2>/dev/null; then ok=1; break; fi
  sleep 3
done
if [ -z "$ok" ]; then
  docker compose logs --tail 80 app || true
  die "aplikasi belum sehat. Lihat log di atas: docker compose logs -f app"
fi
echo "OK: panel menjawab"

if [ -n "$EMAIL" ]; then
  say "Membuat akun pemilik $EMAIL"
  SANDI="$(openssl rand -base64 18 | tr -d '/+=' | cut -c1-16)"
  if docker compose exec -T app php artisan wa:user "$EMAIL" --sandi="$SANDI" --peran=pemilik; then
    CETAK_SANDI="$SANDI"
  else
    echo "(akun tidak dibuat; mungkin email sudah terdaftar)"
  fi
fi

say "Status layanan"
docker compose exec -T app danwa-ctl status || true

APP_URL_NOW="$(grep -E '^APP_URL=' .env | cut -d= -f2-)"
cat <<EOF

=====================================================================
DANWA terpasang di $ROOT
  URL panel     : $APP_URL_NOW
  Lokal         : http://127.0.0.1:${APP_PORT}
${CETAK_SANDI:+  Akun pemilik  : $EMAIL / ${CETAK_SANDI}   (segera ganti setelah login)}
Langkah berikut:
  1. Pastikan URL publik mengarah ke aplikasi (Caddy/Nginx/Tunnel, lihat docs/DEPLOY-VPS.md).
  2. Login, buka menu Nomor, tambah nomor, pindai QR dari WhatsApp > Perangkat tertaut.
  3. Cadangkan rutin: bash deploy/vps/backup.sh
=====================================================================
EOF
