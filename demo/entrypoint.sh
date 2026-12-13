#!/bin/sh
set -eu

mkdir -p /app/database /app/blueprints
mkdir -p /var/lib/erd4dev

# Each installation owns its key; persist it alongside the diagrams.
if [ -z "${APP_KEY:-}" ]; then
    if [ ! -s /var/lib/erd4dev/app.key ]; then
        (umask 077; php -r 'echo "base64:".base64_encode(random_bytes(32));' > /var/lib/erd4dev/app.key)
    fi
    APP_KEY="$(cat /var/lib/erd4dev/app.key)"
    export APP_KEY
fi
if [ "${DB_CONNECTION:-sqlite}" = sqlite ]; then
    touch "${DB_DATABASE:-/var/lib/erd4dev/database.sqlite}"
fi
php artisan config:clear
php artisan migrate --force
exec php artisan serve --host=0.0.0.0 --port=8000 --no-reload
