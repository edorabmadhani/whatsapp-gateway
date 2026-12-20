#!/usr/bin/env bash
#
# Menyiapkan cermin database lokal supaya AMAN dipakai menjalankan gerbang di Mac.
#
# KENAPA INI ADA
# Saat boot, gerbang menjalankan `SELECT * FROM devices WHERE status = 'Connected'`
# lalu menyambungkan ulang SETIAP baris yang ditemukannya. Kalau cermin lokal
# masih memuat status apa adanya dari produksi, gerbang lokal akan mencoba
# menautkan nomor-nomor yang sesinya sedang hidup di server — dan karena sesi
# Baileys bersifat eksklusif, itu MEREBUTNYA dari gerbang produksi.
#
# Satu `npm start` yang lupa sudah cukup untuk memutus nomor pengguna.
#
# Skrip ini menidurkan boot reconnect dengan menyetel semua status ke Disconnect,
# lalu melaporkan keadaannya. Jalankan SETIAP KALI cermin dipulihkan dari dump.
#
# Pemakaian:
#   bash gateway/bin/siapkan-cermin-lokal.sh [nama_database]

set -euo pipefail

DB="${1:-danwa_lokal}"

if ! mysql -N -e "SELECT 1" >/dev/null 2>&1; then
  echo "GAGAL: MySQL lokal tidak bisa dihubungi." >&2
  exit 1
fi

if ! mysql -N -e "SELECT 1 FROM information_schema.schemata WHERE schema_name='${DB}'" 2>/dev/null | grep -q 1; then
  echo "GAGAL: database '${DB}' tidak ada." >&2
  exit 1
fi

# Penjaga: menolak berjalan terhadap database yang namanya tidak berakhiran _lokal.
# Nama produksi (mis. danwa) tidak akan pernah lolos, jadi skrip ini
# tidak bisa dipakai untuk mematikan status di server.
case "$DB" in
  *_lokal) ;;
  *)
    echo "DITOLAK: '${DB}' bukan database lokal (nama wajib berakhiran _lokal)." >&2
    echo "Ini pengaman supaya skrip ini tidak pernah dijalankan terhadap produksi." >&2
    exit 1
    ;;
esac

sebelum=$(mysql -N -e "SELECT COUNT(*) FROM devices WHERE status='Connected'" "$DB")
mysql -e "UPDATE devices SET status='Disconnect' WHERE status <> 'Disconnect'" "$DB"
total=$(mysql -N -e "SELECT COUNT(*) FROM devices" "$DB")

echo "Cermin '${DB}' siap dipakai."
echo "  device total          : ${total}"
echo "  ditidurkan (Connected): ${sebelum}"
echo
echo "Boot reconnect sekarang inert — gerbang lokal tidak akan menyentuh sesi produksi."
echo "Jangan lupa juga menyetel WA_CREDENTIALS_PATH ke folder terpisah."
