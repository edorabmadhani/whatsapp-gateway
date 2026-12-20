#!/usr/bin/env bash
# Pantau kesehatan DANWA: panel publik, handshake gateway WhatsApp (lewat
# proxy /gerbang/socket.io), DAN status koneksi WhatsApp tiap device.
# Diam saat sehat; bangunkan agen saat turun.
#
# Tiga keadaan (disimpan di state file):
#   up   — semua sehat.
#   down — panel/tunnel/gateway mati. Agen menjalankan start-danwa.sh.
#          Wake pada transisi, lalu tiap 15 menit selama masih turun.
#   wa   — infrastruktur sehat, tapi ada device WhatsApp yang tidak
#          tersambung terlalu lama. Agen TIDAK merestart apa pun; cukup
#          lapor ke pemilik. Wake pada transisi, lalu tiap 6 jam.
#
# Status WA dibaca dari berkas JSON yang ditulis whatsapp.js ke
# storage/wa-status/ (di host: data/storage/wa-status/).
#
# Dipasang sebagai hook Muse (poll 60 detik). Butuh $HATCH_HOOK_RUNTIME dari
# runtime hook Muse. URL publik diambil dari APP_URL di data/.env, atau
# DANWA_PUBLIC_URL bila diset.
set -euo pipefail
source "$HATCH_HOOK_RUNTIME"

DEPLOY="${DANWA_DEPLOY:-/home/hatch/workspace/danwa-deploy}"
WA_STATUS_DIR="${DANWA_WA_STATUS_DIR:-$DEPLOY/data/storage/wa-status}"
PUBLIC_URL="${DANWA_PUBLIC_URL:-$(grep -E '^APP_URL=' "$DEPLOY/data/.env" 2>/dev/null | tail -1 | cut -d= -f2- | tr -d '"')}"
PUBLIC_URL="${PUBLIC_URL%/}"
STATE_DIR="$HOME/hooks/state"
STATE_FILE="$STATE_DIR/danwa-health.state"
mkdir -p "$STATE_DIR"

# Ambang (detik)
WA_MANUAL_GRACE=600      # qr / needs-manual dibiarkan 10 menit (pairing normal)
WA_STUCK_GRACE=1800      # reconnecting / slow-retry dibiarkan 30 menit
REPEAT_DOWN=900          # ulangi wake "down" tiap 15 menit
REPEAT_WA=21600          # ulangi wake "wa" tiap 6 jam

CODE="$(curl -s -o /dev/null -w '%{http_code}' --max-time 10 "$PUBLIC_URL/" || echo 000)"
GW="bad"
if [ "$CODE" = "200" ]; then
  BODY="$(curl -s --max-time 10 "$PUBLIC_URL/gerbang/socket.io/?EIO=4&transport=polling" || true)"
  case "$BODY" in
    *'"sid"'*) GW="ok" ;;
  esac
fi
NOW="$(date +%s)"

# Ringkas status WA. Keluaran satu baris: "<jumlah_bermasalah> <ringkasan>".
# Device tanpa berkas status (gateway lama / belum pernah connect) tidak
# dihitung — hook ini tidak boleh membunyikan alarm palsu.
WA_SUMMARY="0 -"
if [ -d "$WA_STATUS_DIR" ]; then
  WA_SUMMARY="$(python3 -I - "$WA_STATUS_DIR" "$NOW" "$WA_MANUAL_GRACE" "$WA_STUCK_GRACE" <<'PY' || echo "0 -"
import json, os, sys
from datetime import datetime

d, now, manual_grace, stuck_grace = sys.argv[1], int(sys.argv[2]), int(sys.argv[3]), int(sys.argv[4])
bad = []
for name in sorted(os.listdir(d)):
    if not name.endswith(".json"):
        continue
    try:
        with open(os.path.join(d, name)) as f:
            s = json.load(f)
        since = int(datetime.fromisoformat(s["since"].replace("Z", "+00:00")).timestamp())
    except Exception:
        continue
    state, age = s.get("state"), now - since
    if state in ("qr", "needs-manual") and age >= manual_grace:
        pass
    elif state in ("reconnecting", "slow-retry") and age >= stuck_grace:
        pass
    else:
        continue
    code = s.get("code")
    bad.append(f"{s.get('token', name[:-5])}={state}" + (f"/{code}" if code is not None else "")
               + f" {age // 60}m: {s.get('note', '')}")
print(len(bad), "; ".join(bad) if bad else "-")
PY
)"
fi
WA_BAD="${WA_SUMMARY%% *}"
WA_DETAIL="${WA_SUMMARY#* }"

if [ "$CODE" != "200" ] || [ "$GW" != "ok" ]; then
  STATUS="down"
elif [ "$WA_BAD" != "0" ]; then
  STATUS="wa"
else
  STATUS="up"
fi

LAST_STATE="up"
LAST_WAKE=0
if [ -f "$STATE_FILE" ]; then
  # format: state epoch_terakhir_wake
  read -r LAST_STATE LAST_WAKE < "$STATE_FILE" || true
fi
LAST_WAKE="${LAST_WAKE:-0}"

DATA="{\"http\":$CODE,\"gw\":\"$GW\",\"wa_bad\":$WA_BAD}"

if [ "$STATUS" = "up" ]; then
  if [ "${HATCH_HOOK_DRY_RUN:-0}" != "1" ]; then
    printf 'up %s\n' "$LAST_WAKE" > "$STATE_FILE"
  fi
  log "sehat" "$DATA"
  silent "DANWA sehat (panel HTTP 200, gateway ok, WhatsApp ok)" "$DATA"
  exit 0
fi

if [ "$STATUS" = "down" ]; then
  REPEAT=$REPEAT_DOWN
  FAIL="panel HTTP $CODE"
  if [ "$CODE" = "200" ]; then
    FAIL="gateway WhatsApp (handshake socket.io tidak memberi sid)"
  fi
  MSG="DANWA tidak sehat: $FAIL"
else
  REPEAT=$REPEAT_WA
  MSG="DANWA jalan, tapi WhatsApp belum tersambung: $WA_DETAIL. JANGAN jalankan start-danwa.sh atau restart gateway untuk ini; laporkan ke pemilik (qr/401 = scan QR ulang, 405 = perbarui versi WA, 440 = cek klien ganda, slow-retry = gateway masih mencoba sendiri)."
fi

SHOULD_WAKE=0
if [ "$LAST_STATE" != "$STATUS" ]; then
  SHOULD_WAKE=1
elif [ $((NOW - LAST_WAKE)) -ge "$REPEAT" ]; then
  SHOULD_WAKE=1
fi

if [ "${HATCH_HOOK_DRY_RUN:-0}" != "1" ]; then
  if [ "$SHOULD_WAKE" = "1" ]; then
    printf '%s %s\n' "$STATUS" "$NOW" > "$STATE_FILE"
  else
    printf '%s %s\n' "$STATUS" "$LAST_WAKE" > "$STATE_FILE"
  fi
fi

log "tidak sehat ($STATUS)" "{\"http\":$CODE,\"gw\":\"$GW\",\"wa_bad\":$WA_BAD,\"wake\":$SHOULD_WAKE}"
if [ "$SHOULD_WAKE" = "1" ]; then
  wake "$MSG" "$DATA"
else
  silent "$MSG (agen sudah dibangunkan baru-baru ini)" "$DATA"
fi
