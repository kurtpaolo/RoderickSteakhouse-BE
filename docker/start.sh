#!/usr/bin/env bash
set -euo pipefail

PORT="${PORT:-8080}"

# Bind Apache to the port assigned by Render / Railway / Fly.io
sed -ri "s/Listen 80/Listen ${PORT}/g" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:80>/<VirtualHost *:${PORT}>/g" /etc/apache2/sites-available/000-default.conf

# Warm Laravel config and route caches from runtime environment variables
php artisan config:clear
php artisan route:clear
php artisan config:cache
php artisan route:cache

exec /usr/bin/supervisord -n -c /etc/supervisor/conf.d/roderick.conf
