#!/usr/bin/env bash
# Cadangkan DANWA: dump database + sesi WhatsApp + storage + .env.
#   bash deploy/vps/backup.sh [folder-tujuan]   (baku: ./backups)
# Simpan hasilnya di luar VPS. Isinya RAHASIA (sesi WA, sandi DB).
# Contoh cron harian 02:30:  30 2 * * * cd /opt/danwa && bash deploy/vps/backup.sh >> backups/cron.log 2>&1
set -euo pipefail
cd "$(dirname "$0")/../.."
DEST="${1:-backups}"
TS="$(date +%Y%m%d-%H%M%S)"
mkdir -p "$DEST"
umask 077

echo "==> dump database"
docker compose exec -T db sh -c 'exec mariadb-dump --single-transaction --routines --triggers -u root -p"$MARIADB_ROOT_PASSWORD" "$MARIADB_DATABASE"' | gzip > "$DEST/db-$TS.sql.gz"

echo "==> arsip credentials + storage + .env"
tar czf "$DEST/files-$TS.tar.gz" --exclude='data/storage/logs' --exclude='data/storage/framework' .env data/credentials data/storage

# Simpan 14 cadangan terakhir.
ls -1t "$DEST"/db-*.sql.gz 2>/dev/null | tail -n +15 | xargs -r rm -f
ls -1t "$DEST"/files-*.tar.gz 2>/dev/null | tail -n +15 | xargs -r rm -f
echo "OK: $DEST/db-$TS.sql.gz dan $DEST/files-$TS.tar.gz"
