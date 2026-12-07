#!/usr/bin/env php
<?php

declare(strict_types=1);

use Pdo\Sqlite;

/**
 * Read-only MinePOS VPS metrics collector (P5-07).
 *
 * Emits Prometheus textfile metrics (or JSON for debugging) for:
 *   - SQLite database, WAL, and SHM size;
 *   - free/total disk bytes for the database and backup directories;
 *   - database queue backlog and oldest queued-job age;
 *   - failed job count and age of the latest failure;
 *   - newest backup age, backup count, and newest backup size;
 *   - SQLITE_BUSY and SQLite error counts from a log file or stdin.
 *
 * Safety contract:
 *   - the SQLite handle is opened with OPEN_READONLY plus query_only=ON;
 *   - every SQL statement is SELECT or a read-only PRAGMA;
 *   - the script never migrates, checkpoints, vacuums, or writes the database;
 *   - the only file written is the requested metrics output, atomically.
 *
 * Usage:
 *   php minepos-metrics.php [options]
 *
 *   --db=PATH              SQLite database (env MINEPOS_DB_PATH / DB_DATABASE,
 *                          default /data/database.sqlite)
 *   --backup-dir=PATH      backup directory (env MINEPOS_BACKUP_DIR, default
 *                          /backups)
 *   --log-file=PATH        scan this log file for SQLite busy/error lines
 *   --log-stdin            scan logs from stdin instead of --log-file
 *   --log-max-bytes=N      maximum log bytes scanned (default 16777216)
 *   --output=PATH|-        output file or stdout (env MINEPOS_METRICS_OUTPUT,
 *                          default -)
 *   --format=prometheus|json
 *   --now=UNIX             evaluation timestamp (default time())
 *   --help
 *
 * Exit code is 0 when every configured source was read, 2 otherwise. Metrics
 * are still emitted on partial failure so the alert rules can see collector
 * staleness or a missing backup/database.
 */
const BUSY_PATTERN = '/\b(?:SQLITE_BUSY(?:_[A-Z]+)?|database(?: (?:file|table|schema))? is (?:locked|busy))\b/i';
const ERROR_PATTERN = '/\b(?:SQLITE_CORRUPT(?:_[A-Z]+)?|SQLITE_IOERR(?:_[A-Z]+)?|SQLITE_FULL|SQLITE_READONLY(?:_[A-Z]+)?|disk I\/O error|database disk image is malformed|database or disk is full|attempt to write a readonly database)\b/i';
const DEFAULT_LOG_MAX_BYTES = 16 * 1024 * 1024;

exit(main($argv));

/**
 * @param  array<int, string>  $argv
 */
function main(array $argv): int
{
    try {
        $options = parseOptions($argv);
    } catch (Throwable $exception) {
        fwrite(STDERR, 'minepos-metrics: '.$exception->getMessage().PHP_EOL);

        return 2;
    }

    if ($options['help']) {
        fwrite(STDOUT, usage());

        return 0;
    }

    $errors = [];

    $database = collectDatabaseMetrics($options['db'], $options['now'], $errors);
    $disk = collectDiskMetrics($options['db'], $options['backup-dir'], $errors);
    $backups = collectBackupMetrics($options['backup-dir'], $options['now'], $errors);
    $log = collectLogMetrics($options, $errors);

    $metrics = [
        'collected_at' => $options['now'],
        'database' => $database,
        'disk' => $disk,
        'backups' => $backups,
        'log' => $log,
        'errors' => $errors,
    ];

    $output = $options['format'] === 'json'
        ? renderJson($metrics)
        : renderPrometheus($metrics);

    try {
        writeOutput($options['output'], $output);
    } catch (Throwable $exception) {
        fwrite(STDERR, 'minepos-metrics: '.$exception->getMessage().PHP_EOL);

        return 2;
    }

    foreach ($errors as $error) {
        fwrite(STDERR, 'minepos-metrics: '.$error.PHP_EOL);
    }

    return $errors === [] ? 0 : 2;
}

/**
 * @param  array<int, string>  $argv
 * @return array{db: string, backup-dir: string, log-file: string, log-stdin: bool, output: string, format: string, now: int, log-max-bytes: int, help: bool}
 */
function parseOptions(array $argv): array
{
    $options = [
        'db' => envValue('MINEPOS_DB_PATH') ?: envValue('DB_DATABASE') ?: '/data/database.sqlite',
        'backup-dir' => envValue('MINEPOS_BACKUP_DIR') ?: '/backups',
        'log-file' => envValue('MINEPOS_LOG_FILE'),
        'log-stdin' => false,
        'output' => envValue('MINEPOS_METRICS_OUTPUT') ?: '-',
        'format' => 'prometheus',
        'now' => time(),
        'log-max-bytes' => DEFAULT_LOG_MAX_BYTES,
        'help' => false,
    ];

    foreach (array_slice($argv, 1) as $argument) {
        if ($argument === '--help' || $argument === '-h') {
            $options['help'] = true;

            continue;
        }

        if ($argument === '--log-stdin') {
            $options['log-stdin'] = true;

            continue;
        }

        if (preg_match('/^--([a-z-]+)=(.*)$/s', $argument, $matches) !== 1) {
            throw new InvalidArgumentException('unknown option: '.$argument);
        }

        $name = $matches[1];
        $value = $matches[2];

        switch ($name) {
            case 'db':
                $options['db'] = $value;
                break;
            case 'backup-dir':
                $options['backup-dir'] = $value;
                break;
            case 'log-file':
                $options['log-file'] = $value;
                break;
            case 'output':
                $options['output'] = $value;
                break;
            case 'format':
                $options['format'] = $value;
                break;
            case 'log-max-bytes':
                if (preg_match('/^\d+$/', $value) !== 1 || (int) $value < 1) {
                    throw new InvalidArgumentException('--log-max-bytes must be a positive integer');
                }
                $options['log-max-bytes'] = (int) $value;
                break;
            case 'now':
                if (preg_match('/^\d+$/', $value) !== 1) {
                    throw new InvalidArgumentException('--now must be a Unix timestamp');
                }
                $options['now'] = (int) $value;
                break;
            default:
                throw new InvalidArgumentException('unknown option: --'.$name);
        }
    }

    if (! in_array($options['format'], ['prometheus', 'json'], true)) {
        throw new InvalidArgumentException('--format must be prometheus or json');
    }

    if ($options['log-stdin'] && $options['log-file'] !== '') {
        throw new InvalidArgumentException('use either --log-stdin or --log-file, not both');
    }

    if ($options['db'] === '') {
        throw new InvalidArgumentException('--db must not be empty');
    }

    return $options;
}

function usage(): string
{
    return <<<'TEXT'
MinePOS read-only metrics collector

Usage:
  php minepos-metrics.php [--db=PATH] [--backup-dir=PATH]
                          [--log-file=PATH | --log-stdin]
                          [--log-max-bytes=N] [--output=PATH|-]
                          [--format=prometheus|json] [--now=UNIX]

Defaults come from MINEPOS_DB_PATH (or DB_DATABASE), MINEPOS_BACKUP_DIR,
MINEPOS_LOG_FILE, and MINEPOS_METRICS_OUTPUT. The database is opened
read-only; no migration, checkpoint, vacuum, or write statement is executed.

TEXT;
}

function envValue(string $name): string
{
    $value = getenv($name);

    return $value === false ? '' : $value;
}

/**
 * @param  array<int, string>  $errors
 * @return array<string, mixed>
 */
function collectDatabaseMetrics(string $dbPath, int $now, array &$errors): array
{
    $result = [
        'path' => $dbPath,
        'db_bytes' => 0,
        'wal_bytes' => 0,
        'shm_bytes' => 0,
        'queue_backlog' => 0,
        'queue_oldest_job_age_seconds' => 0,
        'failed_jobs' => 0,
        'failed_jobs_latest_age_seconds' => 0,
        'schema_ready' => 0,
    ];

    // Read file sizes before opening SQLite so a read-only open cannot race a
    // checkpoint measurement.
    clearstatcache(true, $dbPath);

    if (is_file($dbPath)) {
        $result['db_bytes'] = max(0, (int) filesize($dbPath));
    } else {
        $errors[] = 'database file not found: '.$dbPath;

        return $result;
    }

    foreach (['wal' => 'wal_bytes', 'shm' => 'shm_bytes'] as $suffix => $key) {
        $path = $dbPath.'-'.$suffix;
        clearstatcache(true, $path);
        $result[$key] = is_file($path) ? max(0, (int) filesize($path)) : 0;
    }

    try {
        $pdo = openReadOnlySqlite($dbPath);
    } catch (Throwable $exception) {
        $errors[] = 'sqlite open failed: '.$exception->getMessage();

        return $result;
    }

    $jobsReady = tableExists($pdo, 'jobs');
    $failedReady = tableExists($pdo, 'failed_jobs');
    $result['schema_ready'] = $jobsReady && $failedReady ? 1 : 0;

    if ($jobsReady) {
        $result['queue_backlog'] = (int) $pdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn();

        $oldest = $pdo->query('SELECT MIN(available_at) FROM jobs')->fetchColumn();

        if ($oldest !== null && $oldest !== false && is_numeric($oldest)) {
            $result['queue_oldest_job_age_seconds'] = max(0, $now - (int) $oldest);
        }
    } else {
        $errors[] = 'jobs table is missing';
    }

    if ($failedReady) {
        $result['failed_jobs'] = (int) $pdo->query('SELECT COUNT(*) FROM failed_jobs')->fetchColumn();

        $latest = $pdo->query('SELECT MAX(failed_at) FROM failed_jobs')->fetchColumn();

        if (is_string($latest) && $latest !== '') {
            $timestamp = strtotime($latest.' UTC');

            if ($timestamp !== false) {
                $result['failed_jobs_latest_age_seconds'] = max(0, $now - $timestamp);
            }
        }
    } else {
        $errors[] = 'failed_jobs table is missing';
    }

    return $result;
}

function openReadOnlySqlite(string $dbPath): PDO
{
    $pdo = new PDO(
        'sqlite:'.$dbPath,
        null,
        null,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            Sqlite::ATTR_OPEN_FLAGS => Sqlite::OPEN_READONLY,
        ],
    );

    // Connection-local read-only guards. Neither statement writes the file.
    $pdo->exec('PRAGMA query_only = ON');
    $pdo->exec('PRAGMA busy_timeout = 5000');

    return $pdo;
}

function tableExists(PDO $pdo, string $table): bool
{
    $statement = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :name");
    $statement->execute(['name' => $table]);

    return $statement->fetchColumn() !== false;
}

/**
 * @param  array<int, string>  $errors
 * @return array<string, array<string, mixed>>
 */
function collectDiskMetrics(string $dbPath, string $backupDir, array &$errors): array
{
    $database = diskMetrics($dbPath);

    if ($database['total_bytes'] === 0) {
        $errors[] = 'database directory is not readable: '.$dbPath;
    }

    $backups = diskMetrics($backupDir);

    if ($backups['total_bytes'] === 0) {
        $errors[] = 'backup directory is not readable: '.$backupDir;
    }

    return [
        'database' => $database,
        'backups' => $backups,
    ];
}

/**
 * @return array{path: string, avail_bytes: int, total_bytes: int}
 */
function diskMetrics(string $path): array
{
    $result = [
        'path' => $path,
        'avail_bytes' => 0,
        'total_bytes' => 0,
    ];

    $directory = is_dir($path) ? $path : dirname($path);

    if (! is_dir($directory)) {
        return $result;
    }

    $available = @disk_free_space($directory);
    $total = @disk_total_space($directory);

    if ($available !== false) {
        $result['avail_bytes'] = max(0, (int) $available);
    }

    if ($total !== false) {
        $result['total_bytes'] = max(0, (int) $total);
    }

    return $result;
}

/**
 * @param  array<int, string>  $errors
 * @return array<string, mixed>
 */
function collectBackupMetrics(string $backupDir, int $now, array &$errors): array
{
    $result = [
        'dir' => $backupDir,
        'present' => false,
        'count' => 0,
        'age_seconds' => -1,
        'latest_bytes' => 0,
        'latest_timestamp_seconds' => 0,
    ];

    if (! is_dir($backupDir)) {
        $errors[] = 'backup directory not found: '.$backupDir;

        return $result;
    }

    $result['present'] = true;

    $pattern = rtrim($backupDir, '/\\').DIRECTORY_SEPARATOR.'sqlite-*.sqlite';
    $matches = glob($pattern);

    if ($matches === false) {
        $errors[] = 'backup directory is not readable: '.$backupDir;

        return $result;
    }

    $files = array_values(array_filter($matches, 'is_file'));

    $result['count'] = count($files);

    if ($files === []) {
        return $result;
    }

    usort(
        $files,
        static fn (string $left, string $right): int => (int) filemtime($right) <=> (int) filemtime($left),
    );

    $latest = $files[0];
    $modified = (int) filemtime($latest);

    $result['latest_timestamp_seconds'] = $modified;
    $result['age_seconds'] = max(0, $now - $modified);
    $result['latest_bytes'] = max(0, (int) filesize($latest));

    return $result;
}

/**
 * @param  array<string, mixed>  $options
 * @param  array<int, string>  $errors
 * @return array<string, int>
 */
function collectLogMetrics(array $options, array &$errors): array
{
    $result = [
        'enabled' => 0,
        'scanned_bytes' => 0,
        'busy_events' => 0,
        'error_events' => 0,
    ];

    $contents = null;

    if ($options['log-stdin']) {
        $contents = readStreamTail(STDIN, $options['log-max-bytes']);
        $result['enabled'] = 1;
    } elseif ($options['log-file'] !== '') {
        $result['enabled'] = 1;
        $path = $options['log-file'];

        if (! is_file($path) || ! is_readable($path)) {
            $errors[] = 'log file is not readable: '.$path;

            return $result;
        }

        $contents = readLogTail($path, $options['log-max-bytes']);
    }

    if ($contents === null) {
        return $result;
    }

    $result['scanned_bytes'] = strlen($contents);

    foreach (preg_split('/\R/', $contents) ?: [] as $line) {
        if (preg_match(BUSY_PATTERN, $line) === 1) {
            $result['busy_events']++;
        }

        if (preg_match(ERROR_PATTERN, $line) === 1) {
            $result['error_events']++;
        }
    }

    return $result;
}

/**
 * Keep the newest bytes of a stream that cannot be seeked (for example
 * `docker compose logs | php minepos-metrics.php --log-stdin`).
 *
 * @param  resource  $stream
 */
function readStreamTail($stream, int $maxBytes): string
{
    $buffer = '';

    while (! feof($stream)) {
        $chunk = fread($stream, 8192);

        if ($chunk === false || $chunk === '') {
            break;
        }

        $buffer .= $chunk;

        if (strlen($buffer) > $maxBytes) {
            $buffer = substr($buffer, -$maxBytes);
        }
    }

    return $buffer;
}

function readLogTail(string $path, int $maxBytes): string
{
    $handle = fopen($path, 'rb');

    if ($handle === false) {
        return '';
    }

    try {
        $size = filesize($path);

        if ($size !== false && $size > $maxBytes) {
            fseek($handle, $size - $maxBytes);
        }

        $contents = stream_get_contents($handle);

        return $contents === false ? '' : $contents;
    } finally {
        fclose($handle);
    }
}

/**
 * @param  array<string, mixed>  $metrics
 */
function renderPrometheus(array $metrics): string
{
    $database = $metrics['database'];
    $backups = $metrics['backups'];
    $log = $metrics['log'];
    $seen = [];
    $lines = [];

    $lines[] = prometheusSample(
        $seen,
        'minepos_sqlite_db_bytes',
        'Size of the SQLite database file in bytes.',
        ['path' => $database['path']],
        $database['db_bytes'],
    );
    $lines[] = prometheusSample(
        $seen,
        'minepos_sqlite_wal_bytes',
        'Size of the SQLite WAL file in bytes.',
        ['path' => $database['path']],
        $database['wal_bytes'],
    );
    $lines[] = prometheusSample(
        $seen,
        'minepos_sqlite_shm_bytes',
        'Size of the SQLite shared-memory file in bytes.',
        ['path' => $database['path']],
        $database['shm_bytes'],
    );
    $lines[] = prometheusSample(
        $seen,
        'minepos_sqlite_schema_ready',
        '1 when the jobs and failed_jobs tables were readable.',
        [],
        $database['schema_ready'],
    );
    $lines[] = prometheusSample(
        $seen,
        'minepos_queue_backlog',
        'Number of jobs waiting in the database queue.',
        [],
        $database['queue_backlog'],
    );
    $lines[] = prometheusSample(
        $seen,
        'minepos_queue_oldest_job_age_seconds',
        'Age of the oldest queued job in seconds.',
        [],
        $database['queue_oldest_job_age_seconds'],
    );
    $lines[] = prometheusSample(
        $seen,
        'minepos_failed_jobs',
        'Number of rows in failed_jobs.',
        [],
        $database['failed_jobs'],
    );
    $lines[] = prometheusSample(
        $seen,
        'minepos_failed_jobs_latest_age_seconds',
        'Age of the most recent failed job in seconds.',
        [],
        $database['failed_jobs_latest_age_seconds'],
    );

    $lines[] = prometheusSample(
        $seen,
        'minepos_disk_avail_bytes',
        'Free bytes on the filesystem holding the path.',
        ['path' => $metrics['disk']['database']['path']],
        $metrics['disk']['database']['avail_bytes'],
    );
    $lines[] = prometheusSample(
        $seen,
        'minepos_disk_total_bytes',
        'Total bytes on the filesystem holding the path.',
        ['path' => $metrics['disk']['database']['path']],
        $metrics['disk']['database']['total_bytes'],
    );
    $lines[] = prometheusSample(
        $seen,
        'minepos_disk_avail_bytes',
        'Free bytes on the filesystem holding the path.',
        ['path' => $metrics['disk']['backups']['path']],
        $metrics['disk']['backups']['avail_bytes'],
    );
    $lines[] = prometheusSample(
        $seen,
        'minepos_disk_total_bytes',
        'Total bytes on the filesystem holding the path.',
        ['path' => $metrics['disk']['backups']['path']],
        $metrics['disk']['backups']['total_bytes'],
    );

    $lines[] = prometheusSample(
        $seen,
        'minepos_backup_present',
        '1 when the backup directory exists.',
        ['dir' => $backups['dir']],
        $backups['present'] ? 1 : 0,
    );
    $lines[] = prometheusSample(
        $seen,
        'minepos_backup_count',
        'Number of sqlite-*.sqlite backups in the backup directory.',
        ['dir' => $backups['dir']],
        $backups['count'],
    );
    $lines[] = prometheusSample(
        $seen,
        'minepos_backup_age_seconds',
        'Age of the newest backup in seconds; -1 when no backup exists.',
        ['dir' => $backups['dir']],
        $backups['age_seconds'],
    );
    $lines[] = prometheusSample(
        $seen,
        'minepos_backup_latest_bytes',
        'Size of the newest backup in bytes.',
        ['dir' => $backups['dir']],
        $backups['latest_bytes'],
    );

    $lines[] = prometheusSample(
        $seen,
        'minepos_log_scan_enabled',
        '1 when a log file or stdin was scanned.',
        [],
        $log['enabled'],
    );
    $lines[] = prometheusSample(
        $seen,
        'minepos_log_scanned_bytes',
        'Number of log bytes scanned in this collection pass.',
        [],
        $log['scanned_bytes'],
    );
    $lines[] = prometheusSample(
        $seen,
        'minepos_sqlite_busy_events',
        'SQLITE_BUSY or database-locked lines in the scanned log window.',
        [],
        $log['busy_events'],
    );
    $lines[] = prometheusSample(
        $seen,
        'minepos_sqlite_error_events',
        'SQLite corruption, I/O, full, or read-only error lines in the scanned log window.',
        [],
        $log['error_events'],
    );

    $errors = count($metrics['errors']);
    $lines[] = prometheusSample(
        $seen,
        'minepos_collector_errors',
        'Number of source errors in this collection pass.',
        [],
        $errors,
    );
    $lines[] = prometheusSample(
        $seen,
        'minepos_collector_last_success_timestamp_seconds',
        'Unix time of the last fully successful collection; 0 on error.',
        [],
        $errors === 0 ? $metrics['collected_at'] : 0,
    );

    return implode('', $lines);
}

/**
 * @param  array<string, bool>  $seen
 * @param  array<string, string>  $labels
 */
function prometheusSample(
    array &$seen,
    string $name,
    string $help,
    array $labels,
    int|float $value,
): string {
    $output = '';

    if (! isset($seen[$name])) {
        $output .= '# HELP '.$name.' '.$help.PHP_EOL;
        $output .= '# TYPE '.$name.' gauge'.PHP_EOL;
        $seen[$name] = true;
    }

    $pairs = [];

    foreach ($labels as $label => $labelValue) {
        $pairs[] = $label.'="'.escapeLabel($labelValue).'"';
    }

    $labelText = $pairs === [] ? '' : '{'.implode(',', $pairs).'}';

    return $output.$name.$labelText.' '.formatNumber($value).PHP_EOL;
}

function escapeLabel(string $value): string
{
    return str_replace(
        ['\\', '"', "\n"],
        ['\\\\', '\\"', '\\n'],
        $value,
    );
}

function formatNumber(int|float $value): string
{
    if (is_int($value)) {
        return (string) $value;
    }

    if ((float) $value === floor((float) $value)) {
        return (string) (int) $value;
    }

    return rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
}

/**
 * @param  array<string, mixed>  $metrics
 */
function renderJson(array $metrics): string
{
    return json_encode(
        $metrics,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
    ).PHP_EOL;
}

function writeOutput(string $output, string $contents): void
{
    if ($output === '-') {
        fwrite(STDOUT, $contents);

        return;
    }

    $directory = dirname($output);

    if (! is_dir($directory)) {
        throw new RuntimeException('output directory not found: '.$directory);
    }

    $temporary = tempnam($directory, '.minepos-metrics-');

    if ($temporary === false) {
        throw new RuntimeException('cannot create a temporary metrics file in '.$directory);
    }

    try {
        if (file_put_contents($temporary, $contents) === false) {
            throw new RuntimeException('cannot write temporary metrics file: '.$temporary);
        }

        @chmod($temporary, 0644);

        if (! rename($temporary, $output)) {
            throw new RuntimeException('cannot replace metrics output: '.$output);
        }
    } finally {
        if (is_file($temporary)) {
            @unlink($temporary);
        }
    }
}
