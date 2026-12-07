# MinePOS VPS monitoring baseline (P5-07)

Static configuration and read-only collectors for the single-instance SQLite
VPS topology. **This baseline has not been deployed or run against a live
VPS.** Docker, Prometheus, blackbox_exporter, and node_exporter are not
installed in the development environment, so the checks in this task are
configuration/static plus a hermetic collector test.

## Signals covered

| Requirement | Source | Alert |
|---|---|---|
| Health endpoint `/up` | blackbox_exporter HTTP probe of `http://app:80/up` | `MineposHealthEndpointDown`, `MineposHealthEndpointSlow` |
| Disk space | `minepos_disk_avail_bytes` / `minepos_disk_total_bytes` | `MineposDiskSpaceLow`, `MineposDiskSpaceCritical` |
| SQLite WAL size | `minepos_sqlite_wal_bytes` (stat of `/data/database.sqlite-wal`) | `MineposSqliteWalLarge`, `MineposSqliteWalCritical` |
| `SQLITE_BUSY` / SQLite errors | grep-style log line scan of `app`, `worker`, `mining-worker`, `scheduler` | `MineposSqliteBusySpike`, `MineposSqliteErrors` |
| Queue backlog | `minepos_queue_backlog` from the `jobs` table | `MineposQueueBacklogHigh`, `MineposQueueBacklogCritical` |
| Failed jobs | `minepos_failed_jobs` from the `failed_jobs` table | `MineposFailedJobs`, `MineposFailedJobsCritical` |
| Backup age | newest `sqlite-*.sqlite` mtime in `/backups` | `MineposBackupMissing`, `MineposBackupTooOld`, `MineposBackupCritical` |
| Collector health | `minepos_collector_last_success_timestamp_seconds` | `MineposCollectorStale`, `MineposCollectorMissing` |

Every alert has a severity label, a numeric threshold, a `for` duration, and
a runbook anchor in [RUNBOOK.md](RUNBOOK.md). There is no alert without a
runbook action.

## Files

| File | Purpose |
|---|---|
| `prometheus.yml` | Scrape Prometheus itself, the `/up` probe, and node_exporter textfile metrics |
| `alerts.yml` | Prometheus alert rules and thresholds |
| `blackbox.yml` | HTTP probe module for `/up` (200 only, no redirects) |
| `docker-compose.monitoring.yml` | Optional Prometheus + blackbox + node_exporter stack on the existing VPS network |
| `minepos-metrics.php` | Read-only SQLite/queue/failed-job/backup/disk/log collector |
| `run-monitor.sh` | Cron/timer wrapper for the collector |
| `monitoring.env.example` | Non-secret compose settings |
| `RUNBOOK.md` | Alert meanings, verification commands, and remediation steps |

## Metrics contract

The collector emits Prometheus textfile metrics on stdout or to an atomically
replaced file:

```
minepos_sqlite_db_bytes{path="/data/database.sqlite"}
minepos_sqlite_wal_bytes{path="/data/database.sqlite"}
minepos_sqlite_shm_bytes{path="/data/database.sqlite"}
minepos_sqlite_schema_ready
minepos_queue_backlog
minepos_queue_oldest_job_age_seconds
minepos_failed_jobs
minepos_failed_jobs_latest_age_seconds
minepos_disk_avail_bytes{path="..."}
minepos_disk_total_bytes{path="..."}
minepos_backup_present{dir="/backups"}
minepos_backup_count{dir="/backups"}
minepos_backup_age_seconds{dir="/backups"}
minepos_backup_latest_bytes{dir="/backups"}
minepos_log_scan_enabled
minepos_log_scanned_bytes
minepos_sqlite_busy_events
minepos_sqlite_error_events
minepos_collector_errors
minepos_collector_last_success_timestamp_seconds
```

The collector opens SQLite with `Pdo\Sqlite::OPEN_READONLY` and
`PRAGMA query_only = ON`. It runs only `SELECT` and read-only `PRAGMA`
statements; it never migrates, writes, checkpoints, vacuums, or truncates the
database. `minepos_backup_age_seconds` is `-1` when the backup directory has no
matching backup.

## Stack installation (not executed here)

Prerequisites: the `minepos-vps` compose project is already running, and its
Docker network and `minepos-data` volume exist.

```sh
cd /srv/minepos

# Non-secret compose settings; never commit the copied file.
cp docker/monitoring/monitoring.env.example .env.monitoring

# Directory read by node_exporter and written by the collector (run as root).
install -d -m 0755 /var/lib/minepos-monitoring/textfile

docker compose --env-file .env.monitoring \
  -f docker/monitoring/docker-compose.monitoring.yml up -d

curl -fsS http://127.0.0.1:9090/-/ready
curl -fsS http://127.0.0.1:9100/metrics | grep '^minepos_' || true
```

The Prometheus UI is published on loopback only (`127.0.0.1:9090` by default).
Alert delivery is intentionally not configured here: route `ALERTS` through
the operator's existing Alertmanager/notification integration. No receiver URL,
webhook, token, or password is stored in this repository.

### Collector timer

The log scan needs the host `docker compose logs` stream, so the collector runs
from a host cron/systemd timer rather than a long-running compose service. Run
it every minute after the app stack is healthy:

```sh
set -euo pipefail
cd /srv/minepos

docker compose -f docker-compose.vps.yml logs --since 15m --no-color \
    app worker mining-worker scheduler 2>&1 \
  | docker run --rm -i --user 0:0 \
      -v minepos-vps_minepos-data:/data:ro \
      -v "${MINEPOS_BACKUP_PATH:-/srv/minepos/backups}:/backups:ro" \
      -v /var/lib/minepos-monitoring/textfile:/textfile \
      "${POS_IMAGE:-minepos-vps}:${IMAGE_TAG:-latest}" \
      php /var/www/html/docker/monitoring/minepos-metrics.php \
        --log-stdin \
        --db=/data/database.sqlite \
        --backup-dir=/backups \
        --output=/textfile/minepos.prom
```

Notes:

- The database and backup mounts are read-only (`:ro`). The only writable mount
  is the textfile directory.
- The container runs as root only because the P5-06 backup directory is
  created with a restrictive umask; it still has read-only access to `/data`
  and `/backups`. If the host backup directory is made readable by UID 82, add
  `--user 82:82` instead.
- `set -o pipefail` is required so a failed `docker compose logs` does not look
  like a successful collection.
- The collector replaces `minepos.prom` atomically, so node_exporter never
  reads a partially written file.
- A failed collection still writes diagnostics and exits non-zero; the
  `MineposCollectorStale`/`MineposCollectorMissing` alerts catch a timer that
  is not running.

## Validation performed in this task

```sh
php -l docker/monitoring/minepos-metrics.php
bash -n docker/monitoring/run-monitor.sh
python -c "import yaml; ..."   # PyYAML parse of all YAML files
php vendor/bin/phpunit tests/Feature/Vps/MonitoringConfigTest.php
php vendor/bin/pint --test tests/Feature/Vps/MonitoringConfigTest.php \
  tests/Feature/Vps/Support/MiniYaml.php
```

The PHPUnit test is hermetic: it parses the YAML files, checks required
metrics/thresholds and runbook anchors, scans configured files for secrets and
destructive commands, and runs the collector against a temporary SQLite
database with a real WAL file. It does not contact Docker, Prometheus, or a
live VPS.

## Not verified / residual risks

1. No live Prometheus, blackbox_exporter, node_exporter, Alertmanager, cron
   timer, or Docker stack was started or validated.
2. No alert was fired against a real VPS. The WAL threshold was exercised only
   by static config checks and the hermetic collector test.
3. `promtool check rules`, `promtool check config`, and `docker compose config`
   were not available in this environment. YAML was parsed with PyYAML and
   structural invariants were asserted by PHPUnit.
4. The external network/volume names assume the compose project remains named
   `minepos-vps` (`docker-compose.vps.yml` sets `name: minepos-vps`). Update
   `MINEPOS_NETWORK` if the project name changes.
5. Alert delivery is a deployment responsibility; this baseline stops at
   Prometheus rules and runbook actions.
