#!/usr/bin/env bash
# Pasang DANWA di VM Muse dari nol (chroot, tanpa Docker). Jalankan dari akar repo,
# sebagai root, dalam SATU exec:
#
#   bash deploy/muse/install.sh --url https://wa.domainanda.com \
#        --tunnel-token "eyJh..." --email admin@domainanda.com
#
# Opsi:
#   --url URL            URL publik panel (wajib saat pemasangan pertama)
#   --tunnel-token TOK   token Cloudflare Tunnel (ingress -> http://localhost:8080)
#   --email EMAIL        buat akun pemilik dengan sandi acak (dicetak di akhir)
#   --deploy DIR         folder deploy (baku /home/hatch/workspace/danwa-deploy)
#
# Aman diulang: rootfs/provision/.env/database yang sudah ada dilewati.
set -euo pipefail
REPO="$(cd "$(dirname "$0")/../.." && pwd)"

URL=""; TOKEN=""; EMAIL=""
while [ $# -gt 0 ]; do
  case "$1" in
    --url) URL="${2:?}"; shift 2 ;;
    --tunnel-token) TOKEN="${2:?}"; shift 2 ;;
    --email) EMAIL="${2:?}"; shift 2 ;;
    --deploy) export DANWA_DEPLOY="${2:?}"; shift 2 ;;
    -h|--help) sed -n '2,15p' "$0"; exit 0 ;;
    *) echo "opsi tidak dikenal: $1" >&2; exit 2 ;;
  esac
done

. "$REPO/deploy/muse/danwa-mount.sh"
export DANWA_DEPLOY="$DEPLOY"
say() { printf '\n==> %s\n' "$*"; }
die() { printf '\nGAGAL: %s\n' "$*" >&2; exit 1; }

[ "$(id -u)" = 0 ] || die "harus root (VM Muse menjalankan shell agen sebagai root)."
for c in python3 curl rsync flock setsid mountpoint chroot openssl; do
  command -v "$c" >/dev/null || die "perintah '$c' tidak ada di VM."
done
mkdir -p "$DEPLOY" "$DATA"

# 1. rootfs php:8.4-cli (Debian bookworm) ---------------------------------
if [ -x "$ROOT/usr/local/bin/php" ]; then
  say "rootfs sudah ada: $ROOT"
else
  say "Mengunduh rootfs php:8.4-cli-bookworm ke $ROOT"
  python3 -u "$REPO/deploy/muse/fetch-rootfs.py" library/php 8.4-cli-bookworm "$ROOT"
fi

# 2. .env + data/ --------------------------------------------------------
rand() { openssl rand -hex "${1:-24}"; }
if [ -s "$DATA/.env" ]; then
  say "data/.env sudah ada, dipakai apa adanya"
else
  [ -n "$URL" ] || die "--url wajib saat pemasangan pertama"
  say "Membuat data/.env"
  sed -e "s#__APP_URL__#${URL%/}#" \
      -e "s#__APP_KEY__#base64:$(openssl rand -base64 32)#" \
      -e "s#__DB_HOST__#127.0.0.1#" \
      -e "s#__DB_PASSWORD__#$(rand)#" \
      -e "s#__DB_ROOT_PASSWORD__#$(rand)#" \
      -e "s#__MPWA_WEBHOOK_SECRET__#$(rand)#" \
      -e "s#__WA_BACKEND_SECRET__#$(rand 32)#" \
      -e "s#__WA_SOCKET_SECRET__#$(rand 32)#" \
      "$REPO/deploy/env.production.example" > "$DATA/.env"
  chmod 600 "$DATA/.env"
fi
if [ -n "$TOKEN" ]; then
  printf '%s' "$TOKEN" > "$DATA/cloudflared-token.txt"; chmod 600 "$DATA/cloudflared-token.txt"
fi
mkdir -p "$DATA/storage" "$DATA/credentials"
# Kerangka storage dari repo (tanpa menimpa isi yang sudah ada).
rsync -a --ignore-existing "$REPO/storage/" "$DATA/storage/"

# 3. Kode aplikasi -> rootfs/app ---------------------------------------
say "Menyalin kode aplikasi ke $ROOT/app"
mkdir -p "$ROOT/app"
bash "$REPO/deploy/muse/sync-code.sh" "$REPO" "$ROOT/app"

# 4. Mount + env egress (exec ini) -------------------------------------
danwa_mount
EGRESS_ENV="$(danwa_egress_env)"
in_chroot() {  # in_chroot "perintah"   (env egress + PATH lengkap)
  chroot "$ROOT" /usr/bin/env -i HOME=/root PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin \
    TERM=dumb PHP_INI_DIR=/usr/local/etc/php COMPOSER_ALLOW_SUPERUSER=1 \
    /bin/bash -c "$EGRESS_ENV
$1"
}

# 5. Provision paket ---------------------------------------------------
say "Provision chroot (paket, ekstensi PHP, MariaDB, Node, Composer) — 5-15 menit pertama kali"
cp -f "$REPO/deploy/muse/provision-chroot.sh" "$ROOT/tmp/provision-chroot.sh"
in_chroot "bash /tmp/provision-chroot.sh"

# 6. Dependensi + aset -------------------------------------------------
say "composer install + build aset + npm gateway"
in_chroot "set -e
cd /app
composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist
NODE_OPTIONS=--max-old-space-size=1536 npm ci --no-audit --no-fund
NODE_OPTIONS=--max-old-space-size=1536 npm run build
rm -rf node_modules
cd /app/gateway && npm ci --omit=dev --no-audit --no-fund"

# 7. Database MariaDB (di rootfs/var/lib/mysql) -------------------------
envget() { in_chroot "cd /app && php -r 'require \"vendor/autoload.php\"; \$e = Dotenv\\Dotenv::createArrayBacked(\"/app\")->load(); echo \$e[\"$1\"] ?? \"\";'"; }
DB_NAME="$(envget DB_DATABASE)"; DB_USER="$(envget DB_USERNAME)"; DB_PASS="$(envget DB_PASSWORD)"
say "Menyiapkan database '$DB_NAME'"
in_chroot "set -e
mkdir -p /var/run/mysqld /app/storage/logs && chown mysql:mysql /var/run/mysqld
[ -d /var/lib/mysql/mysql ] || mariadb-install-db --user=mysql --datadir=/var/lib/mysql >/dev/null
started=''
if ! mysqladmin --socket=/var/run/mysqld/mysqld.sock ping >/dev/null 2>&1; then
  mariadbd --user=mysql --bind-address=127.0.0.1 --port=3306 >> /app/storage/logs/mariadb.log 2>&1 &
  started=1
  for i in \$(seq 1 120); do mysqladmin --socket=/var/run/mysqld/mysqld.sock ping >/dev/null 2>&1 && break; sleep 1; done
fi
mariadb --socket=/var/run/mysqld/mysqld.sock -uroot <<SQL
CREATE DATABASE IF NOT EXISTS \\\`$DB_NAME\\\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$DB_PASS';
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
ALTER USER '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$DB_PASS';
ALTER USER '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON \\\`$DB_NAME\\\`.* TO '$DB_USER'@'127.0.0.1';
GRANT ALL PRIVILEGES ON \\\`$DB_NAME\\\`.* TO '$DB_USER'@'localhost';
FLUSH PRIVILEGES;
SQL
echo 'database siap'"

# 8. Skrip runtime + cloudflared -> $DEPLOY -----------------------------
say "Memasang skrip runtime ke $DEPLOY"
for f in start-danwa.sh danwa-mount.sh danwa-ctl.sh danwa-artisan.sh update.sh sync-code.sh entrypoint-chroot.sh \
         tunnel-loop.sh tunnel-watchdog.sh mini-dns.py edge-forwarder.py; do
  cp -f "$REPO/deploy/muse/$f" "$DEPLOY/$f"
done
cp -f "$REPO/deploy/common/service-loop.sh" "$DEPLOY/service-loop.sh"
cp -f "$REPO/deploy/common/proxy.cjs" "$DEPLOY/proxy.cjs"
cp -f "$REPO/deploy/muse/danwa-health.sh" "$DEPLOY/danwa-health.sh"
chmod +x "$DEPLOY"/*.sh
printf '%s\n' "$REPO" > "$DEPLOY/REPO_PATH"
if [ ! -x "$DEPLOY/cloudflared" ]; then
  say "Mengunduh cloudflared"
  CF_ARCH="$(uname -m | sed 's/x86_64/amd64/;s/aarch64/arm64/')"
  curl -fsSL "https://github.com/cloudflare/cloudflared/releases/latest/download/cloudflared-linux-${CF_ARCH}" -o "$DEPLOY/cloudflared"
  chmod +x "$DEPLOY/cloudflared"
fi

# 9. Nyalakan (exec yang sama: bind mount ikut) -------------------------
say "Menyalakan stack"
bash "$DEPLOY/start-danwa.sh"
ok=""
for _ in $(seq 1 60); do
  curl -fsS -o /dev/null --noproxy '*' http://127.0.0.1:8080/up 2>/dev/null && { ok=1; break; }
  sleep 3
done
[ -n "$ok" ] || { tail -n 60 "$DEPLOY/danwa.log"; die "panel belum menjawab di 127.0.0.1:8080. Log: $DEPLOY/danwa.log dan $DATA/storage/logs/"; }
echo "OK: panel menjawab di 127.0.0.1:8080"

if [ -n "$EMAIL" ]; then
  say "Membuat akun pemilik $EMAIL"
  SANDI="$(openssl rand -base64 18 | tr -d '/+=' | cut -c1-16)"
  in_chroot "cd /app && php artisan wa:user '$EMAIL' --sandi='$SANDI' --peran=pemilik" && CETAK_SANDI="$SANDI" || echo "(akun tidak dibuat; mungkin email sudah ada)"
fi

bash "$DEPLOY/danwa-ctl.sh" status || true
cat <<EOF

=====================================================================
DANWA terpasang di VM Muse
  Folder deploy : $DEPLOY
  URL panel     : $(grep -E '^APP_URL=' "$DATA/.env" | cut -d= -f2-)
${CETAK_SANDI:+  Akun pemilik  : $EMAIL / ${CETAK_SANDI}   (segera ganti setelah login)}
Operasi:
  Nyalakan/pulihkan : bash $DEPLOY/start-danwa.sh
  Status/restart    : bash $DEPLOY/danwa-ctl.sh status|restart [gateway queue scheduler proxy panel]
  Artisan           : bash $DEPLOY/danwa-artisan.sh <perintah>
  Update kode       : cd $REPO && git pull && bash $DEPLOY/update.sh
=====================================================================
EOF
