#!/usr/bin/env bash
# Entrypoint DANWA di dalam chroot rootfs (dipanggil start-danwa.sh).
set -e
export PHP_INI_DIR=/usr/local/etc/php
# Env proxy egress TIDAK selalu ikut ke proses web (artisan serve menyaring
# env untuk child-nya), jadi start-danwa.sh menuliskannya ke file ini dan
# entrypoint membacanya eksplisit agar panel/gateway/queue semuanya dapat.
[ -f /app/egress-proxy.env ] && . /app/egress-proxy.env
cd /app

if ! grep -q '^APP_KEY=base64:' .env; then
  php artisan key:generate --force
fi

# MariaDB lokal — panel & gerbang berbagi SATU database (desain asli DANWA:
# gerbang membaca wa_devices dari DB yang sama). Wajib hidup sebelum migrate.
# Tunggu sampai 120 detik: setelah restart mendadak, recovery InnoDB bisa
# lebih lama dari 30 detik (issue pemulihan otomatis #1). Kalau tetap tidak menjawab,
# berhenti dengan jelas daripada menyalakan layanan melawan DB mati.
mkdir -p /app/storage/logs /var/run/mysqld
chown mysql:mysql /var/run/mysqld || true
if ! mysqladmin --socket=/var/run/mysqld/mysqld.sock ping >/dev/null 2>&1; then
  mariadbd --user=mysql --bind-address=127.0.0.1 --port=3306 >> /app/storage/logs/mariadb.log 2>&1 &
  for i in $(seq 1 120); do
    mysqladmin --socket=/var/run/mysqld/mysqld.sock ping >/dev/null 2>&1 && break
    sleep 1
  done
fi
if ! mysqladmin --socket=/var/run/mysqld/mysqld.sock ping >/dev/null 2>&1; then
  echo "[entrypoint] FATAL: MariaDB tidak menjawab ping setelah 120 detik — layanan tidak dimulai"
  exit 1
fi

# Hasil migrate TIDAK lagi ditelan diam-diam: kegagalannya tercatat di log.
if php artisan migrate --force; then
  echo "[entrypoint] migrate OK"
else
  echo "[entrypoint] PERINGATAN: migrate GAGAL (lihat output di atas) — layanan tetap dimulai"
fi
php artisan config:clear || true
php artisan storage:link >/dev/null 2>&1 || true

mkdir -p /app/storage/logs /app/credentials

# Layanan aplikasi berjalan di bawah service-loop.sh (restart 5 detik).
# Penjaga duplikat = kunci flock per layanan di /run/danwa, BUKAN
# `pgrep -f`: pola teks pernah salah membaca "proxy sudah berjalan"
# padahal mati, karena /proc host terlihat dari chroot dan teks perintah
# yang sama muncul di shell agen (insiden 2026-12-03, Error 1033).
# Pemanggilan ulang entrypoint aman: loop kedua langsung keluar.
mkdir -p /run/danwa
start_layanan() {
  local nama="$1"
  if flock -n "/run/danwa/$nama.lock" true; then
    echo "[entrypoint] $nama dinyalakan"
    setsid bash /app/service-loop.sh "$@" >/dev/null 2>&1 < /dev/null &
  else
    echo "[entrypoint] $nama sudah berjalan — dilewati"
  fi
}

# Gateway WhatsApp (Node/Baileys) — bind 127.0.0.1:13715 sesuai .env.
start_layanan gateway /app/storage/logs/gateway.log /app/gateway node server.js
# Queue worker (database queue).
start_layanan queue /app/storage/logs/queue.log /app php artisan queue:work --tries=3 --timeout=120
# Scheduler Laravel: kampanye:jalankan + nomor:selaraskan tiap menit.
# Matikan dengan RUN_SCHEDULER=false di data/.env (in-place), lalu danwa-ctl.sh restart.
RUN_SCHEDULER="${RUN_SCHEDULER:-$(grep -E '^RUN_SCHEDULER=' /app/.env 2>/dev/null | tail -1 | cut -d= -f2 | tr -d '"')}"
if [ "${RUN_SCHEDULER:-true}" = "true" ]; then
  start_layanan scheduler /app/storage/logs/scheduler.log /app php artisan schedule:work
fi
# Proxy depan (pengganti nginx): :8080 publik — /gerbang/socket.io diteruskan
# ke gerbang Node, sisanya ke panel PHP di :8081.
start_layanan proxy /app/storage/logs/proxy.log /app node /app/proxy.cjs
# Panel web — php -S langsung, BUKAN artisan serve: artisan serve menyaring
# env untuk proses server-nya (proxy egress hilang di child), sedangkan
# php -S mewarisi env entrypoint apa adanya. Sekarang ikut dijaga loop.
start_layanan panel /app/storage/logs/panel.log /app/public php -S 0.0.0.0:8081 /app/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php

echo "[entrypoint] selesai"
