# syntax=docker/dockerfile:1.7
# Image tunggal DANWA: panel Laravel 12 (PHP 8.4) + gateway WhatsApp Node 22.
# Dipakai oleh docker-compose.yml (deploy VPS). Lihat docs/DEPLOY-VPS.md.

ARG PHP_VERSION=8.4
ARG NODE_VERSION=22

############################
# 1. Basis PHP + ekstensi
############################
FROM php:${PHP_VERSION}-cli-bookworm AS php-base
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends \
        git unzip ca-certificates curl tini procps util-linux mariadb-client \
        libzip-dev libicu-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev; \
    docker-php-ext-configure gd --with-freetype --with-jpeg; \
    docker-php-ext-install -j"$(nproc)" pdo_mysql zip bcmath intl gd pcntl; \
    apt-get purge -y --auto-remove libzip-dev libicu-dev libpng-dev libjpeg62-turbo-dev libfreetype6-dev; \
    apt-get install -y --no-install-recommends libzip4 libicu72 libpng16-16 libjpeg62-turbo libfreetype6; \
    rm -rf /var/lib/apt/lists/*
COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer
RUN { \
      echo 'memory_limit=512M'; \
      echo 'upload_max_filesize=64M'; \
      echo 'post_max_size=64M'; \
      echo 'max_execution_time=120'; \
      echo 'date.timezone=Asia/Jakarta'; \
    } > /usr/local/etc/php/conf.d/zz-danwa.ini

############################
# 2. Dependensi Composer
############################
FROM php-base AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --no-interaction --prefer-dist

############################
# 3. Aset frontend (Vite)
############################
FROM node:${NODE_VERSION}-bookworm-slim AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY --from=vendor /app/vendor ./vendor
COPY resources ./resources
COPY public ./public
COPY vite.config.js tsconfig.json components.json ./
RUN npm run build

############################
# 4. Dependensi gateway Node
############################
FROM node:${NODE_VERSION}-bookworm-slim AS gateway-deps
WORKDIR /app/gateway
COPY gateway/package.json gateway/package-lock.json ./
RUN npm ci --omit=dev --no-audit --no-fund

############################
# 5. Image akhir
############################
FROM php-base AS app
COPY --from=node:22-bookworm-slim /usr/local/bin/node /usr/local/bin/node
WORKDIR /app
COPY . .
COPY --from=vendor /app/vendor ./vendor
COPY --from=assets /app/public/build ./public/build
COPY --from=gateway-deps /app/gateway/node_modules ./gateway/node_modules
RUN set -eux; \
    composer dump-autoload --optimize --no-dev --no-interaction; \
    cp deploy/common/proxy.cjs /app/proxy.cjs; \
    cp deploy/common/service-loop.sh /app/service-loop.sh; \
    cp deploy/vps/docker-entrypoint.sh /usr/local/bin/danwa-entrypoint; \
    cp deploy/vps/danwa-ctl.sh /usr/local/bin/danwa-ctl; \
    chmod +x /app/service-loop.sh /usr/local/bin/danwa-entrypoint /usr/local/bin/danwa-ctl; \
    rm -rf storage/logs/* bootstrap/cache/*.php; \
    mkdir -p credentials storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs

ENV APP_ENV=production \
    PHP_CLI_SERVER_WORKERS=8 \
    PROXY_PORT=8080 \
    PANEL_PORT=8081

EXPOSE 8080
HEALTHCHECK --interval=30s --timeout=5s --start-period=90s --retries=3 \
    CMD curl -fsS -o /dev/null http://127.0.0.1:8080/up || exit 1
ENTRYPOINT ["/usr/bin/tini", "--", "/usr/local/bin/danwa-entrypoint"]
