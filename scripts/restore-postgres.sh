#!/usr/bin/env bash
#
# Restore a PostgreSQL custom-format dump.
#
# Usage:
#   scripts/restore-postgres.sh <dump-file> <target-db> [--force|--recreate]
#
# Default: the target database must not exist; the script creates it and
# restores into it. Nothing existing is touched.
#   --force     target exists: restore with --clean --if-exists (objects are
#               dropped and recreated; the database itself survives)
#   --recreate  target exists: drop the whole database, then recreate it
#
# In every destructive mode a safety dump of the current target is written to
# BACKUP_DIR first. Credentials are never hardcoded (PGPASSWORD / ~/.pgpass
# for local mode, or the container's own credentials in container mode).
#
# Environment:
#   BACKUP_DIR            safety-dump directory (default: storage/backups)
#   DB_HOST / DB_PORT / DB_USER   local-mode connection
#   PG_CONTAINER          run psql/pg_restore through this container
#   PG_COMPOSE_SERVICE    compose service used for auto-detection (default: pgsql)
#   PG_COMPOSE_FILE       compose file used for auto-detection (default: docker-compose.yml)
set -euo pipefail

umask 077

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$REPO_ROOT"

BACKUP_DIR="${BACKUP_DIR:-storage/backups}"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-5432}"
DB_USER="${DB_USER:-${POSTGRES_USER:-postgres}}"
PG_CONTAINER="${PG_CONTAINER:-}"
PG_COMPOSE_SERVICE="${PG_COMPOSE_SERVICE:-pgsql}"
PG_COMPOSE_FILE="${PG_COMPOSE_FILE:-docker-compose.yml}"

log() { printf '[restore-postgres] %s\n' "$*" >&2; }
die() { log "ERROR: $*"; exit 1; }

usage() {
    sed -n '2,25p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//' >&2
    exit 1
}

DUMP_FILE="${1:-}"
TARGET_DB="${2:-}"
MODE="create"

[[ -n "$DUMP_FILE" && -n "$TARGET_DB" ]] || usage
shift 2
for arg in "$@"; do
    case "$arg" in
        --force) MODE="force" ;;
        --recreate) MODE="recreate" ;;
        *) die "unknown option: $arg" ;;
    esac
done

[[ -f "$DUMP_FILE" ]] || die "dump not found: $DUMP_FILE"
[[ -s "$DUMP_FILE" ]] || die "dump is empty: $DUMP_FILE"
[[ "$TARGET_DB" =~ ^[A-Za-z0-9_]+$ ]] || die "target database name must match [A-Za-z0-9_]+"

# Refuse to continue if the sidecar checksum does not match.
if [[ -f "$DUMP_FILE.sha256" ]]; then
    ( cd "$(dirname "$DUMP_FILE")" && sha256sum -c "$(basename "$DUMP_FILE").sha256" ) >/dev/null \
        || die "checksum verification failed"
    log "checksum=ok"
fi

[[ "$(head -c 5 "$DUMP_FILE")" == "PGDMP" ]] || die "not a PostgreSQL custom-format dump"

if [[ -z "$PG_CONTAINER" ]] && command -v docker >/dev/null 2>&1; then
    if docker compose -f "$PG_COMPOSE_FILE" ps -q "$PG_COMPOSE_SERVICE" >/dev/null 2>&1; then
        PG_CONTAINER="$(docker compose -f "$PG_COMPOSE_FILE" ps -q "$PG_COMPOSE_SERVICE" | head -n 1 || true)"
    fi
fi

run_psql() {
    if [[ -n "$PG_CONTAINER" ]]; then
        docker exec -i "$PG_CONTAINER" psql -U "$DB_USER" -d postgres "$@"
    else
        psql -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -d postgres "$@"
    fi
}

run_createdb() {
    if [[ -n "$PG_CONTAINER" ]]; then
        docker exec "$PG_CONTAINER" createdb -U "$DB_USER" -T template0 "$1"
    else
        createdb -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -T template0 "$1"
    fi
}

run_dropdb() {
    if [[ -n "$PG_CONTAINER" ]]; then
        docker exec "$PG_CONTAINER" dropdb -U "$DB_USER" --if-exists "$1"
    else
        dropdb -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" --if-exists "$1"
    fi
}

dump_existing() {
    local name="pre-restore-${TARGET_DB}-$(date -u +%Y%m%dT%H%M%SZ).dump"
    local out="$BACKUP_DIR/$name"
    if [[ -n "$PG_CONTAINER" ]]; then
        docker exec -i "$PG_CONTAINER" pg_dump -U "$DB_USER" -d "$TARGET_DB" \
            --no-owner --no-acl -Fc > "$out"
    else
        pg_dump -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -d "$TARGET_DB" \
            --no-owner --no-acl -Fc > "$out"
    fi
    chmod 600 "$out"
    ( cd "$BACKUP_DIR" && sha256sum "$name" > "$name.sha256" )
    log "safety dump: $out"
}

EXISTS="$(run_psql -tAc "SELECT 1 FROM pg_database WHERE datname = '$TARGET_DB'" | tr -d '[:space:]')"

if [[ "$EXISTS" == "1" ]]; then
    case "$MODE" in
        create)
            die "target database '$TARGET_DB' exists; use --force or --recreate"
            ;;
        force)
            log "mode=force target=$TARGET_DB (objects will be replaced)"
            mkdir -p "$BACKUP_DIR"
            dump_existing
            ;;
        recreate)
            log "mode=recreate target=$TARGET_DB (database will be dropped)"
            mkdir -p "$BACKUP_DIR"
            dump_existing
            run_dropdb "$TARGET_DB"
            CREATED=1
            ;;
    esac
    CREATED=0
else
    [[ "$MODE" == "create" ]] || log "target does not exist; falling back to create mode"
    MODE="create"
    CREATED=1
fi

if [[ "$CREATED" == "1" ]]; then
    log "creating database $TARGET_DB"
    run_createdb "$TARGET_DB"
fi

RESTORE_FLAGS=(--no-owner --no-acl --exit-on-error --single-transaction)
if [[ "$MODE" != "create" ]]; then
    RESTORE_FLAGS+=(--clean --if-exists)
fi

log "restoring $DUMP_FILE -> $TARGET_DB"
if [[ -n "$PG_CONTAINER" ]]; then
    docker exec -i "$PG_CONTAINER" pg_restore -U "$DB_USER" -d "$TARGET_DB" \
        "${RESTORE_FLAGS[@]}" < "$DUMP_FILE"
else
    pg_restore -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -d "$TARGET_DB" \
        "${RESTORE_FLAGS[@]}" < "$DUMP_FILE"
fi

log "ok restored into $TARGET_DB"
log "next: run 'php artisan migrate --force' against DB_DATABASE=$TARGET_DB"
