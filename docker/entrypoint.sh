#!/usr/bin/env sh
set -eu

# Crée le dossier sécurisé de stockage des QR codes s'il n'existe pas
mkdir -p /var/www/html/var/qrcodes /var/www/html/var/log /var/www/html/var/cache
chown -R www-data:www-data /var/www/html/var

# Support dynamique du port injecté par Render / Railway ($PORT)
if [ -n "${PORT:-}" ] && [ "${PORT}" != "80" ]; then
    sed -ri "s/Listen 80/Listen ${PORT}/g" /etc/apache2/ports.conf
    sed -ri "s/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/g" /etc/apache2/sites-available/000-default.conf
fi

# Exécute automatiquement les migrations Doctrine si DATABASE_URL est défini
if [ -n "${DATABASE_URL:-}" ]; then
    php /var/www/html/bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration || true
fi

exec "$@"
