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
#   (`php artisan migrate --force` before deploy), not a container-boot step.
#   Vercel may boot several instances concurrently and the Laravel migrator
#   has no cross-process lock, so boot-time migrations can race.

set -eu

# APP_KEY is a deployment secret: never baked into the image.
if [ -z "${APP_KEY:-}" ]; then
    echo "APP_KEY is required; set it in the Vercel project environment." >&2
    exit 1
fi

# AppServiceProvider forces https URLs on the vercel profile, but it only
# forces the root URL when APP_URL is set. Without it every route()/signed URL
# silently falls back to https://localhost. Fail at boot instead.
#
# ALLOW_INSECURE_APP_URL=true is an explicit local-testing escape hatch; never
# set it in a deployment.
app_url="${APP_URL:-}"

if [ -z "$app_url" ]; then
    echo "APP_URL is required; set the public https URL in the Vercel project environment." >&2
    exit 1
fi

case "$app_url" in
    https://*) ;;
    *)
        if [ "${ALLOW_INSECURE_APP_URL:-false}" = "true" ]; then
            echo "WARNING: APP_URL [$app_url] is not https; allowed only because ALLOW_INSECURE_APP_URL=true (local testing)." >&2
        else
            echo "APP_URL must use https:// (got [$app_url]); set the public https URL in the Vercel project environment." >&2
            echo "For local testing only, set ALLOW_INSECURE_APP_URL=true to allow an http URL." >&2
            exit 1
        fi
        ;;
esac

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
