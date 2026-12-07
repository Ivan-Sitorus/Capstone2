#!/usr/bin/env bash
#
# Roll back a MinePOS VPS deploy (P5-08).
#
# Usage:
#   scripts/rollback-vps.sh --yes [--reason TEXT]
#   scripts/rollback-vps.sh --yes --image-only [--reason TEXT]
#   scripts/rollback-vps.sh --yes --state FILE [--backup FILE] [--image REF]
#   scripts/rollback-vps.sh --yes --image sha256:<id> --image-only
#
# Default mode (full) restores BOTH the previous image recorded by
# scripts/deploy-vps.sh and the pre-deploy SQLite snapshot. Any writes made
# after that snapshot are discarded. The measured downtime and data-loss
# window are written to the host-only state file and the rollback log.
#
# --image-only switches to the previous image without touching data. Use it
# only when the previous release can read the current schema.
#
# Confirmation:
#   Destructive rollback requires --yes or ROLLBACK_CONFIRM=yes.
#
# Optional environment:
#   ROLLBACK_STATE_FILE / --state   state written by deploy-vps.sh
#   --backup FILE                   override the recorded pre-deploy snapshot
#   --image REF                     override the recorded previous image;
#                                   sha256:<id> / repo@sha256:<id> is tagged
#                                   locally for Compose
#   --reason TEXT                   incident/reason recorded in the log
#   COMPOSE_FILE                    override the recorded compose file
#   BACKUP_DIR                      override the recorded backup directory
#   SQLITE_VOLUME                   override the recorded Docker volume
#   SQLITE_VOLUME_PATH              default database.sqlite
#   SQLITE_OWNER_UID                default 82
#   SMOKE_URL                       default http://127.0.0.1:8080/up
#   MINEPOS_APP_PORT                default 8080
#   ROLLBACK_MIGRATE=1              run migrate --force forward after restore
#                                   (only when the snapshot predates the
#                                   previous image's migrations)
#   ROLLBACK_SKIP_DOCTOR=1          skip db:doctor (PRAGMA checks still run)
#   ROLLBACK_MINING=1               include the optional mining profile
#   AGE_IDENTITY_FILE              age identity for .age snapshots
#   GPG_HOMEDIR                    optional gpg home for .gpg snapshots
#   ROLLBACK_WAIT_ATTEMPTS          health/smoke polls (default: 60)
#   ROLLBACK_WAIT_INTERVAL          seconds between polls (default: 2)
#
# Safety:
#   * the snapshot checksum + manifest are verified before anything stops;
#   * the previous image digest is verified before anything stops;
#   * every writer is stopped before the volume restore; a one-shot helper
#     container mounts the named volume, checks integrity/foreign keys/row
#     counts, takes a pre-restore safety snapshot, replaces database.sqlite,
#     and verifies the restored target again;
#   * encrypted .age/.gpg snapshots are decrypted on the host first (age/gpg
#     plus the identity/key is required);
#   * no down/fresh/wipe migration or volume-destroy command is ever run;
#   * the same lock directory as deploy prevents concurrent operations;
#   * every service stays stopped if the restore or post-restore checks fail.
#
# Exit status: 0 only after the previous image, restored snapshot, database
# integrity, service health, and /up smoke all pass.
set -Eeuo pipefail
umask 077

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$REPO_ROOT"

DEPLOY_STATE_DIR="${DEPLOY_STATE_DIR:-$REPO_ROOT/storage/deploy}"
STATE_FILE="${ROLLBACK_STATE_FILE:-$DEPLOY_STATE_DIR/vps-release.env}"
COMPOSE_FILE_ENV="${COMPOSE_FILE:-}"
BACKUP_DIR_ENV="${BACKUP_DIR:-}"
SQLITE_VOLUME_ENV="${SQLITE_VOLUME:-}"
SQLITE_VOLUME_PATH_ENV="${SQLITE_VOLUME_PATH:-}"
SQLITE_OWNER_UID_ENV="${SQLITE_OWNER_UID:-}"
SMOKE_URL_ENV="${SMOKE_URL:-}"
LOG_DIR="${ROLLBACK_LOG_DIR:-${DEPLOY_LOG_DIR:-$REPO_ROOT/storage/logs/deploy}}"
LOCK_DIR="${DEPLOY_LOCK_DIR:-}"
WAIT_ATTEMPTS="${ROLLBACK_WAIT_ATTEMPTS:-60}"
WAIT_INTERVAL="${ROLLBACK_WAIT_INTERVAL:-2}"
TS="$(date -u +%Y%m%dT%H%M%SZ)"
LOG_FILE=""
LOG_FILE_DEFAULT="$LOG_DIR/rollback-$TS.log"
LOCK_HELD=0
CONFIRM=0
IMAGE_ONLY=0
USING_STATE_IMAGE=1
ROLLBACK_BACKUP=""
ROLLBACK_BACKUP_OVERRIDE=0
ROLLBACK_REASON="${ROLLBACK_REASON:-manual rollback}"
TARGET_POS_IMAGE=""
TARGET_IMAGE_TAG=""
TARGET_IMAGE_REF=""
TARGET_IMAGE_DIGEST=""
TARGET_IMAGE_ID=""
COMPOSE_FILE=""
BACKUP_DIR=""
SQLITE_VOLUME=""
SQLITE_VOLUME_PATH=""
SQLITE_OWNER_UID=""
SMOKE_URL=""
MINING_ENABLED="0"
BACKUP_FILE=""
BACKUP_SHA256=""
BACKUP_CREATED_EPOCH=""
ROLLED_BACK_FROM=""
ROLLED_BACK_FROM_ID=""
DOWNTIME_STARTED_AT=""
DOWNTIME_STARTED_EPOCH=""
DOWNTIME_SECONDS=""
DATA_LOSS_WINDOW_SECONDS=""
ROLLBACK_STARTED_AT=""
FINISHED_AT=""
DEPLOYED_AT=""
SOURCE_FILE=""
MANIFEST_NAME=""
SOURCE_DIR=""
SAFETY_NAME=""
CLEANUP_FILES=()

log() {
    if [[ -n "${LOG_FILE:-}" ]]; then
        printf '[rollback-vps] %s\n' "$*" | tee -a "$LOG_FILE" >&2
    else
        printf '[rollback-vps] %s\n' "$*" >&2
    fi
}

die() {
    log "ERROR: $*"
    exit 1
}

run() {
    log "+ $(printf '%q ' "$@")"
    "$@" 2>&1 | tee -a "$LOG_FILE"
    return "${PIPESTATUS[0]}"
}

usage() {
    sed -n '2,/^set -Eeuo pipefail$/p' "${BASH_SOURCE[0]}" \
        | sed -e 's/^# \{0,1\}//' -e '/^set -Eeuo pipefail$/d'
}

state_get() {
    local key="$1" file="${2:-${STATE_FILE:-}}"
    [[ -n "$file" && -f "$file" ]] || return 1
    sed -n "s/^${key}=//p" "$file" | tail -n 1
}

parse_image_ref() {
    local ref="$1"
    PARSED_POS_IMAGE=""
    PARSED_IMAGE_TAG=""
    PARSED_IMAGE_DIGEST=""
    if [[ "$ref" == *@sha256:* ]]; then
        PARSED_POS_IMAGE="${ref%%@*}"
        PARSED_IMAGE_DIGEST="${ref#*@}"
    elif [[ "${ref##*/}" == *:* ]]; then
        PARSED_POS_IMAGE="${ref%:*}"
        PARSED_IMAGE_TAG="${ref##*:}"
    else
        PARSED_POS_IMAGE="$ref"
        PARSED_IMAGE_TAG="latest"
    fi
}

acquire_lock() {
    mkdir -p "$(dirname "$LOCK_DIR")"
    if ! mkdir "$LOCK_DIR" 2>/dev/null; then
        local owner=""
        if [[ -f "$LOCK_DIR/pid" ]]; then
            owner="$(cat "$LOCK_DIR/pid" 2>/dev/null || true)"
        fi
        if [[ -n "$owner" ]] && kill -0 "$owner" 2>/dev/null; then
            die "another deploy/rollback is running (pid $owner, lock $LOCK_DIR)"
        fi
        log "WARN: removing stale rollback lock $LOCK_DIR"
        rm -rf "$LOCK_DIR"
        mkdir "$LOCK_DIR" || die "could not acquire rollback lock $LOCK_DIR"
    fi
    printf '%s\n' "$$" > "$LOCK_DIR/pid"
    LOCK_HELD=1
}

release_lock() {
    if [[ "${LOCK_HELD:-0}" == "1" ]]; then
        rm -rf "$LOCK_DIR"
        LOCK_HELD=0
    fi
}

on_exit() {
    local status=$? file
    trap - EXIT
    release_lock
    if [[ -n "${SAFETY_NAME:-}" && -n "${BACKUP_DIR:-}" && -s "$BACKUP_DIR/$SAFETY_NAME" && ! -s "$BACKUP_DIR/$SAFETY_NAME.sha256" ]]; then
        ( cd "$BACKUP_DIR" && sha256sum "$SAFETY_NAME" > "$SAFETY_NAME.sha256" ) 2>/dev/null || true
    fi
    for file in "${CLEANUP_FILES[@]:-}"; do
        [[ -n "$file" ]] && rm -f "$file"
    done
    if (( status != 0 )); then
        if [[ -n "${DOWNTIME_STARTED_EPOCH:-}" ]]; then
            log "ROLLBACK FAILED (status=$status); services are stopped"
            log "snapshot: ${BACKUP_FILE:-none}"
            log "safety snapshot: ${SAFETY_NAME:-none}"
        else
            log "ROLLBACK FAILED (status=$status) before services were stopped"
        fi
        log "inspect $LOG_FILE and the restore output before starting the stack"
    fi
    exit "$status"
}

require_value() {
    [[ $# -ge 2 && -n "$2" ]] || die "missing value for $1"
}

parse_args() {
    while (( $# > 0 )); do
        case "$1" in
            --yes|-y)
                CONFIRM=1
                shift
                ;;
            --image-only)
                IMAGE_ONLY=1
                shift
                ;;
            --state)
                require_value "$1" "${2:-}"
                STATE_FILE="$2"
                shift 2
                ;;
            --state=*)
                STATE_FILE="${1#*=}"
                shift
                ;;
            --backup)
                require_value "$1" "${2:-}"
                ROLLBACK_BACKUP="$2"
                ROLLBACK_BACKUP_OVERRIDE=1
                shift 2
                ;;
            --backup=*)
                ROLLBACK_BACKUP="${1#*=}"
                ROLLBACK_BACKUP_OVERRIDE=1
                shift
                ;;
            --image)
                require_value "$1" "${2:-}"
                ROLLBACK_IMAGE="$2"
                USING_STATE_IMAGE=0
                shift 2
                ;;
            --image=*)
                ROLLBACK_IMAGE="${1#*=}"
                USING_STATE_IMAGE=0
                shift
                ;;
            --reason)
                require_value "$1" "${2:-}"
                ROLLBACK_REASON="$2"
                shift 2
                ;;
            --reason=*)
                ROLLBACK_REASON="${1#*=}"
                shift
                ;;
            -h|--help)
                usage
                exit 0
                ;;
            *)
                die "unknown argument: $1"
                ;;
        esac
    done
}

confirm_rollback() {
    if [[ "$CONFIRM" != "1" && "${ROLLBACK_CONFIRM:-}" != "yes" ]]; then
        die "refusing destructive rollback without --yes (or ROLLBACK_CONFIRM=yes)"
    fi
}

load_state() {
    [[ -f "$STATE_FILE" ]] || die "state file not found: $STATE_FILE"
    local state_compose state_backup_dir state_volume state_volume_path state_uid state_smoke state_mining
    state_compose="$(state_get COMPOSE_FILE || true)"
    state_backup_dir="$(state_get BACKUP_DIR || true)"
    state_volume="$(state_get SQLITE_VOLUME || true)"
    state_volume_path="$(state_get SQLITE_VOLUME_PATH || true)"
    state_uid="$(state_get SQLITE_OWNER_UID || true)"
    state_smoke="$(state_get SMOKE_URL || true)"
    state_mining="$(state_get MINING_ENABLED || true)"

    COMPOSE_FILE="${COMPOSE_FILE_ENV:-${state_compose:-$REPO_ROOT/docker-compose.vps.yml}}"
    BACKUP_DIR="${BACKUP_DIR_ENV:-${state_backup_dir:-/srv/minepos/backups}}"
    SQLITE_VOLUME="${SQLITE_VOLUME_ENV:-${state_volume:-minepos-vps_minepos-data}}"
    SQLITE_VOLUME_PATH="${SQLITE_VOLUME_PATH_ENV:-${state_volume_path:-database.sqlite}}"
    SQLITE_OWNER_UID="${SQLITE_OWNER_UID_ENV:-${state_uid:-82}}"
    SMOKE_URL="${SMOKE_URL_ENV:-${state_smoke:-http://127.0.0.1:${MINEPOS_APP_PORT:-8080}/up}}"
    if [[ -n "${ROLLBACK_MINING:-}" ]]; then
        MINING_ENABLED="$ROLLBACK_MINING"
    else
        MINING_ENABLED="${state_mining:-0}"
    fi
    LOCK_DIR="${DEPLOY_LOCK_DIR:-$(dirname "$STATE_FILE")/vps-release.lock}"
    ROLLED_BACK_FROM="$(state_get IMAGE_REF || true)"
    ROLLED_BACK_FROM_ID="$(state_get IMAGE_ID || true)"
    BACKUP_FILE="$(state_get BACKUP_FILE || true)"
    BACKUP_SHA256="$(state_get BACKUP_SHA256 || true)"
    BACKUP_CREATED_EPOCH="$(state_get BACKUP_CREATED_EPOCH || true)"
    if [[ -z "$ROLLBACK_REASON" ]]; then
        ROLLBACK_REASON="manual rollback"
    fi
    log "state=$STATE_FILE status=$(state_get STATUS || echo unknown)"
    log "compose=$COMPOSE_FILE volume=$SQLITE_VOLUME mining=$MINING_ENABLED"
}

preflight() {
    [[ -f "$COMPOSE_FILE" ]] || die "compose file not found: $COMPOSE_FILE"
    command -v docker >/dev/null 2>&1 || die "docker is not installed"
    docker compose version >/dev/null 2>&1 || die "docker compose v2 is not available"
    command -v curl >/dev/null 2>&1 || die "curl is required for the /up smoke test"
    command -v sha256sum >/dev/null 2>&1 || die "sha256sum is required for snapshot verification"
    docker volume inspect "$SQLITE_VOLUME" >/dev/null 2>&1 \
        || die "SQLite volume not found: $SQLITE_VOLUME"
    mkdir -p "$BACKUP_DIR" "$(dirname "$STATE_FILE")" "$LOG_DIR"
    BACKUP_DIR="$(cd "$BACKUP_DIR" && pwd)"
}

resolve_target_image() {
    local ref candidate
    if [[ "$USING_STATE_IMAGE" == "1" ]]; then
        ref="$(state_get PREVIOUS_IMAGE_REF || true)"
        if [[ -z "$ref" ]]; then
            local pos tag
            pos="$(state_get PREVIOUS_POS_IMAGE || true)"
            tag="$(state_get PREVIOUS_IMAGE_TAG || true)"
            [[ -n "$pos" && -n "$tag" ]] || die "no previous image in $STATE_FILE; pass --image"
            ref="$pos:$tag"
        fi
        TARGET_POS_IMAGE="$(state_get PREVIOUS_POS_IMAGE || true)"
        TARGET_IMAGE_TAG="$(state_get PREVIOUS_IMAGE_TAG || true)"
    else
        ref="$ROLLBACK_IMAGE"
    fi
    [[ -n "$ref" ]] || die "no previous image to roll back to"

    if [[ "$ref" == *@sha256:* ]]; then
        # Compose's image expression needs a tag; materialise the digest as a
        # local immutable tag after verifying the image exists.
        docker image inspect "$ref" >/dev/null 2>&1 || die "image not present locally: $ref"
        candidate="${TARGET_POS_IMAGE:-${POS_IMAGE:-minepos-vps}}"
        TARGET_POS_IMAGE="$candidate"
        TARGET_IMAGE_TAG="rollback-$TS"
        run docker tag "$ref" "$TARGET_POS_IMAGE:$TARGET_IMAGE_TAG"
    elif [[ "$ref" =~ ^sha256:[0-9a-f]{64}$ ]]; then
        # A bare image ID is also accepted; Compose needs a tag.
        docker image inspect "$ref" >/dev/null 2>&1 || die "image not present locally: $ref"
        candidate="${TARGET_POS_IMAGE:-${POS_IMAGE:-minepos-vps}}"
        TARGET_POS_IMAGE="$candidate"
        TARGET_IMAGE_TAG="rollback-$TS"
        run docker tag "$ref" "$TARGET_POS_IMAGE:$TARGET_IMAGE_TAG"
    else
        parse_image_ref "$ref"
        TARGET_POS_IMAGE="${TARGET_POS_IMAGE:-$PARSED_POS_IMAGE}"
        TARGET_IMAGE_TAG="${TARGET_IMAGE_TAG:-$PARSED_IMAGE_TAG}"
    fi

    [[ -n "$TARGET_POS_IMAGE" && -n "$TARGET_IMAGE_TAG" ]] \
        || die "could not resolve a previous image tag from: $ref"
    TARGET_IMAGE_REF="$TARGET_POS_IMAGE:$TARGET_IMAGE_TAG"
    TARGET_IMAGE_ID="$(docker image inspect --format '{{.Id}}' "$TARGET_IMAGE_REF" 2>>"$LOG_FILE")" \
        || die "previous image is not present locally: $TARGET_IMAGE_REF"
    TARGET_IMAGE_DIGEST="$TARGET_IMAGE_ID"

    if [[ "$USING_STATE_IMAGE" == "1" ]]; then
        local recorded_id recorded_digest
        recorded_id="$(state_get PREVIOUS_IMAGE_ID || true)"
        recorded_digest="$(state_get PREVIOUS_IMAGE_DIGEST || true)"
        if [[ -n "$recorded_id" && "$TARGET_IMAGE_ID" != "$recorded_id" ]]; then
            die "previous image digest mismatch: $TARGET_IMAGE_REF id=$TARGET_IMAGE_ID recorded=$recorded_id"
        fi
        if [[ -z "$recorded_id" && "$recorded_digest" == sha256:* && "$TARGET_IMAGE_ID" != "$recorded_digest" ]]; then
            die "previous image digest mismatch: $TARGET_IMAGE_REF id=$TARGET_IMAGE_ID recorded=$recorded_digest"
        fi
    fi
    log "rollback image verified: $TARGET_IMAGE_REF id=$TARGET_IMAGE_ID"
}

configure_compose() {
    DC=(docker compose -f "$COMPOSE_FILE")
    if [[ "$MINING_ENABLED" == "1" ]]; then
        DC+=(--profile mining)
    fi
    export POS_IMAGE="$TARGET_POS_IMAGE"
    export IMAGE_TAG="$TARGET_IMAGE_TAG"
    export MINEPOS_APP_PORT="${MINEPOS_APP_PORT:-8080}"
}

verify_snapshot() {
    if [[ "$IMAGE_ONLY" == "1" ]]; then
        log "image-only rollback: snapshot verification and restore skipped"
        return 0
    fi
    if [[ -n "$ROLLBACK_BACKUP" ]]; then
        BACKUP_FILE="$ROLLBACK_BACKUP"
    else
        BACKUP_FILE="$(state_get BACKUP_FILE || true)"
    fi
    [[ -n "$BACKUP_FILE" ]] || die "full rollback requires the pre-deploy snapshot; pass --backup"
    [[ -s "$BACKUP_FILE" ]] || die "snapshot is missing or empty: $BACKUP_FILE"
    [[ -s "$BACKUP_FILE.sha256" ]] || die "snapshot checksum sidecar is missing: $BACKUP_FILE.sha256"
    [[ -s "$BACKUP_FILE.manifest.json" ]] || die "snapshot manifest is missing: $BACKUP_FILE.manifest.json"

    case "$BACKUP_FILE" in
        *.age)
            command -v age >/dev/null 2>&1 || die "age is required to decrypt $BACKUP_FILE"
            [[ -n "${AGE_IDENTITY_FILE:-}" && -f "${AGE_IDENTITY_FILE:-}" ]] \
                || die "AGE_IDENTITY_FILE is required to decrypt $BACKUP_FILE"
            ;;
        *.gpg)
            command -v gpg >/dev/null 2>&1 || die "gpg is required to decrypt $BACKUP_FILE"
            ;;
    esac

    local dir name sidecar_sha state_sha
    dir="$(cd "$(dirname "$BACKUP_FILE")" && pwd)"
    name="$(basename "$BACKUP_FILE")"
    run bash -c 'cd "$1" && sha256sum -c "$2.sha256"' _ "$dir" "$name" \
        || die "snapshot checksum verification failed"
    grep -Eq '"integrity_check"[[:space:]]*:[[:space:]]*"ok"' "$BACKUP_FILE.manifest.json" \
        || die "snapshot manifest does not report integrity_check=ok"
    grep -Eq '"foreign_key_violations"[[:space:]]*:[[:space:]]*0' "$BACKUP_FILE.manifest.json" \
        || die "snapshot manifest does not report zero foreign-key violations"

    sidecar_sha="$(cut -d' ' -f1 "$BACKUP_FILE.sha256")"
    state_sha="$(state_get BACKUP_SHA256 || true)"
    if [[ "$ROLLBACK_BACKUP_OVERRIDE" == "0" && -n "$state_sha" && "$state_sha" != "$sidecar_sha" ]]; then
        die "snapshot checksum does not match the deploy state: state=$state_sha sidecar=$sidecar_sha"
    fi
    BACKUP_SHA256="$sidecar_sha"
    BACKUP_CREATED_EPOCH="$(state_get BACKUP_CREATED_EPOCH || true)"
    if [[ "$ROLLBACK_BACKUP_OVERRIDE" == "1" || -z "$BACKUP_CREATED_EPOCH" ]]; then
        BACKUP_CREATED_EPOCH="$(date -r "$BACKUP_FILE" +%s 2>/dev/null || date +%s)"
    fi
    log "snapshot verified: file=$BACKUP_FILE sha256=$BACKUP_SHA256"
}

wait_for_healthy() {
    local service="$1" attempt id state health
    for ((attempt = 1; attempt <= WAIT_ATTEMPTS; attempt++)); do
        id="$("${DC[@]}" ps -q "$service" 2>/dev/null | head -n 1 || true)"
        if [[ -n "$id" ]]; then
            state="$(docker inspect --format '{{.State.Status}}' "$id" 2>/dev/null || true)"
            health="$(docker inspect --format '{{if .State.Health}}{{.State.Health.Status}}{{end}}' "$id" 2>/dev/null || true)"
            if [[ "$state" == "running" && ( -z "$health" || "$health" == "healthy" ) ]]; then
                log "service healthy: $service id=$id"
                return 0
            fi
            if [[ "$state" == "exited" || "$state" == "dead" ]]; then
                die "service $service is $state (container $id)"
            fi
        fi
        sleep "$WAIT_INTERVAL"
    done
    die "timed out waiting for $service to become healthy"
}

stop_services() {
    log "STEP stop every writer before the volume restore"
    DOWNTIME_STARTED_AT="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    DOWNTIME_STARTED_EPOCH="$(date +%s)"
    log "downtime started: $DOWNTIME_STARTED_AT"
    local services=(worker mining-worker scheduler app)
    if [[ "$MINING_ENABLED" == "1" ]]; then
        services=(worker mining-worker datamining scheduler app)
    fi
    run "${DC[@]}" stop "${services[@]}"
    local running
    running="$(docker ps -q --filter "volume=$SQLITE_VOLUME" 2>/dev/null || true)"
    [[ -z "$running" ]] || die "SQLite volume $SQLITE_VOLUME is still in use by running container(s): $running"
}

prepare_snapshot_source() {
    SOURCE_FILE="$BACKUP_FILE"
    local manifest_copy plain_sha actual_sha source_dir
    case "$BACKUP_FILE" in
        *.age)
            command -v age >/dev/null 2>&1 || die "age is required to decrypt $BACKUP_FILE"
            [[ -n "${AGE_IDENTITY_FILE:-}" && -f "${AGE_IDENTITY_FILE:-}" ]] \
                || die "AGE_IDENTITY_FILE is required to decrypt $BACKUP_FILE"
            SOURCE_FILE="$BACKUP_DIR/.rollback-decrypted-$TS-$$.sqlite"
            CLEANUP_FILES+=("$SOURCE_FILE")
            run age --decrypt -i "$AGE_IDENTITY_FILE" -o "$SOURCE_FILE" "$BACKUP_FILE" \
                || die "could not decrypt snapshot with age"
            ;;
        *.gpg)
            command -v gpg >/dev/null 2>&1 || die "gpg is required to decrypt $BACKUP_FILE"
            SOURCE_FILE="$BACKUP_DIR/.rollback-decrypted-$TS-$$.sqlite"
            CLEANUP_FILES+=("$SOURCE_FILE")
            local gpg_args=(--batch --yes --decrypt --output "$SOURCE_FILE")
            if [[ -n "${GPG_HOMEDIR:-}" ]]; then
                gpg_args=(--homedir "$GPG_HOMEDIR" "${gpg_args[@]}")
            fi
            run gpg "${gpg_args[@]}" "$BACKUP_FILE" || die "could not decrypt snapshot with gpg"
            ;;
    esac

    [[ -s "$SOURCE_FILE" ]] || die "snapshot source is missing or empty: $SOURCE_FILE"
    [[ "$(head -c 16 "$SOURCE_FILE" | tr -d '\0')" == "SQLite format 3" ]] \
        || die "snapshot is not a SQLite database: $SOURCE_FILE"

    # Bind the plaintext snapshot to the manifest checksum as well as the
    # encrypted sidecar verified before the stack was stopped.
    plain_sha="$(sed -n 's/.*"plaintext_sha256"[[:space:]]*:[[:space:]]*"\([0-9a-f]\{64\}\)".*/\1/p' "$BACKUP_FILE.manifest.json" | head -n 1)"
    actual_sha="$(sha256sum "$SOURCE_FILE" | cut -d' ' -f1)"
    if [[ -n "$plain_sha" && "$plain_sha" != "$actual_sha" ]]; then
        die "decrypted snapshot does not match manifest plaintext_sha256"
    fi

    manifest_copy="$BACKUP_DIR/.rollback-manifest-$TS-$$.json"
    cp "$BACKUP_FILE.manifest.json" "$manifest_copy" || die "could not stage snapshot manifest"
    CLEANUP_FILES+=("$manifest_copy")
    MANIFEST_NAME="$(basename "$manifest_copy")"
    SOURCE_DIR="$(cd "$(dirname "$SOURCE_FILE")" && pwd)"
    log "snapshot prepared: source=$SOURCE_FILE plaintext_sha256=$actual_sha"
}

restore_snapshot() {
    if [[ "$IMAGE_ONLY" == "1" ]]; then
        log "image-only rollback: data is unchanged"
        return 0
    fi
    prepare_snapshot_source

    SAFETY_NAME="pre-restore-rollback-$TS-$$.sqlite"
    local mounts=(-v "$BACKUP_DIR:/safety")
    local source_root="/safety"
    if [[ "$SOURCE_DIR" != "$(cd "$BACKUP_DIR" && pwd)" ]]; then
        mounts+=(-v "$SOURCE_DIR:/backup:ro")
        source_root="/backup"
    fi

    log "STEP restore snapshot into volume $SQLITE_VOLUME (safety=$SAFETY_NAME)"
    run docker run --rm \
        -v "$SQLITE_VOLUME:/data" \
        "${mounts[@]}" \
        --entrypoint php \
        "$TARGET_IMAGE_REF" -r '
    $fail = function (string $message): void {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    };
    $src = rtrim($argv[6], "/") . "/" . $argv[1];
    $manifestPath = "/safety/" . $argv[2];
    $dst = "/data/" . ltrim($argv[3], "/");
    $safety = "/safety/" . $argv[4];
    $uid = (int) ($argv[5] ?? 82);

    if (!is_file($src)) {
        $fail("snapshot missing inside helper: " . $src);
    }

    $manifest = json_decode((string) @file_get_contents($manifestPath), true);
    if (!is_array($manifest) || !isset($manifest["tables"]) || !is_array($manifest["tables"]) || $manifest["tables"] === []) {
        $fail("snapshot manifest has no table counts: " . $manifestPath);
    }

    $verify = function (string $db) use ($manifest, $fail): array {
        try {
            $pdo = new PDO("sqlite:" . $db, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 5,
            ]);
        } catch (Throwable $e) {
            $fail("cannot open database: " . $e->getMessage());
        }
        $pdo->exec("PRAGMA busy_timeout = 5000");
        $integrity = (string) $pdo->query("PRAGMA integrity_check")->fetchColumn();
        if ($integrity !== "ok") {
            $fail("integrity_check failed for " . $db . ": " . $integrity);
        }
        $foreignKeys = $pdo->query("PRAGMA foreign_key_check")->fetchAll(PDO::FETCH_NUM);
        if ($foreignKeys !== []) {
            $fail("foreign_key_check failed for " . $db . ": " . count($foreignKeys) . " violation(s)");
        }
        $counts = [];
        foreach ($manifest["tables"] as $table => $expected) {
            $quoted = "\"" . str_replace("\"", "\"\"", (string) $table) . "\"";
            $count = (int) $pdo->query("SELECT COUNT(*) FROM " . $quoted)->fetchColumn();
            if ($count !== (int) $expected) {
                $fail("row count mismatch for " . $table . ": expected " . (int) $expected . " got " . $count);
            }
            $counts[(string) $table] = $count;
        }
        if (isset($manifest["total_rows"]) && (int) $manifest["total_rows"] !== array_sum($counts)) {
            $fail("total_rows does not match table counts");
        }
        $pdo = null;
        return $counts;
    };

    $counts = $verify($src);

    $safetyWritten = false;
    $parent = dirname($dst);
    if (!is_dir($parent)) {
        @mkdir($parent, 0775, true);
    }
    if (is_file($safety)) {
        @unlink($safety);
    }
    if (is_file($dst)) {
        try {
            $current = new PDO("sqlite:" . $dst, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 5,
            ]);
            $current->exec("PRAGMA busy_timeout = 5000");
            $current->exec("VACUUM INTO " . $current->quote($safety));
            $current = null;
        } catch (Throwable $e) {
            $fail("could not write pre-restore safety snapshot: " . $e->getMessage());
        }
        try {
            $safe = new PDO("sqlite:" . $safety, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 5,
            ]);
            if ((string) $safe->query("PRAGMA integrity_check")->fetchColumn() !== "ok") {
                $fail("pre-restore safety snapshot failed integrity_check");
            }
            if ($safe->query("PRAGMA foreign_key_check")->fetchAll(PDO::FETCH_NUM) !== []) {
                $fail("pre-restore safety snapshot failed foreign_key_check");
            }
            $safe = null;
        } catch (Throwable $e) {
            $fail("could not verify pre-restore safety snapshot: " . $e->getMessage());
        }
        @chmod($safety, 0664);
        @chown($safety, $uid);
        @chgrp($safety, $uid);
        $safetyWritten = true;
    }

    @unlink($dst . "-wal");
    @unlink($dst . "-shm");
    if (!@copy($src, $dst)) {
        $fail("could not replace " . $dst);
    }
    @chmod($dst, 0664);
    @chown($dst, $uid);
    @chgrp($dst, $uid);

    $verify($dst);
    echo "ok tables=" . count($counts) . " rows=" . array_sum($counts) . " safety=" . ($safetyWritten ? basename($safety) : "none") . PHP_EOL;
' -- "$(basename "$SOURCE_FILE")" "$MANIFEST_NAME" "$SQLITE_VOLUME_PATH" "$SAFETY_NAME" "$SQLITE_OWNER_UID" "$source_root"

    if [[ -s "$BACKUP_DIR/$SAFETY_NAME" ]]; then
        run bash -c 'cd "$1" && sha256sum "$2" > "$2.sha256"' _ "$BACKUP_DIR" "$SAFETY_NAME"
        log "pre-restore safety snapshot: $BACKUP_DIR/$SAFETY_NAME"
    fi
    log "snapshot restore verified: integrity_check, foreign_key_check, and manifest row counts"
}

start_previous_release() {
    log "STEP start previous image $TARGET_IMAGE_REF"
    run "${DC[@]}" up -d --no-build
    local service
    for service in app worker mining-worker scheduler; do
        wait_for_healthy "$service"
    done
    if [[ "$MINING_ENABLED" == "1" ]]; then
        wait_for_healthy datamining
    fi
    log "STEP restore public storage link and caches for the previous release"
    run "${DC[@]}" exec -T -u www-data app php artisan optimize:clear
    run "${DC[@]}" exec -T -u www-data app php artisan config:cache
    run "${DC[@]}" exec -T -u www-data app php artisan route:cache
    run "${DC[@]}" exec -T -u www-data app php artisan view:cache
    run "${DC[@]}" exec -T app php artisan storage:link
    run "${DC[@]}" exec -T -u www-data app php artisan queue:restart
}

run_integrity_checks() {
    log "STEP post-restore integrity checks"
    if [[ "${ROLLBACK_MIGRATE:-0}" == "1" ]]; then
        log "forward-only migrate --force after restoring an older snapshot"
        run "${DC[@]}" exec -T -u www-data app php artisan migrate --force
    fi
    if [[ "${ROLLBACK_SKIP_DOCTOR:-0}" != "1" ]]; then
        run "${DC[@]}" exec -T -u www-data app php artisan db:doctor
    fi
    run "${DC[@]}" exec -T -u www-data app php -r '
    $db = getenv("DB_DATABASE") ?: "/data/database.sqlite";
    $pdo = new PDO("sqlite:" . $db, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $integrity = $pdo->query("PRAGMA integrity_check")->fetchColumn();
    $foreignKeys = $pdo->query("PRAGMA foreign_key_check")->fetchAll(PDO::FETCH_ASSOC);
    if ($integrity !== "ok" || $foreignKeys !== []) {
        fwrite(STDERR, "integrity_check=" . $integrity . " foreign_key_violations=" . count($foreignKeys) . PHP_EOL);
        exit(1);
    }
    echo "integrity=ok foreign_keys=0" . PHP_EOL;
'
}

smoke() {
    local attempt code
    log "smoke: $SMOKE_URL"
    for ((attempt = 1; attempt <= WAIT_ATTEMPTS; attempt++)); do
        code="$(curl -fsS --max-time 10 -o /dev/null -w '%{http_code}' "$SMOKE_URL" 2>>"$LOG_FILE" || true)"
        if [[ "$code" == "200" ]]; then
            log "smoke ok: $SMOKE_URL status=200 attempt=$attempt"
            return 0
        fi
        sleep "$WAIT_INTERVAL"
    done
    die "smoke failed: $SMOKE_URL last_status=${code:-none}"
}

write_state() {
    local tmp
    mkdir -p "$(dirname "$STATE_FILE")"
    tmp="$STATE_FILE.tmp.$$"
    {
        printf '# MinePOS VPS deploy/rollback state. Host-only; contains no secrets.\n'
        printf 'STATE_VERSION=1\n'
        printf 'STATUS=rolled_back\n'
        printf 'RELEASE_ID=%s\n' "$TARGET_IMAGE_TAG"
        printf 'STARTED_AT=%s\n' "$ROLLBACK_STARTED_AT"
        printf 'DEPLOYED_AT=%s\n' "$DEPLOYED_AT"
        printf 'FINISHED_AT=%s\n' "$FINISHED_AT"
        printf 'DOWNTIME_SECONDS=%s\n' "$DOWNTIME_SECONDS"
        printf 'POS_IMAGE=%s\n' "$TARGET_POS_IMAGE"
        printf 'IMAGE_TAG=%s\n' "$TARGET_IMAGE_TAG"
        printf 'IMAGE_REF=%s\n' "$TARGET_IMAGE_REF"
        printf 'IMAGE_ID=%s\n' "$TARGET_IMAGE_ID"
        printf 'IMAGE_DIGEST=%s\n' "$TARGET_IMAGE_DIGEST"
        printf 'PREVIOUS_POS_IMAGE=\n'
        printf 'PREVIOUS_IMAGE_TAG=\n'
        printf 'PREVIOUS_IMAGE_REF=\n'
        printf 'PREVIOUS_IMAGE_ID=\n'
        printf 'PREVIOUS_IMAGE_DIGEST=\n'
        printf 'BACKUP_FILE=%s\n' "${BACKUP_FILE:-}"
        printf 'BACKUP_SHA256=%s\n' "${BACKUP_SHA256:-}"
        printf 'BACKUP_CREATED_EPOCH=%s\n' "${BACKUP_CREATED_EPOCH:-}"
        printf 'BACKUP_DIR=%s\n' "$BACKUP_DIR"
        printf 'SQLITE_VOLUME=%s\n' "$SQLITE_VOLUME"
        printf 'SQLITE_VOLUME_PATH=%s\n' "$SQLITE_VOLUME_PATH"
        printf 'SQLITE_OWNER_UID=%s\n' "$SQLITE_OWNER_UID"
        printf 'COMPOSE_FILE=%s\n' "$COMPOSE_FILE"
        printf 'LOG_FILE=%s\n' "$LOG_FILE"
        printf 'SMOKE_URL=%s\n' "$SMOKE_URL"
        printf 'MINING_ENABLED=%s\n' "$MINING_ENABLED"
        printf 'ROLLBACK_MODE=%s\n' "$([[ "$IMAGE_ONLY" == "1" ]] && echo image-only || echo full)"
        printf 'ROLLBACK_REASON=%s\n' "$(printf '%s' "$ROLLBACK_REASON" | tr '\n' ' ')"
        printf 'ROLLED_BACK_FROM=%s\n' "${ROLLED_BACK_FROM:-}"
        printf 'ROLLED_BACK_FROM_ID=%s\n' "${ROLLED_BACK_FROM_ID:-}"
        printf 'DATA_LOSS_WINDOW_SECONDS=%s\n' "${DATA_LOSS_WINDOW_SECONDS:-}"
    } > "$tmp"
    chmod 600 "$tmp" 2>/dev/null || true
    mv -f "$tmp" "$STATE_FILE"
    log "state written: $STATE_FILE status=rolled_back"
}

finish_rollback() {
    FINISHED_AT="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    DEPLOYED_AT="$FINISHED_AT"
    if [[ -n "$DOWNTIME_STARTED_EPOCH" ]]; then
        DOWNTIME_SECONDS="$(( $(date +%s) - DOWNTIME_STARTED_EPOCH ))"
    fi
    if [[ "$IMAGE_ONLY" == "1" ]]; then
        DATA_LOSS_WINDOW_SECONDS=0
    elif [[ -n "$BACKUP_CREATED_EPOCH" ]]; then
        DATA_LOSS_WINDOW_SECONDS="$(( $(date +%s) - BACKUP_CREATED_EPOCH ))"
    fi
    write_state
    run "${DC[@]}" ps || log "WARN: docker compose ps failed; state and health checks already passed"
    log "rollback ok mode=$([[ "$IMAGE_ONLY" == "1" ]] && echo image-only || echo full) image=$TARGET_IMAGE_REF digest=$TARGET_IMAGE_DIGEST"
    log "downtime_seconds=$DOWNTIME_SECONDS data_loss_window_seconds=${DATA_LOSS_WINDOW_SECONDS:-0} reason=$ROLLBACK_REASON"
    log "post-rollback smoke passed; record the incident and verify login/cashier flow"
}

main() {
    parse_args "$@"
    confirm_rollback

    mkdir -p "$LOG_DIR"
    LOG_FILE="$LOG_FILE_DEFAULT"
    : >> "$LOG_FILE"
    chmod 600 "$LOG_FILE" 2>/dev/null || true
    ROLLBACK_STARTED_AT="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    trap on_exit EXIT

    load_state
    preflight
    acquire_lock
    resolve_target_image
    configure_compose
    verify_snapshot

    log "rollback start mode=$([[ "$IMAGE_ONLY" == "1" ]] && echo image-only || echo full) reason=$ROLLBACK_REASON"
    log "log=$LOG_FILE state=$STATE_FILE"

    stop_services
    restore_snapshot
    start_previous_release
    run_integrity_checks
    smoke
    finish_rollback
}

main "$@"
