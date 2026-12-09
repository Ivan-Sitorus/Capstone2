#!/bin/sh
# Vercel container entrypoint (FrankenPHP).
#
# Database selection is configuration only: both `sqlite` and `libsql`
# connections already exist in config/database.php. This script only decides
# which one the environment asks for, then starts FrankenPHP.
#
# Migrations:
# - SQLite fallback runs at boot because every container instance owns its own
#   ephemeral file; there is no shared writer to race.
# - Turso/libSQL is a shared remote database. Migrations are a release step
#   (see docs/deployment/vercel.md), not a container-boot step. Vercel may boot
#   several instances concurrently and the Laravel migrator has no
#   cross-process lock, so boot-time migrations can race.

set -eu

# APP_KEY is a deployment secret: never baked into the image.
if [ -z "${APP_KEY:-}" ]; then
    echo "APP_KEY is required; set it in the Vercel project environment." >&2
    exit 1
fi

# Turso wins whenever a remote URL is present; otherwise fall back to the
# ephemeral SQLite file used by local/smoke runs.
if [ -n "${TURSO_DATABASE_URL:-}" ]; then
    DB_CONNECTION=libsql
else
    : "${DB_CONNECTION:=sqlite}"
fi
export DB_CONNECTION

if [ "$DB_CONNECTION" = "libsql" ]; then
    if [ -z "${TURSO_DATABASE_URL:-}" ]; then
        echo "DB_CONNECTION=libsql requires TURSO_DATABASE_URL." >&2
        exit 1
    fi

    echo "libsql: skipping startup migrations; run 'php artisan migrate --force' once per release." >&2
else
    if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
        db_path="${DB_DATABASE:-/app/database/database.sqlite}"
        case "$db_path" in
            /*) ;;
            *) db_path="/app/$db_path" ;;
        esac
        mkdir -p "$(dirname "$db_path")"
        touch "$db_path"
        php artisan migrate --force --no-interaction
    fi
fi

exec frankenphp run --config /etc/frankenphp/Caddyfile
