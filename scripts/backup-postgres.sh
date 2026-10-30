#!/usr/bin/env bash
#
# Snapshot PostgreSQL into pg_dump custom format plus a SHA-256 sidecar.
#
# Credentials are never hardcoded:
#   * container mode uses the credentials already present in the container;
#   * local mode uses PGPASSWORD, ~/.pgpass, or peer authentication.
#
# Environment:
#   BACKUP_DIR            output directory (default: storage/backups)
#   DB_NAME               database to dump (default: POSTGRES_DB or minepos)
#   DB_HOST / DB_PORT / DB_USER   local-mode connection (defaults: 127.0.0.1/5432/postgres)
#   PG_CONTAINER          dump through this running container
#   PG_COMPOSE_SERVICE    compose service used for auto-detection (default: pgsql)
#   PG_COMPOSE_FILE       compose file used for auto-detection (default: docker-compose.yml)
set -euo pipefail

umask 077

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$REPO_ROOT"

BACKUP_DIR="${BACKUP_DIR:-storage/backups}"
DB_NAME="${DB_NAME:-${POSTGRES_DB:-minepos}}"
DB_HOST="${DB_HOST:-127.0.0.1}"
DB_PORT="${DB_PORT:-5432}"
DB_USER="${DB_USER:-${POSTGRES_USER:-postgres}}"
PG_CONTAINER="${PG_CONTAINER:-}"
PG_COMPOSE_SERVICE="${PG_COMPOSE_SERVICE:-pgsql}"
PG_COMPOSE_FILE="${PG_COMPOSE_FILE:-docker-compose.yml}"

log() { printf '[backup-postgres] %s\n' "$*" >&2; }
die() { log "ERROR: $*"; exit 1; }

command -v sha256sum >/dev/null 2>&1 || die "sha256sum is required"

# Prefer a running compose container: pg_dump then uses local socket auth
# inside the container, so no password has to appear in this script or ps.
if [[ -z "$PG_CONTAINER" ]] && command -v docker >/dev/null 2>&1; then
    if docker compose -f "$PG_COMPOSE_FILE" ps -q "$PG_COMPOSE_SERVICE" >/dev/null 2>&1; then
        PG_CONTAINER="$(docker compose -f "$PG_COMPOSE_FILE" ps -q "$PG_COMPOSE_SERVICE" | head -n 1 || true)"
    fi
fi

mkdir -p "$BACKUP_DIR"

TS="$(date -u +%Y%m%dT%H%M%SZ)"
NAME="postgres-${DB_NAME}-${TS}.dump"
OUT="$BACKUP_DIR/$NAME"
TMP="$OUT.part"

cleanup() { rm -f "$TMP"; }
trap cleanup EXIT

log "database=$DB_NAME target=$OUT"

if [[ -n "$PG_CONTAINER" ]]; then
    log "mode=docker container=$PG_CONTAINER"
    docker exec -i "$PG_CONTAINER" pg_dump \
        -U "$DB_USER" -d "$DB_NAME" --no-owner --no-acl -Fc > "$TMP"
else
    log "mode=local host=$DB_HOST port=$DB_PORT user=$DB_USER"
    command -v pg_dump >/dev/null 2>&1 || die "pg_dump not found (set PG_CONTAINER for container mode)"
    pg_dump -h "$DB_HOST" -p "$DB_PORT" -U "$DB_USER" -d "$DB_NAME" \
        --no-owner --no-acl -Fc > "$TMP"
fi

[[ -s "$TMP" ]] || die "pg_dump produced an empty file"
[[ "$(head -c 5 "$TMP")" == "PGDMP" ]] || die "output is not a PostgreSQL custom-format dump"

# The table of contents must be readable before the snapshot is published.
if [[ -n "$PG_CONTAINER" ]]; then
    docker exec -i "$PG_CONTAINER" pg_restore -l < "$TMP" >/dev/null
elif command -v pg_restore >/dev/null 2>&1; then
    pg_restore -l "$TMP" >/dev/null
else
    log "WARN: pg_restore not found; skipped TOC verification"
fi

mv "$TMP" "$OUT"
chmod 600 "$OUT"
( cd "$BACKUP_DIR" && sha256sum "$NAME" > "$NAME.sha256" )

log "ok bytes=$(wc -c < "$OUT") sha256=$(cut -d' ' -f1 "$OUT.sha256")"
