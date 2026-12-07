#!/usr/bin/env bash
#
# Restore a SQLite snapshot produced by scripts/backup-sqlite.sh.
#
# STOP WRITERS FIRST (operator responsibility):
#   This script cannot stop your application stack. Before restoring, stop
#   every process that can write to the target, for example:
#
#       docker compose stop app worker scheduler mining-worker datamining
#
#   The script takes a best-effort exclusive lock on an existing host target
#   and refuses when it is busy, but that check is not a substitute for
#   stopping the stack. A WAL-mode database with an active writer must never be
#   overwritten.
#
# Usage:
#   scripts/restore-sqlite.sh <backup-file> [target-file] [--force]
#   SQLITE_VOLUME=<name> scripts/restore-sqlite.sh <backup-file> --force
#
# Modes:
#   host    Restore into target-file. Positional target wins; otherwise
#           SQLITE_DB_PATH, then DB_DATABASE, then database/database.sqlite.
#           --force is required when the target exists. A consistent
#           pre-restore snapshot is always written to BACKUP_DIR before the
#           target is replaced; if that snapshot fails, nothing is overwritten.
#   volume  Restore into a Docker named volume (SQLITE_VOLUME). The stack must
#           be stopped; --force is required because the target cannot be
#           inspected safely from the host.
#
# Every restore verifies, in order:
#   1. the artifact .sha256 sidecar (or the manifest sha256),
#   2. decryption when the artifact is .age/.gpg,
#   3. PRAGMA integrity_check == ok,
#   4. PRAGMA foreign_key_check returns no rows,
#   5. table row counts match the backup manifest,
#   6. the same checks on the restored target after replacement.
#
# Environment:
#   BACKUP_DIR             directory for pre-restore snapshots and temp files
#                          (default: storage/backups)
#   SQLITE_DB_PATH         host target file (fallback: DB_DATABASE)
#   DB_DATABASE            Laravel database setting; used when SQLITE_DB_PATH
#                          is unset
#   SQLITE_VOLUME          Docker named volume containing the database
#   SQLITE_VOLUME_PATH     file path inside the volume (default: database.sqlite)
#   SQLITE_OWNER_UID       uid/gid for the restored volume file (default: 82)
#   LITE_IMAGE             image with pdo_sqlite for volume mode
#                          (default: minepos-lite:latest)
#   RESTORE_DECRYPT        auto|none|age|gpg (default: auto = from suffix)
#   AGE_IDENTITY_FILE      age identity file for .age artifacts
#   GPG_HOMEDIR            optional gpg home for .gpg artifacts
#   RESTORE_SKIP_LOCK_CHECK  set to 1 only when writers are independently
#                          known to be stopped (skips the host lock probe)
#
# The restore refuses to continue when no checksum sidecar or manifest sha256
# exists. It never writes to the backup artifact.
set -euo pipefail

umask 077

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$REPO_ROOT"

BACKUP_DIR="${BACKUP_DIR:-storage/backups}"
SQLITE_DB_PATH="${SQLITE_DB_PATH:-}"
DB_DATABASE="${DB_DATABASE:-}"
SQLITE_VOLUME="${SQLITE_VOLUME:-}"
SQLITE_VOLUME_PATH="${SQLITE_VOLUME_PATH:-database.sqlite}"
SQLITE_OWNER_UID="${SQLITE_OWNER_UID:-82}"
LITE_IMAGE="${LITE_IMAGE:-minepos-lite:latest}"
RESTORE_DECRYPT="${RESTORE_DECRYPT:-auto}"
AGE_IDENTITY_FILE="${AGE_IDENTITY_FILE:-}"
GPG_HOMEDIR="${GPG_HOMEDIR:-}"
RESTORE_SKIP_LOCK_CHECK="${RESTORE_SKIP_LOCK_CHECK:-0}"

log() { printf '[restore-sqlite] %s\n' "$*" >&2; }
die() { log "ERROR: $*"; exit 1; }

usage() {
    sed -n '2,55p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//' >&2
    exit 1
}

have_php() {
    command -v php >/dev/null 2>&1 || return 1
    php -r 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);' >/dev/null 2>&1
}

# Read a scalar field from the JSON manifest. Empty output means "absent".
manifest_field() {
    have_php || die "php is required to read the manifest; also provide a .sha256 sidecar"
    php -r "$(cat <<'PHP'
$m = json_decode((string) @file_get_contents($argv[1]), true);
if (!is_array($m)) {
    fwrite(STDERR, 'invalid manifest JSON: ' . $argv[1] . PHP_EOL);
    exit(1);
}
$value = $m[$argv[2]] ?? null;
if (is_scalar($value)) {
    echo $value;
}
PHP
)" -- "$1" "$2"
}

parse_target() {
    BACKUP_FILE="${1:-}"
    shift || true
    [[ -n "$BACKUP_FILE" ]] || usage

    FORCE=0
    TARGET_ARG=""
    TARGET_SET=0
    for arg in "$@"; do
        case "$arg" in
            --force)
                FORCE=1
                ;;
            --target=*)
                [[ "$TARGET_SET" == 0 ]] || die "only one target may be given"
                TARGET_ARG="${arg#--target=}"
                TARGET_SET=1
                ;;
            --help|-h)
                usage
                ;;
            -*)
                die "unknown option: $arg"
                ;;
            *)
                [[ -z "$SQLITE_VOLUME" ]] || die "a positional target is not valid with SQLITE_VOLUME"
                [[ "$TARGET_SET" == 0 ]] || die "only one target may be given"
                TARGET_ARG="$arg"
                TARGET_SET=1
                ;;
        esac
    done

    if [[ -n "$SQLITE_VOLUME" ]]; then
        TARGET=""
        [[ "$TARGET_SET" == 0 ]] || die "a positional target is not valid with SQLITE_VOLUME"
    else
        if [[ "$TARGET_SET" == 1 ]]; then
            TARGET="$TARGET_ARG"
        elif [[ -n "$SQLITE_DB_PATH" ]]; then
            TARGET="$SQLITE_DB_PATH"
        elif [[ -n "$DB_DATABASE" ]]; then
            TARGET="$DB_DATABASE"
        else
            TARGET="database/database.sqlite"
        fi
        [[ -n "$TARGET" ]] || die "target path is empty"
        [[ "$TARGET" != ":memory:" ]] || die "cannot restore to an in-memory database"
    fi
}

# Verify a database + compare table counts against a manifest if given.
# Prints "ok integrity=ok foreign_keys=0 tables=N rows=M manifest=yes|no".
verify_snapshot() {
    local db="$1" manifest="${2:-}"

    php -r "$(cat <<'PHP'
try {
    $pdo = new PDO('sqlite:' . $argv[1], null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, 'cannot open database: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
$pdo->exec('PRAGMA busy_timeout = 5000');

$integrity = (string) $pdo->query('PRAGMA integrity_check')->fetchColumn();
if ($integrity !== 'ok') {
    fwrite(STDERR, 'integrity_check failed: ' . $integrity . PHP_EOL);
    exit(2);
}
$violations = $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_NUM);
if (count($violations) > 0) {
    fwrite(STDERR, 'foreign_key_check failed: ' . count($violations) . ' violation(s)' . PHP_EOL);
    exit(3);
}

$counts = [];
foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name") as $row) {
    $quoted = '"' . str_replace('"', '""', $row['name']) . '"';
    $counts[$row['name']] = (int) $pdo->query('SELECT COUNT(*) FROM ' . $quoted)->fetchColumn();
}

$manifestPath = $argv[2] ?? '';
$hasManifest = $manifestPath !== '' && is_file($manifestPath);
if ($hasManifest) {
    $manifest = json_decode((string) file_get_contents($manifestPath), true);
    if (!is_array($manifest)) {
        fwrite(STDERR, 'invalid manifest JSON: ' . $manifestPath . PHP_EOL);
        exit(4);
    }
    if (isset($manifest['integrity_check']) && $manifest['integrity_check'] !== 'ok') {
        fwrite(STDERR, 'manifest records a failed integrity_check' . PHP_EOL);
        exit(5);
    }
    if (isset($manifest['foreign_key_violations']) && (int) $manifest['foreign_key_violations'] !== 0) {
        fwrite(STDERR, 'manifest records foreign key violations' . PHP_EOL);
        exit(6);
    }
    if (isset($manifest['tables']) && is_array($manifest['tables'])) {
        foreach ($manifest['tables'] as $table => $expected) {
            if (!array_key_exists($table, $counts)) {
                fwrite(STDERR, 'manifest table missing after restore: ' . $table . PHP_EOL);
                exit(7);
            }
            if ($counts[$table] !== (int) $expected) {
                fwrite(STDERR, sprintf(
                    'row count mismatch for %s: manifest=%d restored=%d',
                    $table,
                    (int) $expected,
                    $counts[$table]
                ) . PHP_EOL);
                exit(8);
            }
        }
    }
    if (isset($manifest['total_rows']) && array_sum($counts) !== (int) $manifest['total_rows']) {
        fwrite(STDERR, 'total row count mismatch: manifest=' . (int) $manifest['total_rows'] . ' restored=' . array_sum($counts) . PHP_EOL);
        exit(9);
    }
} else {
    fwrite(STDERR, 'WARN: manifest not found; row-count drill skipped: ' . ($manifestPath === '' ? '(none)' : $manifestPath) . PHP_EOL);
}

echo 'ok integrity=ok foreign_keys=0 tables=' . count($counts) . ' rows=' . array_sum($counts) . ' manifest=' . ($hasManifest ? 'yes' : 'no') . PHP_EOL;
PHP
)" -- "$db" "$manifest" || die "verification failed: $db"
}

# Consistent snapshot of an existing host database (never a raw cp).
snapshot_to() {
    local db="$1" out="$2"

    php -r "$(cat <<'PHP'
if (is_file($argv[2])) {
    @unlink($argv[2]);
}
try {
    $pdo = new PDO('sqlite:' . $argv[1], null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, 'cannot open target: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
$pdo->exec('PRAGMA busy_timeout = 5000');
$pdo->exec('VACUUM INTO ' . $pdo->quote($argv[2]));
PHP
)" -- "$db" "$out" || die "could not snapshot target database: $db"
}

# Best-effort writer probe. BEGIN EXCLUSIVE fails fast when a writer holds the
# database; this complements, but does not replace, stopping the stack.
check_writers() {
    local db="$1"

    php -r "$(cat <<'PHP'
try {
    $pdo = new PDO('sqlite:' . $argv[1], null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 0,
    ]);
    $pdo->exec('PRAGMA busy_timeout = 0');
    $pdo->exec('BEGIN EXCLUSIVE');
    $pdo->exec('ROLLBACK');
} catch (Throwable $e) {
    fwrite(STDERR, 'database is locked by an active writer: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
PHP
)" -- "$db" >/dev/null || die "target is locked; stop app, worker, scheduler, and mining-worker first"
}

parse_target "$@"

[[ -f "$BACKUP_FILE" ]] || die "backup not found: $BACKUP_FILE"
[[ -s "$BACKUP_FILE" ]] || die "backup is empty: $BACKUP_FILE"

TS="$(date -u +%Y%m%dT%H%M%SZ)"
DECRYPTED_TMP=""
DECRYPTED_MANIFEST=""
MANIFEST_COPY=""
SAFE=""
SAFE_PART=""
TARGET_PART=""

cleanup() {
    rm -f "${DECRYPTED_TMP:-}" "${DECRYPTED_MANIFEST:-}" "${MANIFEST_COPY:-}" "${SAFE_PART:-}" "${TARGET_PART:-}" 2>/dev/null || true
}
trap cleanup EXIT

MANIFEST="$BACKUP_FILE.manifest.json"
[[ -f "$MANIFEST" ]] || MANIFEST=""

# --- checksum of the artifact (ciphertext when encrypted) --------------------
CHECKSUM_OK=0
if [[ -f "$BACKUP_FILE.sha256" ]]; then
    if ! CHECK_OUT="$(cd "$(dirname "$BACKUP_FILE")" && sha256sum -c "$(basename "$BACKUP_FILE").sha256" 2>&1)"; then
        die "checksum verification failed: $CHECK_OUT"
    fi
    CHECKSUM_OK=1
    log "checksum=ok sidecar=$(basename "$BACKUP_FILE").sha256"
fi

if [[ -n "$MANIFEST" ]] && have_php; then
    MANIFEST_SHA="$(manifest_field "$MANIFEST" sha256)" || die "could not read manifest sha256"
    if [[ -n "$MANIFEST_SHA" ]]; then
        [[ "$MANIFEST_SHA" =~ ^[0-9a-f]{64}$ ]] || die "manifest sha256 is not a SHA-256 digest"
        ACTUAL_SHA="$(sha256sum "$BACKUP_FILE" | cut -d' ' -f1)"
        [[ "$ACTUAL_SHA" == "$MANIFEST_SHA" ]] || die "checksum mismatch: manifest=$MANIFEST_SHA actual=$ACTUAL_SHA"
        CHECKSUM_OK=1
        [[ -f "$BACKUP_FILE.sha256" ]] || log "checksum=ok source=$(basename "$MANIFEST")"
    fi
fi

if [[ "$CHECKSUM_OK" == 0 ]]; then
    [[ -n "$MANIFEST" ]] || die "no .sha256 sidecar or manifest found; refusing to restore an unverified backup"
    MANIFEST_SHA="$(manifest_field "$MANIFEST" sha256)" || die "could not read manifest sha256"
    [[ -n "$MANIFEST_SHA" ]] || die "manifest has no sha256; refusing to restore an unverified backup"
    [[ "$MANIFEST_SHA" =~ ^[0-9a-f]{64}$ ]] || die "manifest sha256 is not a SHA-256 digest"
    ACTUAL_SHA="$(sha256sum "$BACKUP_FILE" | cut -d' ' -f1)"
    [[ "$ACTUAL_SHA" == "$MANIFEST_SHA" ]] || die "checksum mismatch: manifest=$MANIFEST_SHA actual=$ACTUAL_SHA"
    CHECKSUM_OK=1
    log "checksum=ok source=$(basename "$MANIFEST")"
fi

# --- decrypt before verification --------------------------------------------
ENCRYPTION="none"
case "$BACKUP_FILE" in
    *.age) ENCRYPTION="age" ;;
    *.gpg|*.pgp) ENCRYPTION="gpg" ;;
esac
case "$RESTORE_DECRYPT" in
    auto) ;;
    none) ENCRYPTION="none" ;;
    age|gpg) ENCRYPTION="$RESTORE_DECRYPT" ;;
    *) die "RESTORE_DECRYPT must be auto|none|age|gpg" ;;
esac

RESTORE_SRC="$BACKUP_FILE"
RESTORE_MANIFEST="$MANIFEST"

if [[ "$ENCRYPTION" != "none" ]]; then
    mkdir -p "$BACKUP_DIR"
    DECRYPTED_TMP="$BACKUP_DIR/.restore-sqlite-${TS}-$$.sqlite"
    log "decrypting artifact encryption=$ENCRYPTION"

    if [[ "$ENCRYPTION" == "age" ]]; then
        command -v age >/dev/null 2>&1 || die "age is required to decrypt $BACKUP_FILE"
        AGE_ARGS=(--decrypt --output "$DECRYPTED_TMP")
        if [[ -n "$AGE_IDENTITY_FILE" ]]; then
            AGE_ARGS=(--decrypt --identity "$AGE_IDENTITY_FILE" --output "$DECRYPTED_TMP")
        fi
        age "${AGE_ARGS[@]}" "$BACKUP_FILE" || die "age decryption failed"
    else
        command -v gpg >/dev/null 2>&1 || die "gpg is required to decrypt $BACKUP_FILE"
        GPG_ARGS=(--batch --quiet --yes --output "$DECRYPTED_TMP" --decrypt)
        if [[ -n "$GPG_HOMEDIR" ]]; then
            GPG_ARGS=(--homedir "$GPG_HOMEDIR" "${GPG_ARGS[@]}")
        fi
        gpg "${GPG_ARGS[@]}" "$BACKUP_FILE" || die "gpg decryption failed"
    fi

    [[ -s "$DECRYPTED_TMP" ]] || die "decryption produced an empty file"
    chmod 600 "$DECRYPTED_TMP" 2>/dev/null || true

    if [[ -n "$MANIFEST" ]] && have_php; then
        PLAINTEXT_SHA="$(manifest_field "$MANIFEST" plaintext_sha256)" || die "could not read manifest plaintext_sha256"
        if [[ -n "$PLAINTEXT_SHA" ]]; then
            [[ "$PLAINTEXT_SHA" =~ ^[0-9a-f]{64}$ ]] || die "manifest plaintext_sha256 is not a SHA-256 digest"
            ACTUAL_PLAIN="$(sha256sum "$DECRYPTED_TMP" | cut -d' ' -f1)"
            [[ "$ACTUAL_PLAIN" == "$PLAINTEXT_SHA" ]] || die "decrypted snapshot checksum mismatch"
            log "plaintext checksum=ok"
        else
            log "WARN: manifest has no plaintext_sha256; decrypted bytes covered by integrity check only"
        fi
    fi

    if [[ -n "$MANIFEST" ]]; then
        DECRYPTED_MANIFEST="$DECRYPTED_TMP.manifest.json"
        cp "$MANIFEST" "$DECRYPTED_MANIFEST"
        RESTORE_MANIFEST="$DECRYPTED_MANIFEST"
    fi
    RESTORE_SRC="$DECRYPTED_TMP"
fi

[[ "$(head -c 16 "$RESTORE_SRC" | tr -d '\0')" == "SQLite format 3" ]] || die "not a SQLite database: $RESTORE_SRC"

if [[ -z "$SQLITE_VOLUME" ]]; then
    have_php || die "host restore requires php with pdo_sqlite for integrity/FK/row-count verification"
fi

log "verifying backup before touching the target"
VERIFY_OUT="$(verify_snapshot "$RESTORE_SRC" "$RESTORE_MANIFEST")"
log "$VERIFY_OUT"

if [[ -n "$SQLITE_VOLUME" ]]; then
    # ---------------------------------------------------------------- volume
    command -v docker >/dev/null 2>&1 || die "docker not found"
    docker volume inspect "$SQLITE_VOLUME" >/dev/null 2>&1 || die "volume not found: $SQLITE_VOLUME"

    RUNNING="$(docker ps -q --filter "volume=$SQLITE_VOLUME" || true)"
    [[ -z "$RUNNING" ]] || die "volume is in use by a running container; stop the stack first (docker compose ... stop app worker scheduler mining-worker datamining)"

    [[ "$FORCE" == "1" ]] || die "volume mode requires --force (stop the stack first)"

    mkdir -p "$BACKUP_DIR"
    SAFE_NAME="pre-restore-sqlite-${TS}-$$.sqlite"

    MANIFEST_BASENAME=""
    if [[ -n "$RESTORE_MANIFEST" && -f "$RESTORE_MANIFEST" ]]; then
        MANIFEST_COPY="$BACKUP_DIR/.restore-manifest-${TS}-$$.json"
        cp "$RESTORE_MANIFEST" "$MANIFEST_COPY"
        chmod 600 "$MANIFEST_COPY" 2>/dev/null || true
        MANIFEST_BASENAME="$(basename "$MANIFEST_COPY")"
    fi

    SOURCE_DIR="$(cd "$(dirname "$RESTORE_SRC")" && pwd)"
    BACKUP_ABS_DIR="$(cd "$BACKUP_DIR" && pwd)"

    # Avoid mounting the same host directory twice (which happens when an
    # encrypted artifact is decrypted into BACKUP_DIR).
    SOURCE_ROOT="/backup"
    MOUNTS=(-v "$BACKUP_ABS_DIR:/safety")
    if [[ "$SOURCE_DIR" != "$BACKUP_ABS_DIR" ]]; then
        MOUNTS=(-v "$SOURCE_DIR:/backup:ro" "${MOUNTS[@]}")
    else
        SOURCE_ROOT="/safety"
    fi

    log "mode=volume volume=$SQLITE_VOLUME target=$SQLITE_VOLUME_PATH"
    docker run --rm \
        "${MOUNTS[@]}" \
        --entrypoint php \
        "$LITE_IMAGE" -r "$(cat <<'PHP'
$fail = function (string $message): void {
    fwrite(STDERR, $message . PHP_EOL);
    exit(1);
};

$src = rtrim($argv[6] ?? '/backup', '/') . '/' . $argv[1];
$manifestName = $argv[2] ?? '';
$manifestPath = $manifestName === '' ? '' : '/safety/' . $manifestName;
$dst = '/data/' . $argv[3];
$safety = '/safety/' . $argv[4];
$uid = (int) ($argv[5] ?? 82);

if (!is_file($src)) {
    $fail('backup missing inside helper: ' . $src);
}

$verify = function (string $db) use ($manifestPath, $fail): array {
    try {
        $pdo = new PDO('sqlite:' . $db, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ]);
    } catch (Throwable $e) {
        $fail('cannot open database: ' . $e->getMessage());
    }
    $pdo->exec('PRAGMA busy_timeout = 5000');

    $integrity = (string) $pdo->query('PRAGMA integrity_check')->fetchColumn();
    if ($integrity !== 'ok') {
        $fail('integrity_check failed: ' . $integrity);
    }
    $violations = $pdo->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_NUM);
    if (count($violations) > 0) {
        $fail('foreign_key_check failed: ' . count($violations) . ' violation(s)');
    }

    $counts = [];
    foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name") as $row) {
        $quoted = '"' . str_replace('"', '""', $row['name']) . '"';
        $counts[$row['name']] = (int) $pdo->query('SELECT COUNT(*) FROM ' . $quoted)->fetchColumn();
    }

    if ($manifestPath !== '' && is_file($manifestPath)) {
        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        if (!is_array($manifest)) {
            $fail('invalid manifest JSON: ' . $manifestPath);
        }
        if (isset($manifest['tables']) && is_array($manifest['tables'])) {
            foreach ($manifest['tables'] as $table => $expected) {
                if (!array_key_exists($table, $counts)) {
                    $fail('manifest table missing after restore: ' . $table);
                }
                if ($counts[$table] !== (int) $expected) {
                    $fail(sprintf('row count mismatch for %s: manifest=%d restored=%d', $table, (int) $expected, $counts[$table]));
                }
            }
        }
        if (isset($manifest['total_rows']) && array_sum($counts) !== (int) $manifest['total_rows']) {
            $fail('total row count mismatch: manifest=' . (int) $manifest['total_rows'] . ' restored=' . array_sum($counts));
        }
    } else {
        fwrite(STDERR, 'WARN: manifest not found; row-count drill skipped' . PHP_EOL);
    }

    return $counts;
};

$verify($src);

if (is_file($dst)) {
    if (is_file($safety)) {
        @unlink($safety);
    }
    try {
        $current = new PDO('sqlite:' . $dst, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        $current->exec('PRAGMA busy_timeout = 5000');
        $current->exec('VACUUM INTO ' . $current->quote($safety));
        $current = null;

        $check = new PDO('sqlite:' . $safety, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        if ((string) $check->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') {
            $fail('pre-restore snapshot failed integrity_check');
        }
        if (count($check->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_NUM)) > 0) {
            $fail('pre-restore snapshot failed foreign_key_check');
        }
        $check = null;
        @chmod($safety, 0664);
        @chown($safety, $uid);
        @chgrp($safety, $uid);
    } catch (Throwable $e) {
        $fail('could not write pre-restore snapshot: ' . $e->getMessage());
    }
}

@unlink($dst . '-wal');
@unlink($dst . '-shm');

$part = $dst . '.restore-part-' . getmypid();
if (is_file($part)) {
    @unlink($part);
}

if (!@mkdir(dirname($dst), 0775, true) && !is_dir(dirname($dst))) {
    $fail('could not create target directory: ' . dirname($dst));
}
if (!copy($src, $part)) {
    @unlink($part);
    $fail('could not stage restored database');
}
@chmod($part, 0664);
@chown($part, $uid);
@chgrp($part, $uid);

// Stage first, rename last: a copy failure leaves the old target untouched.
if (!@rename($part, $dst)) {
    @unlink($part);
    $fail('could not move restored database into place');
}
@chmod($dst, 0664);
@chown($dst, $uid);
@chgrp($dst, $uid);

$counts = $verify($dst);
echo 'ok tables=' . count($counts) . ' rows=' . array_sum($counts) . ' safety=' . (is_file($safety) ? basename($safety) : 'none') . PHP_EOL;
PHP
)" -- "$(basename "$RESTORE_SRC")" "$MANIFEST_BASENAME" "$SQLITE_VOLUME_PATH" "$SAFE_NAME" "$SQLITE_OWNER_UID" "$SOURCE_ROOT" \
        || die "volume restore failed"

    if [[ -f "$BACKUP_DIR/$SAFE_NAME" ]]; then
        (cd "$BACKUP_DIR" && sha256sum "$SAFE_NAME" > "$SAFE_NAME.sha256") || die "could not checksum pre-restore snapshot"
        log "safety copy: $BACKUP_DIR/$SAFE_NAME"
    fi
    log "ok restored volume=$SQLITE_VOLUME path=$SQLITE_VOLUME_PATH"
    log "next: start the stack and run 'php artisan migrate --force' if the snapshot is older"
    log "verify on the VPS: sqlite3 /data/database.sqlite \"PRAGMA integrity_check; PRAGMA foreign_key_check;\""
    exit 0
fi

# ---------------------------------------------------------------------- host
if [[ -e "$TARGET" ]]; then
    [[ -f "$TARGET" ]] || die "target is not a regular file: $TARGET"
    [[ "$FORCE" == "1" ]] || die "target exists: $TARGET (use --force; a pre-restore snapshot is written automatically)"

    TARGET_ABS="$(cd "$(dirname "$TARGET")" && pwd)/$(basename "$TARGET")"
    BACKUP_ABS="$(cd "$(dirname "$BACKUP_FILE")" && pwd)/$(basename "$BACKUP_FILE")"
    [[ "$TARGET_ABS" != "$BACKUP_ABS" ]] || die "target is the backup artifact itself; refusing to overwrite the backup"

    if [[ -f "$TARGET-wal" && -s "$TARGET-wal" ]]; then
        log "WARN: target has a non-empty -wal; writers may still be active. The pre-restore snapshot uses VACUUM INTO, but stop the stack first."
    fi

    if [[ "$RESTORE_SKIP_LOCK_CHECK" != "1" ]]; then
        check_writers "$TARGET"
        log "lock=free target=$TARGET"
    else
        log "WARN: RESTORE_SKIP_LOCK_CHECK=1; writer probe skipped (operator confirms stack is stopped)"
    fi

    mkdir -p "$BACKUP_DIR"
    SAFE_NAME="pre-restore-sqlite-${TS}-$$.sqlite"
    SAFE="$BACKUP_DIR/$SAFE_NAME"
    SAFE_PART="$SAFE.part"

    log "writing pre-restore snapshot: $SAFE"
    snapshot_to "$TARGET" "$SAFE_PART"
    verify_snapshot "$SAFE_PART" "" >/dev/null || die "pre-restore snapshot failed verification; refusing to overwrite $TARGET"
    mv "$SAFE_PART" "$SAFE"
    (cd "$BACKUP_DIR" && sha256sum "$SAFE_NAME" > "$SAFE_NAME.sha256") || die "could not checksum pre-restore snapshot"
    chmod 600 "$SAFE" "$SAFE.sha256" 2>/dev/null || true
    log "safety copy: $SAFE"
else
    log "target does not exist; --force not required: $TARGET"
fi

mkdir -p "$(dirname "$TARGET")"
TARGET_PART="$TARGET.restore-part-$$"
# The source is a verified, static backup artifact, not a live database.
cp "$RESTORE_SRC" "$TARGET_PART" || die "could not stage restored database"
chmod 664 "$TARGET_PART" 2>/dev/null || true
rm -f "$TARGET-wal" "$TARGET-shm"
mv "$TARGET_PART" "$TARGET" || die "could not move restored database into place"
chmod 664 "$TARGET" 2>/dev/null || true

log "verifying restored target: $TARGET"
POST_OUT="$(verify_snapshot "$TARGET" "$RESTORE_MANIFEST")" \
    || die "post-restore verification failed; pre-restore snapshot: ${SAFE:-none}"
log "$POST_OUT"

log "ok restored target=$TARGET"
log "verified: checksum, integrity_check, foreign_key_check, row counts match manifest=$([[ -n "$RESTORE_MANIFEST" ]] && basename "$RESTORE_MANIFEST" || echo none)"
log "next: start the stack and run 'php artisan migrate --force' if the snapshot is older than the current schema"
