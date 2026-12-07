#!/usr/bin/env bash
#
# Consistent online SQLite snapshot + SHA-256 sidecar + JSON manifest.
#
# WHY NOT cp:
#   The database runs in WAL mode. Copying database.sqlite while a writer is
#   active can miss committed pages that still live in database.sqlite-wal.
#   This script uses SQLite's online backup API instead: `sqlite3 .backup`
#   (cli engine) or `VACUUM INTO` (php engine / container). A raw cp of a live
#   database is never a valid backup.
#
# Modes:
#   host       SQLITE_DB_PATH (or DB_DATABASE) points at a SQLite file.
#   container  SQLITE_CONTAINER is a running container with pdo_sqlite; the
#              snapshot runs inside it via PHP VACUUM INTO and is copied out
#              with docker cp. The destination volume is never touched.
#
# VPS usage (P5-06):
#   SQLITE_DB_PATH=/data/database.sqlite BACKUP_DIR=/srv/minepos/backups \
#       ./scripts/backup-sqlite.sh
#   SQLITE_CONTAINER="$(docker compose ps -q app)" \
#   SQLITE_CONTAINER_PATH=/data/database.sqlite \
#   BACKUP_DIR=/srv/minepos/backups ./scripts/backup-sqlite.sh
#
# Output (one timestamp, three files):
#   sqlite-<db>-<ts>.sqlite[.age|.gpg]                 verified snapshot
#   sqlite-<db>-<ts>.sqlite[.age|.gpg].sha256          SHA-256 of the artifact
#   sqlite-<db>-<ts>.sqlite[.age|.gpg].manifest.json   row counts + integrity
#
# Environment:
#   SQLITE_DB_PATH         host database file (fallback: DB_DATABASE)
#   DB_DATABASE            Laravel database setting; used when SQLITE_DB_PATH
#                          is unset or empty
#   BACKUP_DIR             output directory (default: storage/backups; on the
#                          VPS use /srv/minepos/backups or /backups)
#   SQLITE_CONTAINER       running container id/name (container mode)
#   SQLITE_CONTAINER_PATH  database path inside the container
#                          (default: /data/database.sqlite)
#   SQLITE_BACKUP_ENGINE   auto|cli|php for host mode (default: auto; uses
#                          sqlite3 when present, otherwise php pdo_sqlite)
#   AGE_RECIPIENT          age recipient/public key; encrypts the snapshot
#   GPG_RECIPIENT          gpg recipient; encrypts the snapshot (age wins)
#   BACKUP_RETENTION_DAYS  optional prune-age hint at the end (nothing is
#                          deleted by this script)
#
# Host mode requires `php` with pdo_sqlite for snapshot verification and
# manifest generation (older hosts may additionally use sqlite3). Container
# mode only requires docker + sha256sum + sed on the host.
#
# Retention: keep at least 7 daily, 4 weekly, and 12 monthly copies. Copy every
# artifact, its .sha256, and its .manifest.json offsite (NAS/S3/B2). This script
# never deletes old backups; pruning is an explicit operator/cron decision.
#
# Exit status: 0 only after the snapshot, sidecar, and manifest all exist and
# pass integrity_check + foreign_key_check. Any failure exits non-zero.
set -euo pipefail

umask 077

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$REPO_ROOT"

BACKUP_DIR="${BACKUP_DIR:-storage/backups}"
SQLITE_DB_PATH="${SQLITE_DB_PATH:-${DB_DATABASE:-database/database.sqlite}}"
SQLITE_CONTAINER="${SQLITE_CONTAINER:-}"
SQLITE_CONTAINER_PATH="${SQLITE_CONTAINER_PATH:-/data/database.sqlite}"
SQLITE_BACKUP_ENGINE="${SQLITE_BACKUP_ENGINE:-auto}"
AGE_RECIPIENT="${AGE_RECIPIENT:-}"
GPG_RECIPIENT="${GPG_RECIPIENT:-}"
BACKUP_RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-}"

log() { printf '[backup-sqlite] %s\n' "$*" >&2; }
die() { log "ERROR: $*"; exit 1; }

have_php() {
    command -v php >/dev/null 2>&1 || return 1
    php -r 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);' >/dev/null 2>&1
}

[[ "$SQLITE_DB_PATH" != ":memory:" ]] || die "cannot back up an in-memory database"

command -v sha256sum >/dev/null 2>&1 || die "sha256sum is required"
command -v sed >/dev/null 2>&1 || die "sed is required"

TMP=""
TMP_ENC=""
ARTIFACT_TMP=""
MANIFEST_TMP=""
SHA_TMP=""
TMP_CONTAINER=""
TMP_CONTAINER_MANIFEST=""
CONTAINER_METRICS=""
ENGINE_LABEL=""
SOURCE_LABEL="$SQLITE_DB_PATH"

cleanup() {
    rm -f "${TMP:-}" "${TMP_ENC:-}" "${ARTIFACT_TMP:-}" "${MANIFEST_TMP:-}" "${SHA_TMP:-}" "${CONTAINER_METRICS:-}" 2>/dev/null || true
    if [[ -n "${SQLITE_CONTAINER:-}" && -n "${TMP_CONTAINER:-}" ]] && command -v docker >/dev/null 2>&1; then
        docker exec "$SQLITE_CONTAINER" rm -f "$TMP_CONTAINER" "$TMP_CONTAINER_MANIFEST" >/dev/null 2>&1 || true
    fi
}
trap cleanup EXIT

# Verify that a SQLite file is readable, clean, and has no FK violations.
# Prints a one-line summary used in the log; exits non-zero on any failure.
verify_snapshot() {
    local db="$1"

    php -r "$(cat <<'PHP'
try {
    $pdo = new PDO('sqlite:' . $argv[1], null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, 'cannot open snapshot: ' . $e->getMessage() . PHP_EOL);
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

$tables = 0;
$rows = 0;
$result = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name");
foreach ($result as $row) {
    $quoted = '"' . str_replace('"', '""', $row['name']) . '"';
    $rows += (int) $pdo->query('SELECT COUNT(*) FROM ' . $quoted)->fetchColumn();
    $tables++;
}

echo 'ok integrity=ok foreign_keys=0 tables=' . $tables . ' rows=' . $rows . PHP_EOL;
PHP
)" -- "$db" || die "snapshot verification failed: $db"
}

# Write the JSON manifest from the verified snapshot. The manifest is the
# restore drill contract: table -> row count, integrity, and FK status.
write_manifest() {
    local db="$1" out="$2" source="$3" file="$4" sha="$5" bytes="$6" plain_sha="$7" plain_bytes="$8" engine="$9" encryption="${10}"

    php -r "$(cat <<'PHP'
try {
    $pdo = new PDO('sqlite:' . $argv[1], null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
    ]);
} catch (Throwable $e) {
    fwrite(STDERR, 'cannot open snapshot: ' . $e->getMessage() . PHP_EOL);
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

$tables = [];
foreach ($pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name") as $row) {
    $quoted = '"' . str_replace('"', '""', $row['name']) . '"';
    $tables[$row['name']] = (int) $pdo->query('SELECT COUNT(*) FROM ' . $quoted)->fetchColumn();
}

$manifest = [
    'manifest_version' => 1,
    'tool' => 'scripts/backup-sqlite.sh',
    'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
    'source' => $argv[3],
    'file' => $argv[4],
    'sha256' => $argv[5],
    'bytes' => (int) $argv[6],
    'plaintext_sha256' => $argv[7],
    'plaintext_bytes' => (int) $argv[8],
    'engine' => $argv[9],
    'encryption' => $argv[10],
    'integrity_check' => $integrity,
    'foreign_key_violations' => 0,
    'tables' => (object) $tables,
    'total_rows' => array_sum($tables),
];

$json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
if ($json === false || file_put_contents($argv[2], $json . PHP_EOL) === false) {
    fwrite(STDERR, 'could not write manifest: ' . $argv[2] . PHP_EOL);
    exit(4);
}
if (!is_array(json_decode((string) file_get_contents($argv[2]), true))) {
    fwrite(STDERR, 'manifest is not valid JSON: ' . $argv[2] . PHP_EOL);
    exit(5);
}
PHP
)" -- "$db" "$out" "$source" "$file" "$sha" "$bytes" "$plain_sha" "$plain_bytes" "$engine" "$encryption" \
        || die "could not write manifest"
}

mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR" 2>/dev/null || true

BASE="$(basename "${SQLITE_DB_PATH%.sqlite}")"
BASE="${BASE//[^A-Za-z0-9._-]/_}"
[[ -n "$BASE" ]] || BASE="database"

TS="$(date -u +%Y%m%dT%H%M%SZ)"
TMP="$BACKUP_DIR/.sqlite-${BASE}-${TS}-$$.part"
MANIFEST_TMP="$BACKUP_DIR/.sqlite-${BASE}-${TS}-$$.manifest.part"
SHA_TMP="$BACKUP_DIR/.sqlite-${BASE}-${TS}-$$.sha256.part"

if [[ -n "$SQLITE_CONTAINER" ]]; then
    command -v docker >/dev/null 2>&1 || die "docker is required for container mode"
    docker inspect "$SQLITE_CONTAINER" >/dev/null 2>&1 || die "container not found: $SQLITE_CONTAINER"
    docker exec "$SQLITE_CONTAINER" php -r 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);' >/dev/null 2>&1 \
        || die "container PHP lacks pdo_sqlite: $SQLITE_CONTAINER"

    ENGINE_LABEL="container-php"
    SOURCE_LABEL="$SQLITE_CONTAINER_PATH"
    TMP_CONTAINER="/tmp/minepos-backup-${TS}-$$.sqlite"
    TMP_CONTAINER_MANIFEST="/tmp/minepos-backup-${TS}-$$.manifest.json"

    log "mode=container container=$SQLITE_CONTAINER source=$SQLITE_CONTAINER_PATH"
    docker exec -i "$SQLITE_CONTAINER" php -r "$(cat <<'PHP'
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
$pdo->exec('VACUUM INTO ' . $pdo->quote($argv[2]));
$pdo = null;

$copy = new PDO('sqlite:' . $argv[2], null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_TIMEOUT => 5,
]);
$copy->exec('PRAGMA busy_timeout = 5000');
$integrity = (string) $copy->query('PRAGMA integrity_check')->fetchColumn();
if ($integrity !== 'ok') {
    fwrite(STDERR, 'integrity_check failed: ' . $integrity . PHP_EOL);
    exit(2);
}
$violations = $copy->query('PRAGMA foreign_key_check')->fetchAll(PDO::FETCH_NUM);
if (count($violations) > 0) {
    fwrite(STDERR, 'foreign_key_check failed: ' . count($violations) . ' violation(s)' . PHP_EOL);
    exit(3);
}
$tables = [];
foreach ($copy->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name") as $row) {
    $quoted = '"' . str_replace('"', '""', $row['name']) . '"';
    $tables[$row['name']] = (int) $copy->query('SELECT COUNT(*) FROM ' . $quoted)->fetchColumn();
}

$manifest = [
    'manifest_version' => 1,
    'tool' => 'scripts/backup-sqlite.sh',
    'created_at' => gmdate('Y-m-d\TH:i:s\Z'),
    'source' => $argv[4],
    'file' => '__ARTIFACT__',
    'sha256' => '__SHA256__',
    'bytes' => __BYTES__,
    'plaintext_sha256' => '__PLAINTEXT_SHA256__',
    'plaintext_bytes' => __PLAINTEXT_BYTES__,
    'engine' => 'container-php',
    'encryption' => '__ENCRYPTION__',
    'integrity_check' => $integrity,
    'foreign_key_violations' => 0,
    'tables' => (object) $tables,
    'total_rows' => array_sum($tables),
];
$json = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
if ($json === false || file_put_contents($argv[3], $json . PHP_EOL) === false) {
    fwrite(STDERR, 'could not write container manifest' . PHP_EOL);
    exit(4);
}
PHP
)" -- "$SQLITE_CONTAINER_PATH" "$TMP_CONTAINER" "$TMP_CONTAINER_MANIFEST" "$SQLITE_CONTAINER_PATH" \
        || die "container snapshot failed"

    docker cp "$SQLITE_CONTAINER:$TMP_CONTAINER" "$TMP" >/dev/null || die "docker cp of snapshot failed"
    CONTAINER_METRICS="$TMP.manifest.json"
    docker cp "$SQLITE_CONTAINER:$TMP_CONTAINER_MANIFEST" "$CONTAINER_METRICS" >/dev/null \
        || die "docker cp of manifest failed"
else
    [[ -f "$SQLITE_DB_PATH" ]] || die "database file not found: $SQLITE_DB_PATH"
    have_php || die "host mode requires php with pdo_sqlite for verification/manifest (or use SQLITE_CONTAINER)"

    case "$SQLITE_BACKUP_ENGINE" in
        auto)
            if command -v sqlite3 >/dev/null 2>&1; then ENGINE_LABEL="sqlite3"; else ENGINE_LABEL="php"; fi
            ;;
        cli)
            command -v sqlite3 >/dev/null 2>&1 || die "SQLITE_BACKUP_ENGINE=cli but sqlite3 was not found"
            ENGINE_LABEL="sqlite3"
            ;;
        php)
            ENGINE_LABEL="php"
            ;;
        *)
            die "unknown SQLITE_BACKUP_ENGINE: $SQLITE_BACKUP_ENGINE (use auto|cli|php)"
            ;;
    esac

    log "mode=host source=$SQLITE_DB_PATH engine=$ENGINE_LABEL"

    if [[ "$ENGINE_LABEL" == "sqlite3" ]]; then
        sqlite3 -cmd ".timeout 5000" "$SQLITE_DB_PATH" ".backup \"$TMP\"" \
            || die "sqlite3 .backup failed"
    else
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
$pdo->exec('VACUUM INTO ' . $pdo->quote($argv[2]));
PHP
)" -- "$SQLITE_DB_PATH" "$TMP" || die "php VACUUM INTO failed"
    fi
fi

[[ -s "$TMP" ]] || die "snapshot is empty"
[[ "$(head -c 16 "$TMP" | tr -d '\0')" == "SQLite format 3" ]] || die "snapshot is not a SQLite database"

log "verifying snapshot (integrity_check + foreign_key_check)"
VERIFY_OUT="$(verify_snapshot "$TMP")"
log "$VERIFY_OUT"

PLAIN_SHA="$(sha256sum "$TMP" | cut -d' ' -f1)"
PLAIN_BYTES="$(wc -c < "$TMP" | tr -d ' ')"
ENCRYPTION="none"
EXT=""
ARTIFACT_TMP="$TMP"

if [[ -n "$AGE_RECIPIENT" ]]; then
    command -v age >/dev/null 2>&1 || die "AGE_RECIPIENT is set but age is not installed"
    TMP_ENC="$TMP.age.part"
    age --encrypt --recipient "$AGE_RECIPIENT" --output "$TMP_ENC" "$TMP" \
        || die "age encryption failed"
    ARTIFACT_TMP="$TMP_ENC"
    ENCRYPTION="age"
    EXT=".age"
elif [[ -n "$GPG_RECIPIENT" ]]; then
    command -v gpg >/dev/null 2>&1 || die "GPG_RECIPIENT is set but gpg is not installed"
    TMP_ENC="$TMP.gpg.part"
    gpg --batch --yes --trust-model always --recipient "$GPG_RECIPIENT" \
        --output "$TMP_ENC" --encrypt "$TMP" || die "gpg encryption failed"
    ARTIFACT_TMP="$TMP_ENC"
    ENCRYPTION="gpg"
    EXT=".gpg"
fi

[[ -s "$ARTIFACT_TMP" ]] || die "backup artifact is empty"

NAME="sqlite-${BASE}-${TS}.sqlite${EXT}"
OUT="$BACKUP_DIR/$NAME"
[[ ! -e "$OUT" ]] || die "snapshot already exists: $OUT (retry in one second)"

SHA="$(sha256sum "$ARTIFACT_TMP" | cut -d' ' -f1)"
BYTES="$(wc -c < "$ARTIFACT_TMP" | tr -d ' ')"

if [[ -n "$SQLITE_CONTAINER" && ! -n "$CONTAINER_METRICS" ]]; then
    die "internal error: container manifest missing"
fi

if have_php; then
    write_manifest "$TMP" "$MANIFEST_TMP" "$SOURCE_LABEL" \
        "$NAME" "$SHA" "$BYTES" "$PLAIN_SHA" "$PLAIN_BYTES" "$ENGINE_LABEL" "$ENCRYPTION"
else
    # Container mode on a host without php: fill the placeholders produced by
    # the container's verified manifest. sed values contain no shell metacharacters.
    [[ -f "$CONTAINER_METRICS" ]] || die "container manifest missing and host php unavailable"
    sed \
        -e "s|__ARTIFACT__|$NAME|g" \
        -e "s|__SHA256__|$SHA|g" \
        -e "s|__BYTES__|$BYTES|g" \
        -e "s|__PLAINTEXT_SHA256__|$PLAIN_SHA|g" \
        -e "s|__PLAINTEXT_BYTES__|$PLAIN_BYTES|g" \
        -e "s|__ENCRYPTION__|$ENCRYPTION|g" \
        "$CONTAINER_METRICS" > "$MANIFEST_TMP" || die "could not finalize container manifest"
fi

printf '%s  %s\n' "$SHA" "$NAME" > "$SHA_TMP"

mv "$ARTIFACT_TMP" "$OUT"
mv "$MANIFEST_TMP" "$OUT.manifest.json"
mv "$SHA_TMP" "$OUT.sha256"
chmod 600 "$OUT" "$OUT.sha256" "$OUT.manifest.json" 2>/dev/null || true

# All three files exist only after the snapshot, manifest, and checksum were
# written; a failed run exits before publishing.
(cd "$BACKUP_DIR" && sha256sum -c "$NAME.sha256" >/dev/null) || die "published checksum does not verify"

log "ok file=$NAME bytes=$BYTES sha256=$SHA encryption=$ENCRYPTION"
log "retention: keep >=7 daily / 4 weekly / 12 monthly; copy $NAME, $NAME.sha256, and $NAME.manifest.json offsite"
if [[ -n "$BACKUP_RETENTION_DAYS" ]]; then
    log "prune hint (not executed): find \"$BACKUP_DIR\" -maxdepth 1 -name 'sqlite-*.sqlite*' -mtime +$BACKUP_RETENTION_DAYS -print"
fi
log "restore drill: ./scripts/restore-sqlite.sh \"$OUT\" /tmp/minepos-restore.sqlite"
