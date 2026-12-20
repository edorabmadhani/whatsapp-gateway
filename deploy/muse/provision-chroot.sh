#!/usr/bin/env bash
# provision-chroot.sh — dijalankan DI DALAM chroot rootfs php:8.4-cli oleh install.sh.
# Memasang paket sistem, ekstensi PHP, MariaDB, Node 22, Composer.
# Idempotent: penanda /etc/danwa-provisioned-v1 melewati langkah yang sudah selesai.
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive PHP_INI_DIR=/usr/local/etc/php
NODE_VERSION="${NODE_VERSION:-22.14.0}"
MARK=/etc/danwa-provisioned-v1

if [ -f "$MARK" ]; then
  echo "[provision] sudah pernah dipasang ($MARK), dilewati"
  exit 0
fi

# Proxy Muse mengintersep TLS: apt perlu CA egress untuk sumber https.
APT_OPTS=(-o APT::Sandbox::User=root)
if [ -f /run/hatch/egress-tls/ca-bundle.pem ]; then
  APT_OPTS+=(-o Acquire::https::CAInfo=/run/hatch/egress-tls/ca-bundle.pem)
fi

# Jangan biarkan postinst paket menyalakan daemon (mis. mariadbd) di chroot.
printf '#!/bin/sh\nexit 101\n' > /usr/sbin/policy-rc.d && chmod +x /usr/sbin/policy-rc.d

echo "[provision] apt: paket sistem + MariaDB"
apt-get "${APT_OPTS[@]}" update
apt-get "${APT_OPTS[@]}" install -y --no-install-recommends \
  git unzip ca-certificates curl procps util-linux xz-utils \
  libzip-dev libicu-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev \
  mariadb-server mariadb-client

echo "[provision] ekstensi PHP"
docker-php-ext-configure gd --with-freetype --with-jpeg
docker-php-ext-install -j"$(nproc)" pdo_mysql zip bcmath intl gd pcntl
php -m | grep -E '^(pdo_mysql|zip|bcmath|intl|gd|pcntl)$'

# php.ini: CA egress untuk curl/openssl PHP (login Google, HTTP keluar).
{
  echo 'memory_limit=512M'
  echo 'upload_max_filesize=64M'
  echo 'post_max_size=64M'
  echo 'date.timezone=Asia/Jakarta'
} > "$PHP_INI_DIR/conf.d/zz-danwa.ini"
if [ -f /run/hatch/egress-tls/ca-bundle.pem ]; then
  printf 'curl.cainfo=/run/hatch/egress-tls/ca-bundle.pem\nopenssl.cafile=/run/hatch/egress-tls/ca-bundle.pem\n' > "$PHP_INI_DIR/conf.d/99-egress-ca.ini"
fi

echo "[provision] Node $NODE_VERSION"
ARCH="$(uname -m)"; case "$ARCH" in x86_64) NA=x64 ;; aarch64) NA=arm64 ;; *) echo "arsitektur $ARCH tidak didukung"; exit 1 ;; esac
curl -fsSL "https://nodejs.org/dist/v${NODE_VERSION}/node-v${NODE_VERSION}-linux-${NA}.tar.xz" -o /tmp/node.tar.xz
tar --no-same-owner -xJf /tmp/node.tar.xz -C /usr/local --strip-components=1
rm -f /tmp/node.tar.xz
node --version; npm --version

echo "[provision] Composer"
curl -fsSL https://getcomposer.org/download/latest-stable/composer.phar -o /usr/local/bin/composer
chmod +x /usr/local/bin/composer
composer --version

rm -rf /var/lib/apt/lists/*
date -Is > "$MARK"
echo "[provision] selesai"
