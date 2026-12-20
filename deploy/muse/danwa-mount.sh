#!/usr/bin/env bash
# danwa-mount.sh — di-source oleh start-danwa.sh, install.sh, update.sh, danwa-artisan.sh.
# Menyiapkan mount chroot + bind data persisten (idempotent).
#
# PENTING (aturan emas 1): bind mount hanya berlaku di mount namespace exec yang
# membuatnya. Setiap perintah yang butuh .env/storage/credentials di dalam
# chroot harus memanggil danwa_mount di exec yang sama.
DEPLOY="${DANWA_DEPLOY:-/home/hatch/workspace/danwa-deploy}"
ROOT="$DEPLOY/rootfs"
DATA="$DEPLOY/data"
EGRESS_CA=/run/hatch/egress-tls/ca-bundle.pem

danwa_mount() {
  mountpoint -q "$ROOT/proc" || mount -t proc proc "$ROOT/proc"
  mountpoint -q "$ROOT/sys"  || mount --bind /sys "$ROOT/sys"
  mkdir -p "$ROOT/dev/pts" "$ROOT/dev/shm"
  mountpoint -q "$ROOT/dev/pts" || mount -t devpts devpts "$ROOT/dev/pts" || true
  for d in null zero full random urandom tty ptmx; do
    [ -e "$ROOT/dev/$d" ] || touch "$ROOT/dev/$d"
    mountpoint -q "$ROOT/dev/$d" || mount --bind "/dev/$d" "$ROOT/dev/$d" || true
  done

  # hosts: proxy egress + region argotunnel (dijawab lokal, diteruskan edge-forwarder).
  grep -q 'hatch-egress-proxy' "$ROOT/etc/hosts" 2>/dev/null || printf '198.19.0.1 hatch-egress-proxy\nfd8b:4f84:7d32:99::1 hatch-egress-proxy\n' >> "$ROOT/etc/hosts"
  grep -q 'argotunnel' "$ROOT/etc/hosts" || printf '127.0.0.1 region1.v2.argotunnel.com region2.v2.argotunnel.com\n' >> "$ROOT/etc/hosts"
  # Aturan emas 5: resolv.conf chroot SELALU mini-dns TCP. Jangan salin milik host.
  printf 'nameserver 127.0.0.2\noptions use-vc timeout:5 attempts:3\n' > "$ROOT/etc/resolv.conf"
  # CA egress (proxy Muse mengintersep TLS). Bind /run/hatch ditolak kernel, jadi disalin.
  if [ -f "$EGRESS_CA" ]; then
    mkdir -p "$ROOT/run/hatch/egress-tls"
    cp -f "$EGRESS_CA" "$ROOT/run/hatch/egress-tls/ca-bundle.pem"
  fi

  # Data persisten -> /app
  mkdir -p "$DATA/storage" "$DATA/credentials" "$ROOT/app/credentials" "$ROOT/app/storage"
  [ -e "$ROOT/app/.env" ] || touch "$ROOT/app/.env"
  mountpoint -q "$ROOT/app/.env" || mount --bind "$DATA/.env" "$ROOT/app/.env"
  mountpoint -q "$ROOT/app/storage" || mount --bind "$DATA/storage" "$ROOT/app/storage"
  mountpoint -q "$ROOT/app/credentials" || mount --bind "$DATA/credentials" "$ROOT/app/credentials"
  mkdir -p "$ROOT/app/storage/app/public" "$ROOT/app/storage/framework/cache/data" \
           "$ROOT/app/storage/framework/sessions" "$ROOT/app/storage/framework/views" \
           "$ROOT/app/storage/logs" "$ROOT/run/danwa"
}

# Env untuk perintah di dalam chroot: proxy TANPA kredensial (token per-sesi
# berotasi -> 407), NO_PROXY agar 127.0.0.1 tidak lewat proxy, dan CA egress.
danwa_egress_env() {
  strip_auth() { printf '%s' "$1" | sed -E 's#(https?://)[^/@]+@#\1#'; }
  local p; p="$(strip_auth "${HTTPS_PROXY:-${https_proxy:-}}")"
  [ -n "$p" ] || return 0
  local np="localhost,127.0.0.1,::1,${NO_PROXY:-${no_proxy:-}}"
  printf 'export HTTPS_PROXY=%s\nexport HTTP_PROXY=%s\nexport https_proxy=%s\nexport http_proxy=%s\n' "$p" "$p" "$p" "$p"
  printf 'export ALL_PROXY=%s\nexport all_proxy=%s\n' "$p" "$p"
  printf 'export NO_PROXY=%s\nexport no_proxy=%s\n' "$np" "$np"
  if [ -f "$EGRESS_CA" ]; then
    for v in SSL_CERT_FILE CURL_CA_BUNDLE REQUESTS_CA_BUNDLE NODE_EXTRA_CA_CERTS GIT_SSL_CAINFO; do
      printf 'export %s=%s\n' "$v" "$EGRESS_CA"
    done
  fi
}
