#!/bin/sh
set -eu

cd /app

if [ "$#" -ne 1 ] || [ "$1" != "render-start" ]; then
    echo "Use the Dockerfile's default Render start command." >&2
    exit 1
fi

if [ "${APP_ENV:-production}" != "production" ]; then
    echo "Set APP_ENV=production in Render." >&2
    exit 1
fi

case "${APP_DEBUG:-false}" in
    false|0) ;;
    *)
        echo "Set APP_DEBUG=false in Render." >&2
        exit 1
        ;;
esac

if [ -z "${APP_KEY:-}" ]; then
    echo "Set APP_KEY in Render; do not generate it during deployment." >&2
    exit 1
fi

if [ -z "${APP_URL:-}" ] && [ -n "${RENDER_EXTERNAL_URL:-}" ]; then
    APP_URL="$RENDER_EXTERNAL_URL"
    export APP_URL
fi

case "${APP_URL:-}" in
    https://*) ;;
    *)
        echo "Set APP_URL to the Render HTTPS service URL." >&2
        exit 1
        ;;
esac

if [ "${DB_CONNECTION:-sqlite}" != "sqlite" ]; then
    echo "This Render image preserves SQLite; set DB_CONNECTION=sqlite." >&2
    exit 1
fi

if [ -n "${DB_URL:-}" ]; then
    echo "Remove DB_URL; configure the SQLite file with DB_DATABASE." >&2
    exit 1
fi

database_path="${DB_DATABASE:-/data/database.sqlite}"
case "$database_path" in
    /data/*) ;;
    *)
        echo "Set DB_DATABASE to a file under the persistent /data disk." >&2
        exit 1
        ;;
esac

public_storage_path="${PUBLIC_STORAGE_PATH:-/data/public}"
case "$public_storage_path" in
    /data/*) ;;
    *)
        echo "Set PUBLIC_STORAGE_PATH to a directory under the persistent /data disk." >&2
        exit 1
        ;;
esac

database_directory="$(dirname "$database_path")"
mkdir -p \
    "$database_directory" \
    "$public_storage_path" \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/testing \
    storage/framework/views \
    storage/logs \
    bootstrap/cache

if [ ! -f "$database_path" ]; then
    touch "$database_path"
fi

chown www-data:www-data "$database_directory" "$database_path" "$public_storage_path"
chmod 0770 "$database_directory" "$public_storage_path"
chmod 0660 "$database_path"

if [ -e public/storage ] && [ ! -L public/storage ]; then
    echo "Refusing to replace public/storage because it is not a symbolic link." >&2
    exit 1
fi

ln -sfn "$public_storage_path" public/storage

case "${RUN_MIGRATIONS:-true}" in
    true|1)
        php artisan migrate --force
        ;;
    false|0)
        echo "Skipping migrations because RUN_MIGRATIONS is disabled."
        ;;
    *)
        echo "Set RUN_MIGRATIONS to true or false." >&2
        exit 1
        ;;
esac

port="${PORT:-10000}"
case "$port" in
    ''|*[!0-9]*)
        echo "PORT must be a numeric TCP port." >&2
        exit 1
        ;;
esac

sed -ri "s/^Listen 80$/Listen ${port}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \\*:80>/<VirtualHost *:${port}>/" /etc/apache2/sites-available/000-default.conf

exec apache2-foreground
