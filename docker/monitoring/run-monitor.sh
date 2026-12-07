#!/usr/bin/env bash
#
# Run one read-only MinePOS metrics collection pass.
#
# Typical host cron/systemd usage (logs are scanned from stdin):
#
#   set -o pipefail
#   docker compose -f docker-compose.vps.yml logs --since 15m --no-color \
#       app worker mining-worker scheduler 2>&1 \
#     | MINEPOS_LOG_STDIN=1 MINEPOS_METRICS_OUTPUT=/var/lib/minepos-monitoring/textfile/minepos.prom \
#       ./docker/monitoring/run-monitor.sh
#
# The wrapper only forwards safe defaults to minepos-metrics.php; it never
# touches the database or deletes anything.
#
# Environment:
#   MINEPOS_DB_PATH         default /data/database.sqlite
#   MINEPOS_BACKUP_DIR      default /backups
#   MINEPOS_METRICS_OUTPUT  default - (stdout)
#   MINEPOS_METRICS_FORMAT  default prometheus
#   MINEPOS_LOG_FILE        optional log file to scan
#   MINEPOS_LOG_STDIN       1 to scan piped logs from stdin
#   PHP_BIN                 default php
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PHP_BIN="${PHP_BIN:-php}"

args=(
    "--db=${MINEPOS_DB_PATH:-/data/database.sqlite}"
    "--backup-dir=${MINEPOS_BACKUP_DIR:-/backups}"
    "--output=${MINEPOS_METRICS_OUTPUT:--}"
    "--format=${MINEPOS_METRICS_FORMAT:-prometheus}"
)

if [[ -n "${MINEPOS_LOG_FILE:-}" ]]; then
    args+=("--log-file=${MINEPOS_LOG_FILE}")
fi

if [[ "${MINEPOS_LOG_STDIN:-0}" == "1" ]]; then
    args+=("--log-stdin")
fi

exec "$PHP_BIN" "$SCRIPT_DIR/minepos-metrics.php" "${args[@]}" "$@"
