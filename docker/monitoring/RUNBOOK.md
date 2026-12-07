# MinePOS VPS monitoring runbook (P5-07)

This runbook is part of the static monitoring baseline. Every alert in
`alerts.yml` links to an anchor below. The thresholds are duplicated in the
matrix and in `alerts.yml`; change both in the same commit.

The commands are written for the VPS host and the compose project
`minepos-vps`:

```sh
cd /srv/minepos
COMPOSE="docker compose -f docker-compose.vps.yml"
```

They are read-only unless a step is explicitly labelled **remediation**.
Never delete or edit `/data/database.sqlite`, `-wal`, or `-shm` by hand; a
missing WAL can lose committed transactions. Take a fresh backup before any
maintenance that stops the app, worker, or scheduler.

## Threshold matrix

| Alert | Signal | Threshold | For | Severity |
|---|---|---|---|---|
| `MineposHealthEndpointDown` | `/up` probe | `probe_success == 0` | 2m | critical |
| `MineposHealthEndpointSlow` | `/up` probe duration | `probe_duration_seconds > 2.5` | 5m | warning |
| `MineposDiskSpaceLow` | disk free ratio | `< 0.15` | 10m | warning |
| `MineposDiskSpaceCritical` | disk free ratio | `< 0.05` | 5m | critical |
| `MineposSqliteWalLarge` | WAL size | `> 67108864` bytes (64 MiB) | 10m | warning |
| `MineposSqliteWalCritical` | WAL size | `> 268435456` bytes (256 MiB) | 5m | critical |
| `MineposSqliteBusySpike` | busy log lines | `max_over_time(...[10m]) > 3` | 5m | warning |
| `MineposSqliteErrors` | SQLite error log lines | `max_over_time(...[10m]) > 0` | 2m | critical |
| `MineposCollectorStale` | collector success age | `> 300` seconds | 5m | warning |
| `MineposCollectorMissing` | collector metric presence | `absent(...)` | 10m | critical |
| `MineposQueueBacklogHigh` | queued jobs | `> 100` | 10m | warning |
| `MineposQueueBacklogCritical` | queued jobs | `> 500` | 20m | critical |
| `MineposFailedJobs` | failed jobs | `> 0` | 5m | warning |
| `MineposFailedJobsCritical` | failed jobs | `> 10` | 5m | critical |
| `MineposBackupMissing` | backup count | `== 0` | 10m | critical |
| `MineposBackupTooOld` | newest backup age | `> 93600` seconds (26h) | 10m | warning |
| `MineposBackupCritical` | newest backup age | `> 172800` seconds (48h) | 10m | critical |

## Availability

<a id="health-endpoint-down"></a>

### MineposHealthEndpointDown

The blackbox probe could not get HTTP 200 from `http://app:80/up` for two
minutes. This is the public application health contract, not a full database
check.

**Immediate action**

1. Confirm from the host (bypassing the TLS proxy):

   ```sh
   curl -fsS -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8080/up
   ```

2. Inspect service state and recent app logs:

   ```sh
   $COMPOSE ps
   $COMPOSE logs --since=15m app | tail -n 100
   ```

3. Check that PHP-FPM and NGINX are running inside the container and that the
   data volume is mounted:

   ```sh
   $COMPOSE exec app sh -c 'ps; ls -l /data/database.sqlite'
   ```

4. If the app is wedged, capture the logs first and then restart only the app
   service (**remediation**):

   ```sh
   $COMPOSE restart app
   ```

5. If `/up` recovers, verify the dashboard and a read query before closing the
   alert. If it does not recover, escalate with the logs and the output of
   `php artisan db:doctor`.

<a id="health-endpoint-slow"></a>

### MineposHealthEndpointSlow

The health probe is succeeding but taking longer than 2.5 seconds for five
minutes. A slow `/up` usually means PHP-FPM saturation, disk I/O wait, or a
database lock that the health route touches.

**Immediate action**

1. Check container CPU, memory, and I/O:

   ```sh
   docker stats --no-stream
   $COMPOSE logs --since=15m app | tail -n 100
   ```

2. Run the read-only database doctor:

   ```sh
   $COMPOSE exec -u www-data app php artisan db:doctor
   ```

3. Check host load and disk latency:

   ```sh
   uptime
   df -h
   ```

4. If the cause is a runaway worker or a stuck request, capture the evidence
   and restart that service during a low-traffic window (**remediation**).

## Capacity

<a id="disk-space-low"></a>

### MineposDiskSpaceLow

The filesystem holding the SQLite database or the backup directory has less
than 15 percent free for ten minutes. SQLite needs room for the WAL and for
temporary files; a full disk can turn into `SQLITE_FULL` or corruption.

**Immediate action**

1. Identify the full filesystem and the largest consumers:

   ```sh
   df -h
   du -sh /srv/minepos/backups 2>/dev/null
   docker system df
   ```

2. Confirm the live database is not being copied or vacuumed into the same
   filesystem. Do **not** delete or truncate `database.sqlite*` to reclaim
   space.

3. Move older backups off-box or apply the documented backup retention
   (**remediation** on backup files only). Keep at least the newest verified
   backup.

4. Expand the volume or free host space. Then confirm `df -h` is below the
   threshold and the collector reports a healthy ratio.

<a id="disk-space-critical"></a>

### MineposDiskSpaceCritical

Less than 5 percent free for five minutes. Treat this as an outage risk: stop
non-essential writes, protect the latest backup, and free space before SQLite
returns `SQLITE_FULL`.

**Immediate action**

1. Run the checks from `#disk-space-low` immediately.
2. Stop optional work that writes large files (exports, mining) while keeping
   the app and queue available if possible (**remediation**).
3. Take or copy a verified backup to another host immediately.
4. Never remove `-wal`/`-shm` files by hand. If SQLite is already failing,
   follow `#sqlite-errors` and restore from a verified backup only after
   preserving the broken files for investigation.

<a id="sqlite-wal-large"></a>

### MineposSqliteWalLarge

The WAL file is larger than 64 MiB for ten minutes. SQLite normally
checkpoints automatically; a large WAL usually means a long-lived reader, a
long transaction, or sustained write pressure.

**Immediate action**

1. Inspect sizes and the read-only doctor:

   ```sh
   $COMPOSE exec app ls -lh /data/database.sqlite*
   $COMPOSE exec -u www-data app php artisan db:doctor
   ```

2. Look for long-lived processes holding the database open:

   ```sh
   $COMPOSE exec app sh -c 'ls -l /proc/*/fd 2>/dev/null | grep database.sqlite' || true
   ```

3. Check worker/scheduler logs for a stuck job or a long transaction:

   ```sh
   $COMPOSE logs --since=30m worker mining-worker scheduler | tail -n 150
   ```

4. Do not delete the WAL. If a worker is stuck, restart that worker during a
   low-traffic window and let SQLite checkpoint naturally (**remediation**).

<a id="sqlite-wal-critical"></a>

### MineposSqliteWalCritical

The WAL is larger than 256 MiB for five minutes. This can exhaust disk and
indicates that checkpointing is not keeping up.

**Immediate action**

1. Follow `#sqlite-wal-large` and `#disk-space-critical`.
2. Stop large write workloads (exports/mining) and capture logs.
3. Take a verified backup if the database is still readable.
4. Restart idle PHP workers/scheduler one at a time to release stale readers
   (**remediation**). Do not run `VACUUM`, do not delete WAL, and do not
   checkpoint under heavy load.

## SQLite health

<a id="sqlite-busy-spike"></a>

### MineposSqliteBusySpike

More than three `SQLITE_BUSY` or "database is locked" lines appeared in the
scanned 10-minute log window. The application retries `SQLITE_BUSY`, so a
small number can be normal; a spike means writers are contending or a
transaction is held too long.

**Immediate action**

1. Confirm the busy timeout and transaction mode in the running container:

   ```sh
   $COMPOSE exec app sh -c 'printenv DB_SQLITE_BUSY_TIMEOUT DB_SQLITE_TRANSACTION_MODE'
   ```

   Expected: `5000` and `IMMEDIATE`.

2. Run the read-only doctor and inspect recent worker logs:

   ```sh
   $COMPOSE exec -u www-data app php artisan db:doctor
   $COMPOSE logs --since=30m worker mining-worker scheduler | grep -Ei 'SQLITE_BUSY|database is (locked|busy)' | tail -n 50
   ```

3. Look for a long-running job or an open transaction. Restart only the
   affected worker after the evidence is captured (**remediation**).

4. If the spike continues with no long job, escalate with the log excerpt and
   the `db:doctor` output.

<a id="sqlite-errors"></a>

### MineposSqliteErrors

A SQLite corruption, I/O, full, or read-only error line was detected. These
errors are not retried like `SQLITE_BUSY`; treat this as a data-safety alert.

**Immediate action**

1. Capture the exact error line and stop writes if corruption is indicated:

   ```sh
   $COMPOSE logs --since=30m app worker mining-worker scheduler | grep -Ei 'SQLITE_(CORRUPT|IOERR|FULL|READONLY)|disk I/O error|malformed|readonly' | tail -n 100
   ```

2. Run the read-only doctor:

   ```sh
   $COMPOSE exec -u www-data app php artisan db:doctor
   ```

3. Verify the newest backup checksum and integrity **without overwriting the
   live database**:

   ```sh
   ls -lh /srv/minepos/backups
   ./scripts/restore-sqlite.sh /srv/minepos/backups/<newest>.sqlite /tmp/restore-check.sqlite
   ```

   Use a throwaway path such as `/tmp/restore-check.sqlite`; never point the
   restore at `/data/database.sqlite`.

4. If the live database is corrupt, preserve it for analysis and restore from
   the last verified backup following `#backup-critical`. Escalate to the
   database owner before replacing production data.

<a id="collector-stale"></a>

### MineposCollectorStale

Prometheus has not seen a fresh `minepos_collector_last_success_timestamp_seconds`
for five minutes. The alert rules cannot evaluate disk, WAL, queue, failed-job,
or backup state without the textfile metrics.

**Immediate action**

1. Check the timer/cron entry and the textfile directory:

   ```sh
   systemctl list-timers --all | grep -i minepos || true
   ls -l /var/lib/minepos-monitoring/textfile
   ```

2. Run one collection pass manually and read the error output:

   ```sh
   MINEPOS_METRICS_OUTPUT=- ./docker/monitoring/run-monitor.sh
   ```

3. Confirm node_exporter can read the directory and Prometheus reports the
   `minepos-metrics` target as UP:

   ```sh
   curl -fsS http://127.0.0.1:9090/api/v1/targets | head -c 2000
   ```

4. Fix permissions, the volume mount, or the timer definition
   (**remediation**). The next successful run must set
   `minepos_collector_errors 0`.

<a id="collector-missing"></a>

### MineposCollectorMissing

The collector metric has never appeared in Prometheus. The monitoring stack is
misconfigured or the collector has not been installed.

**Immediate action**

1. Verify the monitoring stack is running and the network is shared:

   ```sh
   docker compose -f docker/monitoring/docker-compose.monitoring.yml ps
   docker network inspect minepos-vps_minepos --format '{{range .Containers}}{{.Name}} {{end}}'
   ```

2. Verify node_exporter is scraping the textfile directory and Prometheus is
   scraping `node-exporter:9100`:

   ```sh
   curl -fsS http://127.0.0.1:9100/metrics | grep '^minepos_'
   ```

3. Install/enable the collector timer as documented in
   `docker/monitoring/README.md`, run one pass, and refresh the Prometheus
   target page. This is deployment work; it is not performed by P5-07.

## Queue and jobs

<a id="queue-backlog-high"></a>

### MineposQueueBacklogHigh

More than 100 jobs have been queued for ten minutes. A short burst is normal;
a sustained backlog means the worker is down, slow, or starved.

**Immediate action**

1. Check the worker and queue size:

   ```sh
   $COMPOSE ps worker
   $COMPOSE exec -u www-data app php artisan queue:monitor default,exports
   $COMPOSE logs --since=30m worker | tail -n 150
   ```

2. Check host CPU, memory, and disk:

   ```sh
   docker stats --no-stream
   df -h
   ```

3. If the worker is stopped or crash-looping, restart it after capturing the
   logs (**remediation**). If it is running but slow, identify the slow job in
   the logs before changing timeouts.

<a id="queue-backlog-critical"></a>

### MineposQueueBacklogCritical

More than 500 jobs have been queued for twenty minutes. Assume user-visible
delays (exports, stock release, notifications) unless proven otherwise.

**Immediate action**

1. Follow `#queue-backlog-high` immediately.
2. Stop new bulk work (exports/mining) if the worker is saturated
   (**remediation**).
3. Check for a stuck job with a long timeout and inspect worker logs around the
   oldest `available_at` time.
4. After the worker drains, confirm `minepos_queue_backlog` falls below 100 and
   the oldest job age returns to normal.

<a id="failed-jobs"></a>

### MineposFailedJobs

At least one job is in `failed_jobs`. A single failure may be a bad payload;
a growing count usually means a code or dependency problem.

**Immediate action**

1. List failed jobs and read the exception:

   ```sh
   $COMPOSE exec -u www-data app php artisan queue:failed
   ```

2. Fix the underlying cause before retrying. Retry one job at a time
   (**remediation**):

   ```sh
   $COMPOSE exec -u www-data app php artisan queue:retry <id>
   ```

3. Do not use `queue:flush` or `queue:clear` as a monitoring response; failed
   evidence must be triaged first.

<a id="failed-jobs-critical"></a>

### MineposFailedJobsCritical

More than ten failed jobs. Treat this as a systemic failure and preserve the
failed rows for diagnosis.

**Immediate action**

1. Follow `#failed-jobs` and capture the full exception list.
2. Compare the failure timestamps with recent deployments, configuration
   changes, disk/WAL alerts, and database errors.
3. Pause non-essential queue producers if failures are still accumulating
   (**remediation**).
4. Escalate with the failure window, affected queues, and the first full
   exception trace.

## Backup

<a id="backup-missing"></a>

### MineposBackupMissing

No `sqlite-*.sqlite` backup exists in the configured backup directory. This is
a data-loss risk even while the application is healthy.

**Immediate action**

1. Check the backup mount, directory, and timer:

   ```sh
   ls -la /srv/minepos/backups
   systemctl list-timers --all | grep -i minepos || true
   $COMPOSE logs --since=24h scheduler | tail -n 100
   ```

2. Run the backup script manually and verify the checksum sidecar:

   ```sh
   SQLITE_DB_PATH=/data/database.sqlite ./scripts/backup-sqlite.sh
   ls -lh /srv/minepos/backups
   ```

3. Confirm the file is readable by the monitoring user and copy it off-box.
   Do not leave the only copy on the same VPS.

<a id="backup-too-old"></a>

### MineposBackupTooOld

The newest backup is older than 26 hours. The daily job missed at least one
run; RPO is no longer guaranteed.

**Immediate action**

1. Follow `#backup-missing` to inspect the schedule and directory.
2. Run a fresh backup and verify its checksum.
3. Check scheduler health and `php artisan schedule:list` for the backup entry
   (P5-09 owns the final scheduled verification).
4. If the backup succeeds, copy it off-box and record the actual RPO gap.

<a id="backup-critical"></a>

### MineposBackupCritical

The newest backup is older than 48 hours. Assume the backup pipeline has been
broken for at least two days; do not perform destructive maintenance until a
verified backup exists.

**Immediate action**

1. Run `#backup-too-old` now and take a fresh backup.
2. Verify the backup without touching production:

   ```sh
   ./scripts/restore-sqlite.sh /srv/minepos/backups/<newest>.sqlite /tmp/restore-check.sqlite
   ```

   Then check row counts and `PRAGMA integrity_check;` on the throwaway copy.
3. Copy the verified backup off-box and escalate the missed RPO window.
4. If backups fail because the disk is full, resolve `#disk-space-critical`
   first, then retry the backup.

## Alert delivery

Prometheus evaluates these rules and exposes the `ALERTS` series. Route them
through the operator's existing Alertmanager or notification integration; no
receiver URL or credential is committed in this repository. The
`runbook_url` annotations use repository-relative paths so the on-call
engineer can open the matching section from the deployed checkout.
