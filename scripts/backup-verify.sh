#!/usr/bin/env bash
#
# Verify a SQLite backup produced by scripts/backup-sqlite.sh without writing
# to the backup or to the active database.
#
# This is the operator wrapper for `php artisan backup:verify`. The command
# checks, in order:
#   1. the artifact exists, is readable, and its size is > 0;
#   2. the SHA-256 sidecar or manifest checksum matches the artifact;
#   3. size matches manifest `bytes`;
#   4. PRAGMA integrity_check == ok;
#   5. PRAGMA foreign_key_check returns no rows;
#   6. every table row count and total_rows match the manifest;
#   7. manifest `created_at` is within --max-age hours.
#
# A backup that fails any check exits 1 with an ALERT line and an action. The
# active database is never opened; the backup is opened read-only.
#
# Usage:
#   scripts/backup-verify.sh [options] [<backup-file>]
#   scripts/backup-verify.sh --dir /srv/minepos/backups --max-age 26
#
# Options:
#   --path FILE        Backup artifact (also accepted as the only positional)
#   --dir DIR          Directory scanned when --path is omitted
#                      (default: BACKUP_DIR, then storage/backups)
#   --max-age HOURS    Maximum age in hours; 0 disables the age check
#                      (default: 26)
#   --checksum SHA256  Expected SHA-256; default: <backup>.sha256, then manifest
#   --manifest FILE    Manifest path; default: <backup>.manifest.json
#   -h, --help         Show this help
#
# Environment:
#   PHP_BIN            PHP executable (default: php)
#   BACKUP_DIR         Default backup directory when --dir is not given
#
# Exit status: 0 only when every check passes; 1 on any failure (missing,
# corrupt, checksum mismatch, FK/row mismatch, or too old).
#
# Scheduled example (from the scheduler container, after P3-12):
#   php artisan backup:verify --dir /srv/minepos/backups --max-age 26
#
# Encrypted backups (.sqlite.age/.sqlite.gpg) cannot be integrity-checked in
# place. Decrypt a temporary copy and verify that copy; never decrypt over the
# active database.
set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

PHP_BIN="${PHP_BIN:-php}"
ARTISAN="${ARTISAN:-$REPO_ROOT/artisan}"

log() { printf '[backup-verify] %s\n' "$*" >&2; }
die() { log "ERROR: $*"; exit 1; }

usage() {
    local status="${1:-1}"
    sed -n '2,45p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//' >&2
    exit "$status"
}

command -v "$PHP_BIN" >/dev/null 2>&1 || die "php executable not found: $PHP_BIN (set PHP_BIN)"
[[ -f "$ARTISAN" ]] || die "artisan not found: $ARTISAN"
[[ -f "$REPO_ROOT/vendor/autoload.php" ]] || die "vendor/autoload.php not found; run composer install first"

PATH_ARG=""
ARGS=()

while (($# > 0)); do
    arg="$1"

    case "$arg" in
        -h|--help)
            usage 0
            ;;
        --path=*)
            [[ -z "$PATH_ARG" ]] || die "only one backup path may be given"
            PATH_ARG="${arg#--path=}"
            ;;
        --path)
            [[ -z "$PATH_ARG" ]] || die "only one backup path may be given"
            shift
            (($# > 0)) || die "--path requires a value"
            PATH_ARG="$1"
            ;;
        --dir=*|--max-age=*|--checksum=*|--manifest=*)
            ARGS+=("$arg")
            ;;
        --dir|--max-age|--checksum|--manifest)
            opt="$arg"
            shift
            (($# > 0)) || die "$opt requires a value"
            ARGS+=("$opt=$1")
            ;;
        --)
            shift
            (($# == 1)) || die "expected exactly one backup path after --"
            [[ -z "$PATH_ARG" ]] || die "only one backup path may be given"
            PATH_ARG="$1"
            shift
            ;;
        -*)
            die "unknown option: $arg"
            ;;
        *)
            [[ -z "$PATH_ARG" ]] || die "only one backup path may be given"
            PATH_ARG="$arg"
            ;;
    esac

    shift
done

if [[ -n "$PATH_ARG" ]]; then
    ARGS=("--path=$PATH_ARG" "${ARGS[@]}")
fi

log "verifying read-only (no active DB access): ${PATH_ARG:-backup directory}"

if "$PHP_BIN" "$ARTISAN" backup:verify "${ARGS[@]}"; then
    exit 0
else
    status=$?
    log "ALERT: backup verification failed (exit $status). Do not prune backups; take a fresh backup and follow docker/monitoring/RUNBOOK.md (Backup section)."
    exit "$status"
fi
