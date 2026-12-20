#!/usr/bin/env python3
"""Unduh image Docker Hub dan bongkar jadi rootfs untuk chroot (tanpa Docker).

VM Muse tidak bisa menjalankan Docker/podman, tapi bisa chroot. Script ini
mengambil manifest + layer lewat Registry HTTP API (curl-nya Python, ikut env
HTTPS_PROXY + SSL_CERT_FILE milik VM), lalu menerapkan layer berurutan,
termasuk whiteout OCI (.wh.<nama> dan .wh..wh..opq).

Pemakaian:
  python3 fetch-rootfs.py library/php 8.4-cli-bookworm /home/hatch/workspace/danwa-deploy/rootfs
"""
import io
import json
import os
import shutil
import ssl
import sys
import tarfile
import urllib.request

ACCEPT = ", ".join([
    "application/vnd.oci.image.index.v1+json",
    "application/vnd.docker.distribution.manifest.list.v2+json",
    "application/vnd.docker.distribution.manifest.v2+json",
    "application/vnd.oci.image.manifest.v1+json",
])


def ssl_ctx():
    ca = os.environ.get("SSL_CERT_FILE") or os.environ.get("CURL_CA_BUNDLE")
    return ssl.create_default_context(cafile=ca) if ca and os.path.exists(ca) else ssl.create_default_context()


CTX = ssl_ctx()


def get(url, headers=None):
    req = urllib.request.Request(url, headers=headers or {})
    return urllib.request.urlopen(req, context=CTX, timeout=300)


def main():
    if len(sys.argv) != 4:
        print(__doc__)
        sys.exit(2)
    repo, tag, dest = sys.argv[1], sys.argv[2], os.path.abspath(sys.argv[3])
    arch = {"x86_64": "amd64", "aarch64": "arm64"}.get(os.uname().machine, "amd64")

    token = json.load(get(f"https://auth.docker.io/token?service=registry.docker.io&scope=repository:{repo}:pull"))["token"]
    auth = {"Authorization": f"Bearer {token}", "Accept": ACCEPT}
    base = f"https://registry-1.docker.io/v2/{repo}"

    top = json.load(get(f"{base}/manifests/{tag}", auth))
    if "manifests" in top:
        digest = next(m["digest"] for m in top["manifests"]
                      if m.get("platform", {}).get("os") == "linux" and m["platform"].get("architecture") == arch)
        print(f"[rootfs] {repo}:{tag} linux/{arch} -> {digest}")
        man = json.load(get(f"{base}/manifests/{digest}", auth))
    else:
        man = top

    if os.path.exists(dest) and os.listdir(dest):
        print(f"[rootfs] GAGAL: {dest} sudah berisi. Pindahkan dulu bila ingin membangun ulang.")
        sys.exit(1)
    os.makedirs(dest, exist_ok=True)

    layers = man["layers"]
    for i, layer in enumerate(layers, 1):
        print(f"[rootfs] layer {i}/{len(layers)} {layer['digest'][:19]} ({layer.get('size', 0) // 1048576} MB)")
        blob = get(f"{base}/blobs/{layer['digest']}", {"Authorization": f"Bearer {token}"}).read()
        with tarfile.open(fileobj=io.BytesIO(blob), mode="r:*") as tf:
            members = []
            for m in tf.getmembers():
                name = os.path.normpath(m.name).lstrip("/")
                if name.startswith("..") or name in ("", "."):
                    continue
                d, b = os.path.split(name)
                if b == ".wh..wh..opq":  # opaque dir: kosongkan isinya
                    target = os.path.join(dest, d)
                    if os.path.isdir(target):
                        for e in os.listdir(target):
                            p = os.path.join(target, e)
                            shutil.rmtree(p) if os.path.isdir(p) and not os.path.islink(p) else os.remove(p)
                    continue
                if b.startswith(".wh."):  # whiteout: hapus berkas dari layer bawah
                    p = os.path.join(dest, d, b[4:])
                    if os.path.isdir(p) and not os.path.islink(p):
                        shutil.rmtree(p)
                    elif os.path.lexists(p):
                        os.remove(p)
                    continue
                if m.isdev():  # perangkat dibuat lewat bind mount saat start
                    continue
                p = os.path.join(dest, name)
                if os.path.lexists(p) and not (os.path.isdir(p) and m.isdir()):
                    if os.path.isdir(p) and not os.path.islink(p):
                        shutil.rmtree(p)
                    else:
                        os.remove(p)
                m.name = name
                members.append(m)
            kw = {"filter": "fully_trusted"} if hasattr(tarfile, "fully_trusted_filter") else {}
            tf.extractall(dest, members=members, **kw)
    print(f"[rootfs] selesai: {dest}")


if __name__ == "__main__":
    main()
