#!/usr/bin/env bash
# Nyalakan DANWA di VM Muse: siapkan mount chroot + bind data persisten, lalu
# jalankan entrypoint. Idempotent: layanan yang sudah hidup dilewati.
# Aturan emas 1: panggil dalam SATU exec (lihat docs/DEPLOY-MUSE.md).
set -e
HERE="$(cd "$(dirname "$0")" && pwd)"
. "$HERE/danwa-mount.sh"
danwa_mount

cp -f "$DEPLOY/entrypoint-chroot.sh" "$ROOT/app/entrypoint.sh"
cp -f "$DEPLOY/service-loop.sh" "$ROOT/app/service-loop.sh"
cp -f "$DEPLOY/proxy.cjs" "$ROOT/app/proxy.cjs"
chmod +x "$ROOT/app/entrypoint.sh" "$ROOT/app/service-loop.sh" "$DEPLOY/danwa-ctl.sh"

# Tulis env proxy egress saat ini ke file di dalam rootfs (dibaca entrypoint).
# JANGAN pernah menimpa dengan file kosong: pemanggil tanpa env proxy
# (cron/hook dengan env minimal) tidak boleh mematikan egress seluruh
# tumpukan — nilai terakhir yang valid dipertahankan (issue pemulihan otomatis #1).
# Kredensial di URL proxy adalah token PER-SESI yang berotasi (terbukti
# 2026-12-02: token basi -> CONNECT 407 -> tunnel putus berkala); proxy
# egress menerima CONNECT tanpa auth, jadi kredensial SELALU dibuang.
if [ -n "${HTTPS_PROXY:-${https_proxy:-}}" ]; then
  danwa_egress_env > "$ROOT/app/egress-proxy.env.tmp" && mv "$ROOT/app/egress-proxy.env.tmp" "$ROOT/app/egress-proxy.env"
else
  echo "[start-danwa] env proxy pemanggil kosong — egress-proxy.env terakhir dipertahankan"
fi

# Infrastruktur tunnel (idempotent): mini-dns TCP + edge forwarder + cloudflared.
# Sandbox memblokir UDP total dan DNS-nya SERVFAIL untuk SRV, jadi:
# mini-dns menjawab SRV argotunnel + A region* -> 127.0.0.1, sisanya via DoH;
# edge-forwarder menerima TCP 127.0.0.1:7844 dan meneruskannya lewat
# HTTP CONNECT proxy egress ke edge Cloudflare asli (TLS tetap end-to-end).
# Ketiganya jalan di bawah tunnel-loop.sh (restart 5 detik), log APPEND.
# mini-dns SELALU dinyalakan: resolv.conf chroot menunjuk ke 127.0.0.2.
chmod +x "$DEPLOY/tunnel-loop.sh" "$DEPLOY/tunnel-watchdog.sh"
# Pola pgrep DIANGKER di argv[0] dengan path DEPLOY persis: pgrep -f polos
# pernah cocok dengan teks perintah pemanggil sendiri (insiden 2026-12-02).
pgrep -f "^bash $DEPLOY/tunnel-loop.sh mini-dns" >/dev/null || pgrep -f "^python3 $DEPLOY/mini-dns.py" >/dev/null || (setsid nohup bash "$DEPLOY/tunnel-loop.sh" mini-dns "$DEPLOY/mini-dns.log" python3 "$DEPLOY/mini-dns.py" >/dev/null 2>&1 &)
if [ -s "$DATA/cloudflared-token.txt" ]; then
  pgrep -f "^bash $DEPLOY/tunnel-loop.sh edge-forwarder" >/dev/null || pgrep -f "^python3 $DEPLOY/edge-forwarder.py" >/dev/null || (setsid nohup bash "$DEPLOY/tunnel-loop.sh" edge-forwarder "$DEPLOY/edge-forwarder.log" python3 "$DEPLOY/edge-forwarder.py" >/dev/null 2>&1 &)
  cp -f "$DEPLOY/cloudflared" "$ROOT/usr/local/bin/cloudflared"
  cp -f "$DATA/cloudflared-token.txt" "$ROOT/etc/cloudflared-token" && chmod 600 "$ROOT/etc/cloudflared-token"
  pgrep -f "^bash $DEPLOY/tunnel-loop.sh cloudflared" >/dev/null || pgrep -f "^/usr/local/bin/cloudflared tunnel --no-autoupdate --protocol http2 run " >/dev/null || (setsid nohup bash "$DEPLOY/tunnel-loop.sh" cloudflared "$DEPLOY/cloudflared.log" chroot "$ROOT" /bin/bash -c 'exec /usr/local/bin/cloudflared tunnel --no-autoupdate --protocol http2 run --token "$(cat /etc/cloudflared-token)"' >/dev/null 2>&1 &)
  # Pengawas tunnel: tangkap "proses hidup tapi tunnel mati" (ha_connections=0).
  pgrep -f "^bash $DEPLOY/tunnel-watchdog.sh" >/dev/null || (DANWA_DEPLOY="$DEPLOY" setsid nohup bash "$DEPLOY/tunnel-watchdog.sh" >/dev/null 2>&1 &)
else
  echo "[start-danwa] $DATA/cloudflared-token.txt tidak ada — tunnel tidak dinyalakan (panel hanya lokal :8080)"
fi

# Rotasi kasar danwa.log bila > 5 MB (copytruncate: penulis memegang fd O_APPEND).
if [ -f "$DEPLOY/danwa.log" ] && [ "$(stat -c%s "$DEPLOY/danwa.log" 2>/dev/null || echo 0)" -gt 5242880 ]; then
  cp -f "$DEPLOY/danwa.log" "$DEPLOY/danwa.log.1" && : > "$DEPLOY/danwa.log"
fi

# Jalankan entrypoint di dalam chroot (lepas dari sesi ini).
setsid nohup chroot "$ROOT" /bin/bash /app/entrypoint.sh >> "$DEPLOY/danwa.log" 2>&1 &
echo "DANWA-STARTED pid $!"
echo "STACK-STARTED"
