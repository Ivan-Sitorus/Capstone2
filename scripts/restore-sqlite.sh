#!/usr/bin/env bash
#
# Restore a SQLite snapshot produced by scripts/backup-sqlite.sh.
#
# Usage:
#   scripts/restore-sqlite.sh <backup-file> [--force]
#
# Two modes:
#   * host:   SQLITE_DB_PATH is the target file. Requires --force when the
#             target already exists.
#   * volume: SQLITE_VOLUME is a Docker named volume. The stack must be
#             stopped; --force is required because the target state cannot be
#             inspected safely from the host.
#
# A pre-restore copy of the current database is always written to BACKUP_DIR
# before the target is overwritten.
#
# Environment:
#   BACKUP_DIR             output directory for safety copies (default: storage/backups)
#   SQLITE_DB_PATH         host target file (default: database/database.sqlite)
#   SQLITE_VOLUME          Docker named volume containing the database
#   SQLITE_VOLUME_PATH     file path inside the volume (default: database.sqlite)
#   SQLITE_OWNER_UID       uid/gid for the restored file (default: 82 = Alpine www-data)
#   LITE_IMAGE             image with pdo_sqlite used for volume mode (default: minepos-lite:latest)
set -euo pipefail

umask 077

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$REPO_ROOT"

BACKUP_DIR="${BACKUP_DIR:-storage/backups}"
SQLITE_DB_PATH="${SQLITE_DB_PATH:-database/database.sqlite}"
SQLITE_VOLUME="${SQLITE_VOLUME:-}"
SQLITE_VOLUME_PATH="${SQLITE_VOLUME_PATH:-database.sqlite}"
SQLITE_OWNER_UID="${SQLITE_OWNER_UID:-82}"
LITE_IMAGE="${LITE_IMAGE:-minepos-lite:latest}"

log() { printf '[restore-sqlite] %s\n' "$*" >&2; }
die() { log "ERROR: $*"; exit 1; }

BACKUP_FILE="${1:-}"
[[ -n "$BACKUP_FILE" ]] || die "usage: $0 <backup-file> [--force]"
shift
FORCE=0
for arg in "$@"; do
    case "$arg" in
        --force) FORCE=1 ;;
        *) die "unknown option: $arg" ;;
    esac
done

[[ -f "$BACKUP_FILE" ]] || die "backup not found: $BACKUP_FILE"
[[ -s "$BACKUP_FILE" ]] || die "backup is empty: $BACKUP_FILE"
[[ "$(head -c 16 "$BACKUP_FILE" | tr -d '\0')" == "SQLite format 3" ]] || die "not a SQLite database"

if [[ -f "$BACKUP_FILE.sha256" ]]; then
    ( cd "$(dirname "$BACKUP_FILE")" && sha256sum -c "$(basename "$BACKUP_FILE").sha256" ) >/dev/null \
        || die "checksum verification failed"
    log "checksum=ok"
fi

mkdir -p "$BACKUP_DIR"
TS="$(date -u +%Y%m%dT%H%M%SZ)"
BACKUP_ABS="$(cd "$(dirname "$BACKUP_FILE")" && pwd)/$(basename "$BACKUP_FILE")"

if [[ -n "$SQLITE_VOLUME" ]]; then
    command -v docker >/dev/null 2>&1 || die "docker not found"
    docker volume inspect "$SQLITE_VOLUME" >/dev/null 2>&1 || die "volume not found: $SQLITE_VOLUME"

    RUNNING="$(docker ps -q --filter "volume=$SQLITE_VOLUME" || true)"
    [[ -z "$RUNNING" ]] || die "volume is in use by a running container; stop the stack first (docker compose ... stop app worker datamining)"

    [[ "$FORCE" == "1" ]] || die "volume mode requires --force"

    log "mode=volume volume=$SQLITE_VOLUME target=$SQLITE_VOLUME_PATH"
    docker run --rm \
        -v "$SQLITE_VOLUME:/data" \
        -v "$(dirname "$BACKUP_ABS"):/backup" \
        --entrypoint php \
        "$LITE_IMAGE" -r '
            $src = "/backup/" . $argv[1];
            $dst = "/data/" . $argv[2];
            $uid = (int) $argv[3];
            if (!is_file($src)) {
                fwrite(STDERR, "backup missing inside helper\n");
                exit(1);
            }
            if (is_file($dst)) {
                $safe = "/backup/pre-restore-" . gmdate("Ymd\THis\Z") . ".sqlite";
                if (!copy($dst, $safe)) {
                    fwrite(STDERR, "could not write safety copy\n");
                    exit(1);
                }
                fwrite(STDERR, "safety copy: " . $safe . PHP_EOL);
            }
            if (!copy($src, $dst)) {
                fwrite(STDERR, "could not restore database\n");
                exit(1);
            }
            @unlink($dst . "-wal");
            @unlink($dst . "-shm");
            chmod($dst, 0664);
            @chown($dst, $uid);
            @chgrp($dst, $uid);
            $pdo = new PDO("sqlite:" . $dst);
            $check = $pdo->query("PRAGMA integrity_check;")->fetchColumn();
            if ($check !== "ok") {
                fwrite(STDERR, "integrity_check: " . $check . PHP_EOL);
                exit(1);
            }
            echo "restored", PHP_EOL;
        ' "$(basename "$BACKUP_ABS")" "$SQLITE_VOLUME_PATH" "$SQLITE_OWNER_UID"
else
    command -v sqlite3 >/dev/null 2>&1 || die "sqlite3 not found"

    log "mode=host target=$SQLITE_DB_PATH"

    if [[ -e "$SQLITE_DB_PATH" ]]; then
        [[ "$FORCE" == "1" ]] || die "target exists: $SQLITE_DB_PATH (use --force)"
        SAFE="$BACKUP_DIR/pre-restore-sqlite-${TS}.sqlite"
        cp -p "$SQLITE_DB_PATH" "$SAFE"
        [[ ! -f "$SQLITE_DB_PATH-wal" ]] || cp -p "$SQLITE_DB_PATH-wal" "$SAFE-wal"
        [[ ! -f "$SQLITE_DB_PATH-shm" ]] || cp -p "$SQLITE_DB_PATH-shm" "$SAFE-shm"
        log "safety copy: $SAFE"
    fi

    mkdir -p "$(dirname "$SQLITE_DB_PATH")"
    cp "$BACKUP_FILE" "$SQLITE_DB_PATH.restore-part"
    rm -f "$SQLITE_DB_PATH-wal" "$SQLITE_DB_PATH-shm"
    mv "$SQLITE_DB_PATH.restore-part" "$SQLITE_DB_PATH"
    chmod 664 "$SQLITE_DB_PATH"

    CHECK="$(sqlite3 "$SQLITE_DB_PATH" "PRAGMA integrity_check;")"
    [[ "$CHECK" == "ok" ]] || die "integrity_check failed: $CHECK"
fi

log "ok restored from $BACKUP_FILE"
log "next: start the stack and run 'php artisan migrate --force' if the snapshot is older"
