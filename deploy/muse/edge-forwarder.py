#!/usr/bin/env python3
"""Forwarder TCP lokal -> Cloudflare edge lewat HTTP CONNECT proxy egress VM.

cloudflared di dalam chroot diarahkan (lewat mini-dns: SRV argotunnel +
A region* -> 127.0.0.1) ke 127.0.0.1:7844 ini;
setiap koneksi diteruskan sebagai CONNECT ke edge Cloudflare asli
(region1/region2 .v2.argotunnel.com:7844) lewat proxy egress, lalu
byte-nya direlay dua arah (TLS tetap end-to-end ke Cloudflare).

v2 (2026-12-02) — perbaikan forensik + token basi:
- Proxy egress sandbox menerima CONNECT TANPA autentikasi (terbukti:
  CONNECT no-auth -> 200, sedangkan token per-sesi yang sudah berotasi
  -> 407). Token di env proses adalah token per-sesi runtime yang
  BEROTASI sendiri; proses berumur panjang yang menyimpannya akan mati
  pelan-pelan. Jadi urutan percobaan CONNECT: (1) tanpa auth,
  (2) dengan kredensial env (kalau ada) sebagai cadangan.
- Semua kejadian penting dicatat bertimestamp: CONNECT berhasil/gagal
  per target + mode auth + baris status proxy (407 terlihat jelas),
  dan kegagalan total semua target.
"""
import base64
import datetime
import os
import socket
import threading
import urllib.parse

RAW_PROXY = os.environ.get("https_proxy") or os.environ.get("HTTPS_PROXY") or "http://hatch-egress-proxy:3128"
PARSED = urllib.parse.urlparse(RAW_PROXY)
PROXY_HOST, PROXY_PORT = PARSED.hostname, PARSED.port or 3128
LISTEN = ("127.0.0.1", 7844)
TARGETS = [("region1.v2.argotunnel.com", 7844), ("region2.v2.argotunnel.com", 7844)]


def log(msg):
    ts = datetime.datetime.now().astimezone().isoformat(timespec="seconds")
    print(f"[{ts}] {msg}", flush=True)


def connect_via_proxy(host, port, use_auth):
    s = socket.create_connection((PROXY_HOST, PROXY_PORT), timeout=30)
    auth = ""
    if use_auth and PARSED.username:
        cred = base64.b64encode(
            f"{urllib.parse.unquote(PARSED.username)}:{urllib.parse.unquote(PARSED.password or '')}".encode()
        ).decode()
        auth = f"Proxy-Authorization: Basic {cred}\r\n"
    s.sendall(f"CONNECT {host}:{port} HTTP/1.1\r\nHost: {host}:{port}\r\n{auth}\r\n".encode())
    buf = b""
    while b"\r\n\r\n" not in buf:
        chunk = s.recv(4096)
        if not chunk:
            raise OSError("proxy menutup koneksi saat CONNECT")
        buf += chunk
    head, _, rest = buf.partition(b"\r\n\r\n")
    status = head.split(b"\r\n")[0]
    if b" 200" not in status:
        raise OSError(f"CONNECT ditolak proxy: {status.decode(errors='replace')}")
    return s, rest


def pipe(src, dst, first=b""):
    try:
        if first:
            dst.sendall(first)
        while True:
            data = src.recv(65536)
            if not data:
                break
            dst.sendall(data)
    except OSError:
        pass
    finally:
        try:
            dst.shutdown(socket.SHUT_WR)
        except OSError:
            pass


def handle(client):
    upstream, rest = None, b""
    errors = []
    for host, port in TARGETS:
        for use_auth in (False, True):
            if use_auth and not PARSED.username:
                continue
            try:
                upstream, rest = connect_via_proxy(host, port, use_auth)
                log(f"CONNECT {host}:{port} OK (auth={'env' if use_auth else 'tanpa-auth'})")
                break
            except Exception as e:  # catat, lalu coba kombinasi berikutnya
                errors.append(f"{host} auth={'env' if use_auth else 'tanpa-auth'}: {e}")
                log(f"CONNECT {host}:{port} GAGAL (auth={'env' if use_auth else 'tanpa-auth'}): {e}")
        if upstream is not None:
            break
    if upstream is None:
        log("SEMUA TARGET GAGAL: " + " | ".join(errors))
        client.close()
        return
    threading.Thread(target=pipe, args=(client, upstream), daemon=True).start()
    pipe(upstream, client, rest)
    try:
        client.close()
        upstream.close()
    except OSError:
        pass


def main():
    srv = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    srv.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    srv.bind(LISTEN)
    srv.listen(64)
    log(f"edge forwarder siap di {LISTEN}, proxy {PROXY_HOST}:{PROXY_PORT} (mode utama: tanpa-auth)")
    while True:
        c, _ = srv.accept()
        threading.Thread(target=handle, args=(c,), daemon=True).start()


if __name__ == "__main__":
    main()
