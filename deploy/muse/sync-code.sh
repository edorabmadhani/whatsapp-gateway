#!/usr/bin/env bash
# sync-code.sh <repo> <rootfs/app> — salin kode repo ke rootfs/app.
# --delete hanya untuk berkas kode; jalur data/runtime DIKECUALIKAN sehingga
# tidak pernah dihapus (rsync tidak menghapus jalur yang di-exclude).
set -euo pipefail
SRC="${1:?repo}"; DST="${2:?tujuan}"
mkdir -p "$DST"
rsync -a --delete \
  --exclude='/.git/' --exclude='/data/' --exclude='/backups/' --exclude='/rootfs/' \
  --exclude='/.env' --exclude='/storage/' --exclude='/credentials/' \
  --exclude='/vendor/' --exclude='/node_modules/' --exclude='/gateway/node_modules/' \
  --exclude='/public/build/' --exclude='/public/hot' --exclude='/public/storage' \
  --exclude='/bootstrap/cache/*.php' --exclude='/database/database.sqlite' \
  --exclude='/entrypoint.sh' --exclude='/service-loop.sh' --exclude='/proxy.cjs' --exclude='/proxy.js' \
  --exclude='/egress-proxy.env' --exclude='/egress-proxy.env.tmp' \
  "$SRC/" "$DST/"
mkdir -p "$DST/storage" "$DST/credentials" "$DST/bootstrap/cache"
[ -e "$DST/.env" ] || touch "$DST/.env"
echo "[sync-code] $SRC -> $DST selesai"
