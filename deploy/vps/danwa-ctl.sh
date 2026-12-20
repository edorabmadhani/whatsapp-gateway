#!/usr/bin/env bash
# danwa-ctl status|restart [layanan...]   (dijalankan DI DALAM container)
#   docker compose exec app danwa-ctl status
#   docker compose exec app danwa-ctl restart gateway
# Layanan: gateway queue scheduler proxy panel (default: semuanya).
# restart = hentikan proses anak; service-loop menyalakannya lagi dalam 5 detik.
# Hanya PID yang argv-nya sama persis dengan catatan loop yang disinyal.
RUNDIR=/run/danwa
ALL="gateway queue scheduler proxy panel"
ACTION="${1:-status}"; shift || true
NAMES="${*:-$ALL}"

child_pid() {
  local n="$1" pid
  pid="$(cat "$RUNDIR/$n.child.pid" 2>/dev/null)" || return 1
  [ -n "$pid" ] && [ -r "/proc/$pid/cmdline" ] || return 1
  [ "$(od -An -tx1 "/proc/$pid/cmdline")" = "$(od -An -tx1 "$RUNDIR/$n.cmd")" ] && echo "$pid"
}
loop_pid() {
  local pid; pid="$(cat "$RUNDIR/$1.pid" 2>/dev/null)" || return 1
  [ -n "$pid" ] && [ -d "/proc/$pid" ] && echo "$pid"
}

case "$ACTION" in
  status)
    for n in $NAMES; do
      lp="$(loop_pid "$n")"; cp="$(child_pid "$n")"
      if [ -n "$lp" ]; then echo "$n: loop $lp, proses ${cp:-(sedang restart)}"; else echo "$n: MATI"; fi
    done ;;
  restart)
    for n in $NAMES; do
      cp="$(child_pid "$n")"
      if [ -n "$cp" ]; then kill "$cp" && echo "$n: proses $cp dihentikan, loop menyalakan ulang dalam 5 detik"
      else echo "$n: tidak ada proses aktif"; fi
    done ;;
  *) echo "pakai: danwa-ctl status|restart [$ALL]" >&2; exit 2 ;;
esac
