#!/usr/bin/env bash
# Entrypoint container DANWA (deploy VPS / Docker Compose).
#
# Topologi di dalam container SAMA dengan yang terbukti hidup di VM Muse:
# semua proses aplikasi satu host, saling bicara lewat 127.0.0.1.
#   gateway   node gateway/server.js        127.0.0.1:13715
#   panel     php -S                        127.0.0.1:8081
#   proxy     node proxy.cjs                0.0.0.0:8080  (satu-satunya port keluar)
#   queue     php artisan queue:work
#   scheduler php artisan schedule:work     (kampanye + selaraskan status nomor)
# Tiap layanan dijaga service-loop.sh (restart 5 detik, kunci flock).
set -euo pipefail
cd /app

log() { echo "[$(date -Is)] [entrypoint] $*"; }

if [ ! -s /app/.env ]; then
  log "FATAL: /app/.env kosong/tidak ada. Jalankan deploy/vps/install.sh di host dulu."
  exit 1
fi

mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions \
         storage/framework/views storage/logs credentials bootstrap/cache /run/danwa

# Baca nilai .env lewat Dotenv milik Laravel (paham kutip & ${VAR}).
envget() {
  php -r 'require "vendor/autoload.php"; $e = Dotenv\Dotenv::createArrayBacked("/app")->load(); echo $e[$argv[1]] ?? "";' "$1"
}

if [ "$(envget DB_CONNECTION)" != "mysql" ] && [ "$(envget DB_CONNECTION)" != "mariadb" ]; then
  log "FATAL: DB_CONNECTION harus mysql/mariadb. Gateway membaca wa_devices dari database yang sama; SQLite tidak didukung."
  exit 1
fi

# Tunggu database (maks 180 detik).
DB_HOST="$(envget DB_HOST)"; DB_PORT="$(envget DB_PORT)"; DB_PORT="${DB_PORT:-3306}"
DB_USER="$(envget DB_USERNAME)"; DB_PASS="$(envget DB_PASSWORD)"
log "menunggu database $DB_HOST:$DB_PORT ..."
for i in $(seq 1 180); do
  if MYSQL_PWD="$DB_PASS" mariadb-admin --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" --skip-ssl ping >/dev/null 2>&1; then
    log "database menjawab"; break
  fi
  [ "$i" = 180 ] && { log "FATAL: database tidak menjawab setelah 180 detik"; exit 1; }
  sleep 1
done

if [ -z "$(envget APP_KEY)" ]; then
  log "APP_KEY kosong, membuat baru"
  php artisan key:generate --force
fi

php artisan config:clear >/dev/null 2>&1 || true
php artisan storage:link >/dev/null 2>&1 || true

if php artisan migrate --force; then
  log "migrate OK"
else
  log "PERINGATAN: migrate GAGAL (lihat output di atas), layanan tetap dimulai"
fi

L=/app/storage/logs
start_layanan() {
  local nama="$1"
  if flock -n "/run/danwa/$nama.lock" true; then
    log "$nama dinyalakan"
    bash /app/service-loop.sh "$@" &
  else
    log "$nama sudah berjalan, dilewati"
  fi
}

PORT_NODE="$(envget PORT_NODE)"; export PORT_NODE="${PORT_NODE:-13715}"
start_layanan gateway   "$L/gateway.log"   /app/gateway node server.js
start_layanan queue     "$L/queue.log"     /app php artisan queue:work --tries=3 --timeout=120
if [ "${RUN_SCHEDULER:-true}" = "true" ]; then
  start_layanan scheduler "$L/scheduler.log" /app php artisan schedule:work
fi
start_layanan proxy     "$L/proxy.log"     /app node /app/proxy.cjs
start_layanan panel     "$L/panel.log"     /app/public php -S 127.0.0.1:8081 /app/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php

log "semua layanan dinyalakan. Log: storage/logs/{gateway,queue,scheduler,proxy,panel}.log"

# Berhenti rapi saat `docker compose stop`: tiap loop menghentikan anaknya.
shutdown() {
  log "SIGTERM diterima, menghentikan layanan"
  for f in /run/danwa/*.pid; do
    [ -f "$f" ] || continue
    case "$f" in *.child.pid) continue ;; esac
    kill "$(cat "$f")" 2>/dev/null || true
  done
  wait || true
  exit 0
}
trap shutdown TERM INT

# Tampilkan log layanan ke `docker compose logs` juga.
touch "$L/gateway.log" "$L/queue.log" "$L/proxy.log" "$L/panel.log"
tail -n 0 -F "$L/gateway.log" "$L/queue.log" "$L/proxy.log" "$L/panel.log" &
wait
