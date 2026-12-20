#!/usr/bin/env bash
# danwa-artisan.sh <argumen artisan...> — jalankan php artisan di dalam chroot
# dengan bind mount .env/storage/credentials di exec ini (aturan emas 1).
#   bash danwa-artisan.sh migrate:status
#   bash danwa-artisan.sh wa:user admin@domain.com --peran=pemilik
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"
. "$HERE/danwa-mount.sh"
danwa_mount
[ -f "$ROOT/app/egress-proxy.env" ] && EG="$(cat "$ROOT/app/egress-proxy.env")" || EG=""
args=""; for a in "$@"; do args+=" $(printf '%q' "$a")"; done
exec chroot "$ROOT" /usr/bin/env -i HOME=/root PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin \
  PHP_INI_DIR=/usr/local/etc/php /bin/bash -c "$EG
cd /app && php artisan$args"
