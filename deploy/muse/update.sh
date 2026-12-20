#!/usr/bin/env bash
# update.sh — terapkan kode repo terbaru ke DANWA yang sedang berjalan di VM Muse.
# Jalankan dalam SATU exec setelah `git pull` di folder repo:
#   cd /home/hatch/workspace/whatsapp-gateway && git pull && bash deploy/muse/update.sh
# (atau: bash $DEPLOY/update.sh — repo dibaca dari $DEPLOY/REPO_PATH)
#
# Langkah: cadangkan kode lama -> sinkron kode -> composer/npm/build ->
# perbarui skrip runtime -> restart layanan aplikasi (migrate jalan di entrypoint).
# Sesi WhatsApp (data/credentials), .env, storage, database TIDAK disentuh.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
if [ -f "$HERE/../../artisan" ]; then REPO="$(cd "$HERE/../.." && pwd)"; else REPO="$(cat "$HERE/REPO_PATH")"; fi
. "$REPO/deploy/muse/danwa-mount.sh"
export DANWA_DEPLOY="$DEPLOY"
[ -x "$ROOT/usr/local/bin/php" ] || { echo "GAGAL: rootfs belum ada, jalankan install.sh dulu" >&2; exit 1; }

TS="$(date +%Y%m%d-%H%M%S)"
mkdir -p "$DEPLOY/backups"
echo "==> cadangkan kode lama ke $DEPLOY/backups/app-$TS.tar.gz"
tar czf "$DEPLOY/backups/app-$TS.tar.gz" -C "$ROOT" \
  --exclude='app/vendor' --exclude='app/node_modules' --exclude='app/gateway/node_modules' \
  --exclude='app/storage' --exclude='app/credentials' --exclude='app/.env' app
ls -1t "$DEPLOY"/backups/app-*.tar.gz | tail -n +6 | xargs -r rm -f

echo "==> sinkron kode"
bash "$REPO/deploy/muse/sync-code.sh" "$REPO" "$ROOT/app"

danwa_mount
EGRESS_ENV="$(danwa_egress_env)"
[ -n "$EGRESS_ENV" ] || EGRESS_ENV="$(cat "$ROOT/app/egress-proxy.env" 2>/dev/null || true)"
echo "==> composer + build aset + npm gateway"
chroot "$ROOT" /usr/bin/env -i HOME=/root PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin \
  PHP_INI_DIR=/usr/local/etc/php COMPOSER_ALLOW_SUPERUSER=1 /bin/bash -c "$EGRESS_ENV
set -e
cd /app
composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist
NODE_OPTIONS=--max-old-space-size=1536 npm ci --no-audit --no-fund
NODE_OPTIONS=--max-old-space-size=1536 npm run build
rm -rf node_modules
cd /app/gateway && npm ci --omit=dev --no-audit --no-fund"

echo "==> perbarui skrip runtime di $DEPLOY"
for f in start-danwa.sh danwa-mount.sh danwa-ctl.sh danwa-artisan.sh update.sh sync-code.sh entrypoint-chroot.sh \
         tunnel-loop.sh tunnel-watchdog.sh mini-dns.py edge-forwarder.py; do
  cp -f "$REPO/deploy/muse/$f" "$DEPLOY/$f"
done
cp -f "$REPO/deploy/common/service-loop.sh" "$DEPLOY/service-loop.sh"
cp -f "$REPO/deploy/common/proxy.cjs" "$DEPLOY/proxy.cjs"
chmod +x "$DEPLOY"/*.sh
printf '%s\n' "$REPO" > "$DEPLOY/REPO_PATH"

echo "==> restart layanan aplikasi (tunnel & MariaDB tidak disentuh)"
bash "$DEPLOY/danwa-ctl.sh" restart
for _ in $(seq 1 40); do
  curl -fsS -o /dev/null --noproxy '*' http://127.0.0.1:8080/up 2>/dev/null && { echo "OK: panel sehat"; exit 0; }
  sleep 3
done
echo "GAGAL: panel belum sehat. Kembalikan kode: tar xzf $DEPLOY/backups/app-$TS.tar.gz -C $ROOT lalu danwa-ctl.sh restart" >&2
exit 1
