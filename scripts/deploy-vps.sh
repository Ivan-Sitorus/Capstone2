#!/usr/bin/env bash
#
# Deploy an immutable MinePOS VPS release (P5-08).
#
# Usage:
#   IMAGE_TAG=v1.2.3 [POS_IMAGE=minepos-vps] scripts/deploy-vps.sh
#   IMAGE_TAG=v1.2.3 IMAGE_DIGEST=sha256:<64-hex> scripts/deploy-vps.sh
#
# Required:
#   IMAGE_TAG              immutable release tag; "latest" is rejected.
#
# Optional environment:
#   POS_IMAGE              image repository (default: minepos-vps)
#   IMAGE_DIGEST           expected immutable digest. Accepts sha256:<id> or
#                          <repo>@sha256:<id>; a mismatch aborts the deploy.
#   COMPOSE_FILE           compose file (default: docker-compose.vps.yml)
#   BACKUP_DIR             host backup directory (default: /srv/minepos/backups)
#   DEPLOY_STATE_DIR       host state directory (default: storage/deploy)
#   DEPLOY_LOG_DIR         host log directory (default: storage/logs/deploy)
#   DEPLOY_MINING          "1" to include the optional mining profile
#   DEPLOY_PULL            "1" to pull instead of build
#   DEPLOY_SKIP_BUILD      "1" to use an already-loaded local image
#   DEPLOY_SKIP_DOCTOR     "1" to skip profile:check and db:doctor
#   SMOKE_URL              default: http://127.0.0.1:${MINEPOS_APP_PORT}/up
#   MINEPOS_APP_PORT       loopback app port (default: 8080)
#   DEPLOY_WAIT_ATTEMPTS   health/smoke polls (default: 60)
#   DEPLOY_WAIT_INTERVAL   seconds between polls (default: 2)
#
# Flow:
#   1. build or pull the immutable image and record its digest;
#   2. stop nothing yet: capture the previous release, then take and verify a
#      pre-migrate SQLite backup (checksum + manifest) while the old app runs;
#   3. stop workers, mining worker, scheduler, and the app;
#   4. recreate only the app with the new image and run migrate --force;
#   5. rebuild config/route/view/Filament caches and the storage symlink;
#   6. recreate every service, restart queue workers, wait for health, run
#      profile:check + db:doctor, and smoke /up;
#   7. persist the release, digest, snapshot, and measured downtime in the
#      host-only state file used by scripts/rollback-vps.sh.
#
# Safety:
#   * no verified backup means no migration;
#   * a lock serialises deploy and rollback;
#   * "latest" and missing tags are refused;
#   * no down/fresh/wipe migration or volume-destroy command is ever run;
#   * single-instance SQLite cannot be zero-downtime: the maintenance window is
#     recorded in the state file and log.
#
# Exit status: 0 only after migrations, caches, service health, and /up smoke
# all pass. On failure the stack may be left in maintenance mode; use
# scripts/rollback-vps.sh with the recorded snapshot.
set -Eeuo pipefail
umask 077

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$REPO_ROOT"

COMPOSE_FILE="${COMPOSE_FILE:-$REPO_ROOT/docker-compose.vps.yml}"
POS_IMAGE="${POS_IMAGE:-minepos-vps}"
IMAGE_TAG="${IMAGE_TAG:-}"
EXPECTED_IMAGE_DIGEST="${IMAGE_DIGEST:-}"
MINEPOS_APP_PORT="${MINEPOS_APP_PORT:-8080}"
SMOKE_URL="${SMOKE_URL:-http://127.0.0.1:${MINEPOS_APP_PORT}/up}"
BACKUP_DIR="${BACKUP_DIR:-/srv/minepos/backups}"
STATE_DIR="${DEPLOY_STATE_DIR:-$REPO_ROOT/storage/deploy}"
LOG_DIR="${DEPLOY_LOG_DIR:-$REPO_ROOT/storage/logs/deploy}"
LOCK_DIR="${DEPLOY_LOCK_DIR:-$STATE_DIR/vps-release.lock}"
STATE_FILE="$STATE_DIR/vps-release.env"
DEPLOY_MINING="${DEPLOY_MINING:-0}"
DEPLOY_PULL="${DEPLOY_PULL:-0}"
DEPLOY_SKIP_BUILD="${DEPLOY_SKIP_BUILD:-0}"
DEPLOY_SKIP_DOCTOR="${DEPLOY_SKIP_DOCTOR:-0}"
WAIT_ATTEMPTS="${DEPLOY_WAIT_ATTEMPTS:-60}"
WAIT_INTERVAL="${DEPLOY_WAIT_INTERVAL:-2}"
COMPOSE_PROJECT="${COMPOSE_PROJECT_NAME:-minepos-vps}"
SQLITE_VOLUME="${SQLITE_VOLUME:-${COMPOSE_PROJECT}_minepos-data}"
SQLITE_VOLUME_PATH="${SQLITE_VOLUME_PATH:-database.sqlite}"
SQLITE_OWNER_UID="${SQLITE_OWNER_UID:-82}"
TS="$(date -u +%Y%m%dT%H%M%SZ)"
LOG_FILE=""
LOG_FILE_DEFAULT="${DEPLOY_LOG_FILE:-$LOG_DIR/deploy-$TS.log}"
LOCK_HELD=0
PREVIOUS_IMAGE_REF=""
PREVIOUS_IMAGE_ID=""
PREVIOUS_POS_IMAGE=""
PREVIOUS_IMAGE_TAG=""
PREVIOUS_IMAGE_DIGEST=""
IMAGE_REF=""
IMAGE_ID=""
IMAGE_DIGEST=""
BACKUP_FILE=""
BACKUP_SHA256=""
BACKUP_CREATED_EPOCH=""
DOWNTIME_STARTED_AT=""
DOWNTIME_STARTED_EPOCH=""
DOWNTIME_SECONDS=""
DEPLOY_STARTED_AT=""
DEPLOYED_AT=""
FINISHED_AT=""
MINING_ENABLED="$DEPLOY_MINING"

log() {
    if [[ -n "${LOG_FILE:-}" ]]; then
        printf '[deploy-vps] %s\n' "$*" | tee -a "$LOG_FILE" >&2
    else
        printf '[deploy-vps] %s\n' "$*" >&2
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
    mkdir -p "$STATE_DIR"
    if ! mkdir "$LOCK_DIR" 2>/dev/null; then
        local owner=""
        if [[ -f "$LOCK_DIR/pid" ]]; then
            owner="$(cat "$LOCK_DIR/pid" 2>/dev/null || true)"
        fi
        if [[ -n "$owner" ]] && kill -0 "$owner" 2>/dev/null; then
            die "another deploy/rollback is running (pid $owner, lock $LOCK_DIR)"
        fi
        log "WARN: removing stale deploy lock $LOCK_DIR"
        rm -rf "$LOCK_DIR"
        mkdir "$LOCK_DIR" || die "could not acquire deploy lock $LOCK_DIR"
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
    local status=$?
    trap - EXIT
    release_lock
    if (( status != 0 )); then
        if [[ -n "${DOWNTIME_STARTED_EPOCH:-}" ]]; then
            log "DEPLOY FAILED (status=$status); the stack may be in maintenance mode"
            log "roll back with: bash scripts/rollback-vps.sh --yes"
        else
            log "DEPLOY FAILED (status=$status) before the stack was stopped"
        fi
        log "inspect $LOG_FILE"
    fi
    exit "$status"
}

preflight() {
    [[ -n "$IMAGE_TAG" ]] || die "IMAGE_TAG is required (an immutable release tag, not 'latest')"
    [[ "$IMAGE_TAG" != "latest" ]] || die "IMAGE_TAG 'latest' is not an immutable release"
    [[ "$IMAGE_TAG" =~ ^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$ ]] || die "unsafe IMAGE_TAG: $IMAGE_TAG"
    [[ -f "$COMPOSE_FILE" ]] || die "compose file not found: $COMPOSE_FILE"
    [[ -f "$REPO_ROOT/scripts/backup-sqlite.sh" ]] || die "backup script is missing: scripts/backup-sqlite.sh"
    command -v docker >/dev/null 2>&1 || die "docker is not installed"
    docker compose version >/dev/null 2>&1 || die "docker compose v2 is not available"
    command -v curl >/dev/null 2>&1 || die "curl is required for the /up smoke test"
    command -v sha256sum >/dev/null 2>&1 || die "sha256sum is required for backup verification"
    if [[ "$DEPLOY_PULL" == "1" && "$DEPLOY_SKIP_BUILD" == "1" ]]; then
        die "DEPLOY_PULL=1 and DEPLOY_SKIP_BUILD=1 are mutually exclusive"
    fi
    mkdir -p "$BACKUP_DIR" "$STATE_DIR" "$LOG_DIR"
    BACKUP_DIR="$(cd "$BACKUP_DIR" && pwd)"
}

configure_compose() {
    DC=(docker compose -f "$COMPOSE_FILE")
    # Activate the mining profile if requested or if it is already running, so
    # a deploy never migrates the database while a datamining writer survives.
    if [[ "$DEPLOY_MINING" != "1" ]]; then
        if [[ -n "$(docker compose -f "$COMPOSE_FILE" --profile mining ps -q datamining 2>/dev/null | head -n 1 || true)" ]]; then
            MINING_ENABLED=1
        fi
    fi
    if [[ "$MINING_ENABLED" == "1" ]]; then
        DC+=(--profile mining)
    fi
    export POS_IMAGE IMAGE_TAG
    export MINEPOS_APP_PORT
    log "compose=$COMPOSE_FILE project=$COMPOSE_PROJECT mining=$MINING_ENABLED"
}

build_or_pull() {
    if [[ "$DEPLOY_PULL" == "1" ]]; then
        log "STEP pull $POS_IMAGE:$IMAGE_TAG"
        run "${DC[@]}" pull app worker mining-worker scheduler
        if [[ "$MINING_ENABLED" == "1" ]]; then
            run "${DC[@]}" pull datamining
        fi
    elif [[ "$DEPLOY_SKIP_BUILD" != "1" ]]; then
        log "STEP build $POS_IMAGE:$IMAGE_TAG"
        run "${DC[@]}" build app worker mining-worker scheduler
        if [[ "$MINING_ENABLED" == "1" ]]; then
            run "${DC[@]}" build datamining
        fi
    else
        log "STEP use preloaded image $POS_IMAGE:$IMAGE_TAG (build skipped)"
    fi
}

resolve_image_digest() {
    IMAGE_REF="$POS_IMAGE:$IMAGE_TAG"
    local actual_id repo_digests expected expected_id digest
    actual_id="$(docker image inspect --format '{{.Id}}' "$IMAGE_REF" 2>>"$LOG_FILE")" \
        || die "image not found locally: $IMAGE_REF"
    [[ -n "$actual_id" ]] || die "could not read image id for $IMAGE_REF"
    IMAGE_ID="$actual_id"

    if [[ -n "$EXPECTED_IMAGE_DIGEST" ]]; then
        expected="$EXPECTED_IMAGE_DIGEST"
        if [[ "$expected" == *"@"* ]]; then
            expected_id="${expected#*@}"
        else
            expected_id="$expected"
        fi
        [[ "$expected_id" == sha256:* ]] || expected_id="sha256:$expected_id"
        [[ "$expected_id" =~ ^sha256:[0-9a-f]{64}$ ]] \
            || die "IMAGE_DIGEST must be sha256:<64-hex> or <repo>@sha256:<64-hex>"

        repo_digests="$(docker image inspect --format '{{range .RepoDigests}}{{println .}}{{end}}' "$IMAGE_REF" 2>>"$LOG_FILE" | tr -d '\r')"
        if [[ "$actual_id" != "$expected_id" ]] \
            && ! grep -qxF -- "$expected" <<<"$repo_digests" 2>/dev/null \
            && ! grep -q -- "@$expected_id$" <<<"$repo_digests" 2>/dev/null; then
            die "image digest mismatch: expected $expected, actual id=$actual_id digests=${repo_digests:-none}"
        fi
        IMAGE_DIGEST="$expected_id"
        log "image digest verified: $IMAGE_REF id=$actual_id expected=$expected"
    else
        # The image ID is immutable even when a locally-built image has no
        # registry repo digest. Record it and warn that a prebuilt release
        # should pass IMAGE_DIGEST for supply-chain verification.
        IMAGE_DIGEST="$actual_id"
        log "image digest recorded: $IMAGE_REF id=$actual_id (no IMAGE_DIGEST supplied)"
    fi
    log "image=$IMAGE_REF digest=$IMAGE_DIGEST"
}

capture_previous_release() {
    local status state_ref state_id state_pos state_tag state_digest
    status="$(state_get STATUS || true)"
    state_ref="$(state_get IMAGE_REF || true)"
    state_id="$(state_get IMAGE_ID || true)"
    state_pos="$(state_get POS_IMAGE || true)"
    state_tag="$(state_get IMAGE_TAG || true)"
    state_digest="$(state_get IMAGE_DIGEST || true)"

    # A previous attempt wrote an in-progress state before it touched the
    # stack. The last successful release is that state's PREVIOUS_* fields;
    # never treat the failed candidate as a rollback target.
    if [[ "$status" == "in_progress" ]]; then
        PREVIOUS_IMAGE_REF="$(state_get PREVIOUS_IMAGE_REF || true)"
        PREVIOUS_IMAGE_ID="$(state_get PREVIOUS_IMAGE_ID || true)"
        PREVIOUS_POS_IMAGE="$(state_get PREVIOUS_POS_IMAGE || true)"
        PREVIOUS_IMAGE_TAG="$(state_get PREVIOUS_IMAGE_TAG || true)"
        PREVIOUS_IMAGE_DIGEST="$(state_get PREVIOUS_IMAGE_DIGEST || true)"
        log "previous release restored from interrupted deploy state: ${PREVIOUS_IMAGE_REF:-none}"
        return 0
    fi

    local app_id image_ref image_id
    app_id="$("${DC[@]}" ps -q app 2>/dev/null | head -n 1 || true)"
    if [[ -z "$app_id" ]]; then
        app_id="$("${DC[@]}" ps -a -q app 2>/dev/null | head -n 1 || true)"
    fi
    if [[ -n "$app_id" ]]; then
        image_ref="$(docker inspect --format '{{.Config.Image}}' "$app_id" 2>/dev/null || true)"
        image_id="$(docker inspect --format '{{.Image}}' "$app_id" 2>/dev/null || true)"
    fi

    if [[ -z "$image_ref" && -n "$state_ref" ]]; then
        log "no app container; previous release taken from state"
        image_ref="$state_ref"
        image_id="$state_id"
        state_digest="$state_digest"
    fi

    if [[ -n "$image_ref" ]]; then
        parse_image_ref "$image_ref"
        PREVIOUS_IMAGE_REF="$image_ref"
        PREVIOUS_IMAGE_ID="${image_id:-$state_id}"
        PREVIOUS_POS_IMAGE="${PARSED_POS_IMAGE:-$state_pos}"
        PREVIOUS_IMAGE_TAG="${PARSED_IMAGE_TAG:-$state_tag}"
        PREVIOUS_IMAGE_DIGEST="${state_digest:-${PARSED_IMAGE_DIGEST:-$image_id}}"
        log "previous release: ref=$PREVIOUS_IMAGE_REF id=${PREVIOUS_IMAGE_ID:-unknown}"
    else
        log "previous release: none (first deploy); rollback image is unavailable until a prior release exists"
    fi
}

take_backup() {
    log "STEP pre-migrate SQLite backup"
    local app_id console status name artifact
    app_id="$("${DC[@]}" ps -q app 2>/dev/null | head -n 1 || true)"
    if [[ -z "$app_id" ]]; then
        # Clean-host bootstrap: the app must exist once so the SQLite volume
        # has a database that can be backed up before the first migration.
        log "no running app container; starting $IMAGE_REF to initialize the SQLite volume"
        run "${DC[@]}" up -d --no-build app
        wait_for_healthy app
        app_id="$("${DC[@]}" ps -q app 2>/dev/null | head -n 1 || true)"
    fi
    [[ -n "$app_id" ]] || die "cannot find an app container for the pre-migrate backup"

    console="$LOG_DIR/backup-$TS.log"
    log "backup: container=$app_id source=/data/database.sqlite dir=$BACKUP_DIR"
    set +e
    SQLITE_CONTAINER="$app_id" \
    SQLITE_CONTAINER_PATH="/data/database.sqlite" \
    BACKUP_DIR="$BACKUP_DIR" \
        bash "$REPO_ROOT/scripts/backup-sqlite.sh" >"$console" 2>&1
    status=$?
    set -e
    cat "$console" | tee -a "$LOG_FILE" >&2

    (( status == 0 )) || die "pre-migrate backup failed; refusing to stop services or migrate"
    name="$(sed -n 's/^\[backup-sqlite\] ok file=\([^ ]*\).*$/\1/p' "$console" | tr -d '\r' | tail -n 1)"
    [[ -n "$name" ]] || die "backup script did not report an artifact; refusing to migrate"
    artifact="$BACKUP_DIR/$name"
    [[ -s "$artifact" ]] || die "backup artifact is missing or empty: $artifact"
    [[ -s "$artifact.sha256" ]] || die "backup checksum sidecar is missing; refusing to migrate"
    [[ -s "$artifact.manifest.json" ]] || die "backup manifest is missing; refusing to migrate"
    run bash -c 'cd "$1" && sha256sum -c "$2.sha256"' _ "$BACKUP_DIR" "$name" \
        || die "backup checksum verification failed; refusing to migrate"
    grep -Eq '"integrity_check"[[:space:]]*:[[:space:]]*"ok"' "$artifact.manifest.json" \
        || die "backup manifest does not report integrity_check=ok"
    grep -Eq '"foreign_key_violations"[[:space:]]*:[[:space:]]*0' "$artifact.manifest.json" \
        || die "backup manifest does not report zero foreign-key violations"

    BACKUP_FILE="$(cd "$BACKUP_DIR" && pwd)/$name"
    BACKUP_SHA256="$(cut -d' ' -f1 "$artifact.sha256")"
    [[ "$BACKUP_SHA256" =~ ^[0-9a-f]{64}$ ]] || die "invalid backup sha256: $BACKUP_SHA256"
    BACKUP_CREATED_EPOCH="$(date -r "$artifact" +%s 2>/dev/null || date +%s)"
    log "pre-migrate backup verified: file=$BACKUP_FILE sha256=$BACKUP_SHA256"
}

write_state() {
    local status="$1" tmp
    mkdir -p "$STATE_DIR"
    tmp="$STATE_FILE.tmp.$$"
    {
        printf '# MinePOS VPS deploy/rollback state. Host-only; contains no secrets.\n'
        printf 'STATE_VERSION=1\n'
        printf 'STATUS=%s\n' "$status"
        printf 'RELEASE_ID=%s\n' "$IMAGE_TAG"
        printf 'STARTED_AT=%s\n' "$DEPLOY_STARTED_AT"
        printf 'DEPLOYED_AT=%s\n' "${DEPLOYED_AT:-}"
        printf 'FINISHED_AT=%s\n' "${FINISHED_AT:-}"
        printf 'DOWNTIME_SECONDS=%s\n' "${DOWNTIME_SECONDS:-}"
        printf 'POS_IMAGE=%s\n' "$POS_IMAGE"
        printf 'IMAGE_TAG=%s\n' "$IMAGE_TAG"
        printf 'IMAGE_REF=%s\n' "$IMAGE_REF"
        printf 'IMAGE_ID=%s\n' "$IMAGE_ID"
        printf 'IMAGE_DIGEST=%s\n' "$IMAGE_DIGEST"
        printf 'PREVIOUS_POS_IMAGE=%s\n' "${PREVIOUS_POS_IMAGE:-}"
        printf 'PREVIOUS_IMAGE_TAG=%s\n' "${PREVIOUS_IMAGE_TAG:-}"
        printf 'PREVIOUS_IMAGE_REF=%s\n' "${PREVIOUS_IMAGE_REF:-}"
        printf 'PREVIOUS_IMAGE_ID=%s\n' "${PREVIOUS_IMAGE_ID:-}"
        printf 'PREVIOUS_IMAGE_DIGEST=%s\n' "${PREVIOUS_IMAGE_DIGEST:-}"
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
        printf 'ROLLBACK_MODE=%s\n' "${ROLLBACK_MODE:-}"
        printf 'ROLLBACK_REASON=%s\n' "${ROLLBACK_REASON:-}"
        printf 'ROLLED_BACK_FROM=%s\n' "${ROLLED_BACK_FROM:-}"
        printf 'DATA_LOSS_WINDOW_SECONDS=%s\n' "${DATA_LOSS_WINDOW_SECONDS:-}"
    } > "$tmp"
    chmod 600 "$tmp" 2>/dev/null || true
    mv -f "$tmp" "$STATE_FILE"
    log "state written: $STATE_FILE status=$status"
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

stop_writers() {
    log "STEP stop writers and app before migration"
    local services=(worker mining-worker scheduler app)
    if [[ "$MINING_ENABLED" == "1" ]]; then
        services=(worker mining-worker datamining scheduler app)
    fi
    run "${DC[@]}" stop "${services[@]}"
    local running
    running="$(docker ps -q --filter "volume=$SQLITE_VOLUME" 2>/dev/null || true)"
    [[ -z "$running" ]] || die "SQLite volume $SQLITE_VOLUME is still in use by running container(s): $running"
    DOWNTIME_STARTED_AT="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    DOWNTIME_STARTED_EPOCH="$(date +%s)"
    log "downtime started: $DOWNTIME_STARTED_AT"
}

start_app_for_migration() {
    log "STEP start app with new image"
    run "${DC[@]}" up -d --no-build app
    wait_for_healthy app
}

run_migrations() {
    [[ -n "${BACKUP_FILE:-}" && -s "$BACKUP_FILE" ]] \
        || die "refusing to migrate without a verified pre-migrate backup"
    [[ -n "${BACKUP_SHA256:-}" ]] \
        || die "refusing to migrate without a backup checksum"
    log "STEP migrate --force (backup=$(basename "$BACKUP_FILE") sha256=$BACKUP_SHA256)"
    run "${DC[@]}" exec -T -u www-data app php artisan migrate --force
}

warm_caches() {
    log "STEP rebuild production caches"
    run "${DC[@]}" exec -T -u www-data app php artisan optimize:clear
    run "${DC[@]}" exec -T -u www-data app php artisan config:cache
    run "${DC[@]}" exec -T -u www-data app php artisan route:cache
    run "${DC[@]}" exec -T -u www-data app php artisan view:cache
    run "${DC[@]}" exec -T app php artisan filament:upgrade
    run "${DC[@]}" exec -T app php artisan filament:assets --force
    run "${DC[@]}" exec -T app php artisan storage:link
}

start_services() {
    log "STEP start all services"
    run "${DC[@]}" up -d --no-build
    run "${DC[@]}" exec -T -u www-data app php artisan queue:restart
    local service
    for service in app worker mining-worker scheduler; do
        wait_for_healthy "$service"
    done
    if [[ "$MINING_ENABLED" == "1" ]]; then
        wait_for_healthy datamining
    fi
}

run_post_deploy_checks() {
    log "STEP post-deploy checks"
    if [[ "$DEPLOY_SKIP_DOCTOR" == "1" ]]; then
        log "WARN: profile:check/db:doctor skipped by DEPLOY_SKIP_DOCTOR=1"
        return 0
    fi
    run "${DC[@]}" exec -T -u www-data app php artisan profile:check
    run "${DC[@]}" exec -T -u www-data app php artisan db:doctor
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

finish_deploy() {
    FINISHED_AT="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    DEPLOYED_AT="$FINISHED_AT"
    if [[ -n "$DOWNTIME_STARTED_EPOCH" ]]; then
        DOWNTIME_SECONDS="$(( $(date +%s) - DOWNTIME_STARTED_EPOCH ))"
    fi
    write_state deployed
    run "${DC[@]}" ps || log "WARN: docker compose ps failed; state and health checks already passed"
    log "deploy ok image=$IMAGE_REF digest=$IMAGE_DIGEST backup=$BACKUP_FILE downtime_seconds=$DOWNTIME_SECONDS"
    log "next: verify login/cashier flow, then take a post-deploy backup"
    log "rollback command: bash scripts/rollback-vps.sh --yes"
}

main() {
    case "${1:-}" in
        -h|--help)
            usage
            exit 0
            ;;
        "")
            ;;
        *)
            die "unknown argument: $1"
            ;;
    esac

    mkdir -p "$LOG_DIR" "$STATE_DIR"
    LOG_FILE="$LOG_FILE_DEFAULT"
    : >> "$LOG_FILE"
    chmod 600 "$LOG_FILE" 2>/dev/null || true
    DEPLOY_STARTED_AT="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    trap on_exit EXIT

    preflight
    acquire_lock

    log "deploy start image=$POS_IMAGE:$IMAGE_TAG tag=$IMAGE_TAG host=$(hostname 2>/dev/null || echo unknown)"
    log "log=$LOG_FILE state=$STATE_FILE backup_dir=$BACKUP_DIR"

    build_or_pull
    resolve_image_digest
    capture_previous_release
    take_backup
    write_state in_progress

    stop_writers
    start_app_for_migration
    run_migrations
    warm_caches
    start_services
    run_post_deploy_checks
    smoke
    finish_deploy
}

main "$@"
