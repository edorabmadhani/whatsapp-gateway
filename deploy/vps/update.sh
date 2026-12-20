#!/usr/bin/env bash
# Perbarui DANWA di VPS ke commit terbaru: git pull, build ulang, restart.
# Migrasi database berjalan otomatis saat container app menyala.
#   bash deploy/vps/update.sh            # tarik branch saat ini dari origin
#   bash deploy/vps/update.sh --no-pull  # build ulang dari kode lokal saja
set -euo pipefail
cd "$(dirname "$0")/../.."
[ -f .env ] || { echo "GAGAL: .env tidak ada. Jalankan deploy/vps/install.sh dulu." >&2; exit 1; }

if [ "${1:-}" != "--no-pull" ]; then
  echo "==> git pull"
  git pull --ff-only
fi

PROFILES=()
grep -qE '^DOMAIN=.+' .env && PROFILES+=(--profile caddy)
grep -qE '^CLOUDFLARE_TUNNEL_TOKEN=.+' .env && PROFILES+=(--profile tunnel)

echo "==> cadangan cepat sebelum update"
if [ -n "$(docker compose ps --status running -q db 2>/dev/null)" ]; then
  bash deploy/vps/backup.sh
else
  echo "PERINGATAN: container db tidak berjalan, cadangan dilewati"
fi

echo "==> build + restart (sesi WhatsApp di data/credentials tetap)"
docker compose ${PROFILES[@]+"${PROFILES[@]}"} up -d --build

APP_PORT="$(grep -E '^APP_PORT=' .env | cut -d= -f2)"; APP_PORT="${APP_PORT:-8080}"
for _ in $(seq 1 100); do
  curl -fsS -o /dev/null "http://127.0.0.1:${APP_PORT}/up" 2>/dev/null && { echo "OK: panel sehat"; docker compose exec -T app danwa-ctl status; exit 0; }
  sleep 3
done
docker compose logs --tail 80 app
echo "GAGAL: panel belum sehat setelah update" >&2
exit 1
