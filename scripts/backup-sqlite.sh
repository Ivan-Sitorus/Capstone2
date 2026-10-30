#!/usr/bin/env bash
#
# Consistent online SQLite snapshot plus a SHA-256 sidecar.
#
# Two modes:
#   * host:      SQLITE_DB_PATH points at a SQLite file; uses `sqlite3 .backup`.
#   * container: SQLITE_CONTAINER is a running container with pdo_sqlite;
#                uses `VACUUM INTO` through PHP, then `docker cp`.
#
# Environment:
#   BACKUP_DIR             output directory (default: storage/backups)
#   SQLITE_DB_PATH         host database file (default: database/database.sqlite)
#   SQLITE_CONTAINER       running container id/name (container mode)
#   SQLITE_CONTAINER_PATH  database path inside the container
#                          (default: /var/www/html/database/database.sqlite)
set -euo pipefail

umask 077

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$REPO_ROOT"

BACKUP_DIR="${BACKUP_DIR:-storage/backups}"
SQLITE_DB_PATH="${SQLITE_DB_PATH:-database/database.sqlite}"
SQLITE_CONTAINER="${SQLITE_CONTAINER:-}"
SQLITE_CONTAINER_PATH="${SQLITE_CONTAINER_PATH:-/var/www/html/database/database.sqlite}"

log() { printf '[backup-sqlite] %s\n' "$*" >&2; }
die() { log "ERROR: $*"; exit 1; }

command -v sha256sum >/dev/null 2>&1 || die "sha256sum is required"

BASE="$(basename "${SQLITE_DB_PATH%.sqlite}")"
mkdir -p "$BACKUP_DIR"

TS="$(date -u +%Y%m%dT%H%M%SZ)"
NAME="sqlite-${BASE}-${TS}.sqlite"
OUT="$BACKUP_DIR/$NAME"
TMP="$OUT.part"

cleanup() { rm -f "$TMP"; }
trap cleanup EXIT

log "target=$OUT"

if [[ -n "$SQLITE_CONTAINER" ]]; then
    command -v docker >/dev/null 2>&1 || die "docker not found"
    docker inspect "$SQLITE_CONTAINER" >/dev/null 2>&1 || die "container not found: $SQLITE_CONTAINER"

    TMP_CONTAINER="/tmp/minepos-backup-${TS}.sqlite"
    log "mode=container container=$SQLITE_CONTAINER source=$SQLITE_CONTAINER_PATH"

    docker exec "$SQLITE_CONTAINER" php -r '
        $db = $argv[1];
        $out = $argv[2];
        $pdo = new PDO("sqlite:" . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("PRAGMA busy_timeout = 5000");
        $pdo->exec("VACUUM INTO " . $pdo->quote($out));
        $copy = new PDO("sqlite:" . $out);
        $check = $copy->query("PRAGMA integrity_check;")->fetchColumn();
        if ($check !== "ok") {
            fwrite(STDERR, "integrity_check: " . $check . PHP_EOL);
            exit(1);
        }
    ' "$SQLITE_CONTAINER_PATH" "$TMP_CONTAINER"

    docker cp "$SQLITE_CONTAINER:$TMP_CONTAINER" "$TMP"
    docker exec "$SQLITE_CONTAINER" rm -f "$TMP_CONTAINER" || true
else
    log "mode=host source=$SQLITE_DB_PATH"
    command -v sqlite3 >/dev/null 2>&1 || die "sqlite3 not found (or set SQLITE_CONTAINER)"
    [[ -f "$SQLITE_DB_PATH" ]] || die "database file not found: $SQLITE_DB_PATH"

    sqlite3 -cmd ".timeout 5000" "$SQLITE_DB_PATH" ".backup '$TMP'"
    CHECK="$(sqlite3 "$TMP" "PRAGMA integrity_check;")"
    [[ "$CHECK" == "ok" ]] || die "integrity_check failed: $CHECK"
fi

[[ -s "$TMP" ]] || die "snapshot is empty"
[[ "$(head -c 16 "$TMP" | tr -d '\0')" == "SQLite format 3" ]] || die "snapshot is not a SQLite database"

mv "$TMP" "$OUT"
chmod 600 "$OUT"
( cd "$BACKUP_DIR" && sha256sum "$NAME" > "$NAME.sha256" )

log "ok bytes=$(wc -c < "$OUT") sha256=$(cut -d' ' -f1 "$OUT.sha256")"
