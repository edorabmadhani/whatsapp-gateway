#!/usr/bin/env bash
# tunnel-watchdog.sh — pengawas kesehatan tunnel DANWA (host-side).
#
# Loop penjaga (tunnel-loop.sh) hanya menghidupkan proses yang MATI.
# Watchdog ini menutup celah berikutnya: proses yang HIDUP TAPI RUSAK
# (insiden 2026-12-02: token proxy basi -> CONNECT 407 -> tunnel putus
# padahal semua proses hidup dan start-danwa.sh tidak me-restart apa pun).
#
# Tiap 60 detik:
#  1. Baca metrik cloudflared (127.0.0.1:20241): cloudflared_tunnel_ha_connections.
#     0 koneksi pada 2 cek berurutan = tunnel mati walau proses hidup ->
#     matikan cloudflared + edge-forwarder; loop penjaga menyalakannya
#     lagi dalam 5 detik dengan keadaan bersih.
#  2. Uji CONNECT tanpa-auth ke proxy egress (region1:7844). Proxy
#     menerima no-auth; token per-sesi runtime berotasi dan TIDAK dipakai
#     lagi oleh komponen tunnel. Hasil uji dicatat hanya saat berubah.
# Semua catatan bertimestamp ke tunnel-watchdog.log (append).
DEPLOY="${DANWA_DEPLOY:-/home/hatch/workspace/danwa-deploy}"
LOG="$DEPLOY/tunnel-watchdog.log"
zero_count=0
prev_probe=""

ts() { date -Is; }
wlog() { echo "[$(ts)] $*" >> "$LOG"; }

# Rotasi log berumur panjang. tunnel-loop.sh hanya merotasi saat prosesnya
# restart, padahal cloudflared/forwarder/mini-dns/php -S bisa hidup berhari-hari
# sambil terus menulis. Semua penulis membuka log dengan >> (O_APPEND), jadi
# copytruncate aman: salin ke .1 lalu kosongkan; penulis lanjut dari awal.
rotate_log() {
  local f="$1"
  [ -f "$f" ] || return 0
  [ "$(stat -c%s "$f" 2>/dev/null || echo 0)" -gt 5242880 ] || return 0
  cp -f "$f" "$f.1" && : > "$f" && wlog "log dirotasi (copytruncate >5 MB): $f"
}

wlog "watchdog mulai (pid $$)"
while true; do
  ha="$(curl -s --max-time 5 http://127.0.0.1:20241/metrics 2>/dev/null | awk '/^cloudflared_tunnel_ha_connections /{print $2}')"
  if [ -z "$ha" ]; then
    if [ "$prev_probe" != "metrics-mati" ]; then
      wlog "metrik cloudflared tidak terbaca (cloudflared mati?) — loop penjaga yang menangani"
      prev_probe="metrics-mati"
    fi
    zero_count=0
  elif [ "$ha" = "0" ]; then
    zero_count=$((zero_count + 1))
    wlog "ha_connections=0 (cek ke-$zero_count)"
    if [ "$zero_count" -ge 2 ]; then
      wlog "TUNNEL MATI walau proses hidup — matikan cloudflared + edge-forwarder agar loop penjaga me-restart bersih"
      pkill -f "^/usr/local/bin/cloudflared tunnel --no-autoupdate --protocol http2 run " 2>/dev/null
      # Pola diangker di argv[0] python3: hanya proses forwarder-nya,
      # BUKAN bash tunnel-loop-nya (argv loop diawali bash), dan tidak
      # bergantung pada fuser yang mungkin tidak terpasang.
      pkill -f "^python3 $DEPLOY/edge-forwarder.py" 2>/dev/null
      zero_count=0
      sleep 20
    fi
  else
    if [ "$zero_count" -gt 0 ] || [ "$prev_probe" = "metrics-mati" ]; then
      wlog "ha_connections=$ha — tunnel pulih/sehat"
    fi
    zero_count=0
    prev_probe="ok"
  fi

  for f in mini-dns.log edge-forwarder.log cloudflared.log danwa.log tunnel-watchdog.log; do
    rotate_log "$DEPLOY/$f"
  done
  # Log layanan aplikasi (service-loop.sh, semuanya >> / O_APPEND).
  for f in gateway.log queue.log proxy.log panel.log mariadb.log; do
    rotate_log "$DEPLOY/data/storage/logs/$f"
  done

  # Uji jalur proxy tanpa-auth (dasar forwarder v2). Baca baris status saja.
  probe="$(python3 - <<'PY' 2>/dev/null
import socket
try:
    s = socket.create_connection(("hatch-egress-proxy", 3128), timeout=10)
    t = "region1.v2.argotunnel.com:7844"
    s.sendall(f"CONNECT {t} HTTP/1.1\r\nHost: {t}\r\n\r\n".encode())
    buf = b""
    while b"\r\n" not in buf:
        c = s.recv(1024)
        if not c:
            break
        buf += c
    print(buf.split(b"\r\n")[0].decode(errors="replace") if buf else "KOSONG")
    s.close()
except Exception as e:
    print(f"ERROR {e}")
PY
)"
  case "$probe" in
    *" 200"*) probe_state="ok" ;;
    *) probe_state="buruk" ;;
  esac
  if [ "$probe_state" != "${prev_probe_state:-}" ]; then
    wlog "uji CONNECT proxy tanpa-auth: $probe"
    prev_probe_state="$probe_state"
  fi

  sleep 60
done
