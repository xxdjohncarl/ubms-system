#!/bin/sh
set -eu

cd /app

if [ "$#" -ne 1 ] || [ "$1" != "railway-start" ]; then
    echo "Clear Railway's custom Start Command; this image runs migrations and Apache automatically." >&2
    exit 1
fi

if [ -n "${RAILWAY_SERVICE_ID:-}" ]; then
    if [ "${RAILWAY_VOLUME_MOUNT_PATH:-}" != "/data" ]; then
        echo "Attach a Railway volume mounted at /data before starting UBMS." >&2
        exit 1
    fi

    if [ "${APP_ENV:-production}" != "production" ]; then
        echo "Set APP_ENV=production in Railway." >&2
        exit 1
    fi

    case "${APP_DEBUG:-false}" in
        false|0) ;;
        *)
            echo "Set APP_DEBUG=false in Railway." >&2
            exit 1
            ;;
    esac

    if [ -z "${APP_KEY:-}" ]; then
        echo "Set APP_KEY in Railway; do not generate it during deployment." >&2
        exit 1
    fi

    case "${APP_URL:-}" in
        https://*) ;;
        *)
            echo "Set APP_URL to the Railway HTTPS domain." >&2
            exit 1
            ;;
    esac
fi

if [ "${DB_CONNECTION:-pgsql}" != "pgsql" ]; then
    echo "This Railway image requires PostgreSQL; set DB_CONNECTION=pgsql." >&2
    exit 1
fi

if [ -z "${DB_URL:-}" ]; then
    if [ -z "${DB_HOST:-}" ] || [ -z "${DB_DATABASE:-}" ] || [ -z "${DB_USERNAME:-}" ] || [ -z "${DB_PASSWORD:-}" ]; then
        echo "Set DB_URL or all of DB_HOST, DB_DATABASE, DB_USERNAME, and DB_PASSWORD." >&2
        exit 1
    fi
fi

public_storage_path="${PUBLIC_STORAGE_PATH:-/data/public}"
case "$public_storage_path" in
    /data/*) ;;
    *)
        echo "Set PUBLIC_STORAGE_PATH to a directory under the persistent /data volume." >&2
        exit 1
        ;;
esac

mkdir -p \
    "$public_storage_path" \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/testing \
    storage/framework/views \
    storage/logs \
    bootstrap/cache

chown -R www-data:www-data "$public_storage_path"
chmod 0770 "$public_storage_path"

if [ -e public/storage ] && [ ! -L public/storage ]; then
    echo "Refusing to replace public/storage because it is not a symbolic link." >&2
    exit 1
fi

ln -sfn "$public_storage_path" public/storage

php artisan migrate --force

port="${PORT:-8080}"
case "$port" in
    ''|*[!0-9]*)
        echo "PORT must be a numeric TCP port." >&2
        exit 1
        ;;
esac

sed -ri "s/^Listen 80$/Listen ${port}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \\*:80>/<VirtualHost *:${port}>/" /etc/apache2/sites-available/000-default.conf

exec apache2-foreground
