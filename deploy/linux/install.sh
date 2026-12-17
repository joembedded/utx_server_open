#!/bin/sh
set -eu
# Run as root from the unpacked release root. Keeps the old installation as backup.
test "$(id -u)" = 0
test -f utx_server/sw/Protocol.php
php -r 'foreach (["sodium", "openssl", "curl", "mbstring"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR, "Missing PHP extension: $e\n"); exit(1); } } if (PHP_VERSION_ID < 80100) exit(1);'
stamp=$(date -u +%Y%m%dT%H%M%SZ)
backup=/root/utx-v1-backup-$stamp
test ! -e "$backup"
mkdir -m 700 "$backup"
if test -d /var/www/html/iot; then cp -a /var/www/html/iot "$backup/iot"; fi
if test -f /etc/systemd/system/udpserver.service; then cp -a /etc/systemd/system/udpserver.service "$backup/udpserver.service"; fi
if test -f /etc/apache2/conf-available/utx-iot.conf; then cp -a /etc/apache2/conf-available/utx-iot.conf "$backup/utx-iot.conf"; fi
# Stage a fresh directory: no old session keys/counters or old protocol handlers.
stage=/var/www/html/.utx-v1-$stamp
test ! -e "$stage"
mkdir -m 755 "$stage"
cp -a utx_server/. "$stage/"
UTX_STAGE="$stage" UTX_OLD="$backup/iot" php deploy/linux/migrate.php
chown -R root:www-data "$stage"
find "$stage" -type d -exec chmod 750 {} +
find "$stage" -type f -exec chmod 640 {} +
chown -R www-data:www-data "$stage/data" "$stage/user/data"
sh deploy/linux/user-permissions.sh "$stage"
systemctl stop udpserver.service || true
if test -d /var/www/html/iot; then mv /var/www/html/iot "$backup/iot-original"; fi
mv "$stage" /var/www/html/iot
install -m 644 deploy/linux/udpserver.service /etc/systemd/system/udpserver.service
install -m 644 deploy/linux/utx-iot.conf /etc/apache2/conf-available/utx-iot.conf
a2enconf utx-iot
apache2ctl configtest
systemctl daemon-reload
systemctl enable --now udpserver.service
systemctl reload apache2
systemctl is-active udpserver.service
printf 'Installed. Backup: %s\n' "$backup"
