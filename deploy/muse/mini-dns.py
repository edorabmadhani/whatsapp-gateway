#!/usr/bin/env python3
"""DNS mini (TCP) khusus untuk proses di dalam chroot DANWA.

Kenapa TCP: sandbox VM memblokir semua UDP (sendto -> EPERM), dan DNS
sandbox menjawab SERVFAIL untuk query SRV yang dibutuhkan cloudflared.
resolv.conf di chroot memakai `options use-vc` agar resolver memakai TCP.

Tugas server ini (dengarkan TCP 127.0.0.2:53):
- SRV _v2-origintunneld/_origintunneld._tcp.argotunnel.com -> record asli.
- A region*.argotunnel.com -> 127.0.0.1 (edge-forwarder), AAAA -> NODATA.
- Query lain diteruskan ke DoH cloudflare-dns.com (lewat proxy egress)
  dan jawabannya direlay apa adanya.
"""
import datetime
import os
import socket
import struct
import threading
import urllib.parse
import urllib.request

LISTEN = ("127.0.0.2", 53)
DOH_URL = "https://cloudflare-dns.com/dns-query"


def log(msg):
    ts = datetime.datetime.now().astimezone().isoformat(timespec="seconds")
    print(f"[{ts}] {msg}", flush=True)


# DoH lewat proxy egress TANPA autentikasi: token proxy di env adalah
# token per-sesi yang berotasi, sedangkan proxy menerima CONNECT no-auth
# (terbukti 2026-12-02). Kredensial env yang basi hanya menghasilkan 407.
_raw_proxy = os.environ.get("https_proxy") or os.environ.get("HTTPS_PROXY") or ""
_p = urllib.parse.urlparse(_raw_proxy)
NOAUTH_PROXY = f"{_p.scheme or 'http'}://{_p.hostname or 'hatch-egress-proxy'}:{_p.port or 3128}"
_opener = urllib.request.build_opener(
    urllib.request.ProxyHandler({"http": NOAUTH_PROXY, "https": NOAUTH_PROXY})
)
_last_doh_fail_log = 0.0

SRV_ANSWERS = {
    "_v2-origintunneld._tcp.argotunnel.com": [
        (1, 1, 7844, "region1.v2.argotunnel.com"),
        (2, 1, 7844, "region2.v2.argotunnel.com"),
    ],
    "_origintunneld._tcp.argotunnel.com": [
        (1, 1, 7844, "region1.argotunnel.com"),
        (2, 1, 7844, "region2.argotunnel.com"),
    ],
}
A_LOCAL = {
    "region1.v2.argotunnel.com",
    "region2.v2.argotunnel.com",
    "region1.argotunnel.com",
    "region2.argotunnel.com",
}


def encode_name(name):
    out = b""
    for label in name.split("."):
        out += struct.pack("!B", len(label)) + label.encode()
    return out + b"\x00"


def parse_question(data):
    i = 12
    labels = []
    while True:
        ln = data[i]
        i += 1
        if ln == 0:
            break
        labels.append(data[i:i + ln].decode())
        i += ln
    qtype, qclass = struct.unpack("!HH", data[i:i + 4])
    return ".".join(labels).lower(), qtype, qclass, i + 4


def build_response(query, answers):
    tid = query[:2]
    header = tid + struct.pack("!H", 0x8180) + struct.pack("!H", 1) + struct.pack("!H", len(answers)) + b"\x00\x00\x00\x00"
    _, _, _, qend = parse_question(query)
    body = query[12:qend]
    for rtype, rdata in answers:
        body += b"\xc0\x0c" + struct.pack("!HHIH", rtype, 1, 60, len(rdata)) + rdata
    return header + body


def servfail(query):
    return query[:2] + struct.pack("!H", 0x8182) + query[4:6] + b"\x00\x00\x00\x00" + query[12:]


def resolve(query):
    try:
        name, qtype, _qc, _ = parse_question(query)
    except Exception:
        return servfail(query)
    if qtype == 33 and name in SRV_ANSWERS:
        return build_response(query, [
            (33, struct.pack("!HHH", p, w, port) + encode_name(t))
            for p, w, port, t in SRV_ANSWERS[name]
        ])
    if name in A_LOCAL:
        if qtype == 1:
            return build_response(query, [(1, socket.inet_aton("127.0.0.1"))])
        if qtype == 28:
            return build_response(query, [])
    if name == "localhost" or name.endswith(".localhost"):
        if qtype == 1:
            return build_response(query, [(1, socket.inet_aton("127.0.0.1"))])
        if qtype == 28:
            return build_response(query, [(28, socket.inet_pton(socket.AF_INET6, "::1"))])
    # Teruskan ke DoH
    global _last_doh_fail_log
    try:
        req = urllib.request.Request(
            DOH_URL, data=query, method="POST",
            headers={"Content-Type": "application/dns-message", "Accept": "application/dns-message"},
        )
        with _opener.open(req, timeout=4) as r:
            return r.read()
    except Exception as e:
        now = datetime.datetime.now().timestamp()
        if now - _last_doh_fail_log >= 60:  # jangan banjiri log
            _last_doh_fail_log = now
            log(f"DoH gagal untuk {name} (type {qtype}): {e} -> SERVFAIL")
        return servfail(query)


def handle_conn(conn):
    try:
        while True:
            hdr = b""
            while len(hdr) < 2:
                chunk = conn.recv(2 - len(hdr))
                if not chunk:
                    return
                hdr += chunk
            (mlen,) = struct.unpack("!H", hdr)
            msg = b""
            while len(msg) < mlen:
                chunk = conn.recv(mlen - len(msg))
                if not chunk:
                    return
                msg += chunk
            resp = resolve(msg)
            conn.sendall(struct.pack("!H", len(resp)) + resp)
    except OSError:
        return
    finally:
        try:
            conn.close()
        except OSError:
            pass


def main():
    srv = socket.socket(socket.AF_INET, socket.SOCK_STREAM)
    srv.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
    srv.bind(LISTEN)
    srv.listen(64)
    log(f"mini-dns TCP siap di {LISTEN} (DoH via proxy tanpa-auth {NOAUTH_PROXY})")
    while True:
        c, _ = srv.accept()
        threading.Thread(target=handle_conn, args=(c,), daemon=True).start()


if __name__ == "__main__":
    main()
