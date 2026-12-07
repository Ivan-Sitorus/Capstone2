<?php

namespace Tests\Feature\Vps;

use FilesystemIterator;
use PDO;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Tests\Feature\Vps\Support\MiniYaml;

/**
 * Static and hermetic contract for the MinePOS VPS monitoring baseline
 * (P5-07).
 *
 * The test does not start Docker, Prometheus, blackbox_exporter, or
 * node_exporter and does not claim a live monitoring deployment. It parses the
 * YAML configuration, asserts the required signals/thresholds/runbook anchors,
 * scans for secrets and destructive commands, and executes the read-only
 * collector against a temporary SQLite database.
 */
class MonitoringConfigTest extends TestCase
{
    /**
     * Credential-looking assignments, including unquoted .env-style values.
     * A hardcoded secret must fail the scan even when the key is prefixed,
     * for example DATAMINING_API_KEY=....
     */
    private const SECRET_PATTERN = '/(?<![A-Za-z0-9])(?:password|passwd|secret|token|webhook|api[_-]?key|auth[_-]?key|access[_-]?key)\s*[:=]\s*(?:[\'"][^\'"\r\n]{8,}[\'"]|[A-Za-z0-9_\-\.\/+=]{12,})/im';

    /**
     * Required alert contract: alert name => [metric, threshold, runbook anchor].
     *
     * @var array<string, array{metric: string, threshold: string, anchor: string}>
     */
    private const ALERTS = [
        'MineposHealthEndpointDown' => [
            'metric' => 'probe_success',
            'threshold' => '== 0',
            'anchor' => 'health-endpoint-down',
        ],
        'MineposHealthEndpointSlow' => [
            'metric' => 'probe_duration_seconds',
            'threshold' => '> 2.5',
            'anchor' => 'health-endpoint-slow',
        ],
        'MineposDiskSpaceLow' => [
            'metric' => 'minepos_disk_avail_bytes',
            'threshold' => '< 0.15',
            'anchor' => 'disk-space-low',
        ],
        'MineposDiskSpaceCritical' => [
            'metric' => 'minepos_disk_avail_bytes',
            'threshold' => '< 0.05',
            'anchor' => 'disk-space-critical',
        ],
        'MineposSqliteWalLarge' => [
            'metric' => 'minepos_sqlite_wal_bytes',
            'threshold' => '> 67108864',
            'anchor' => 'sqlite-wal-large',
        ],
        'MineposSqliteWalCritical' => [
            'metric' => 'minepos_sqlite_wal_bytes',
            'threshold' => '> 268435456',
            'anchor' => 'sqlite-wal-critical',
        ],
        'MineposSqliteBusySpike' => [
            'metric' => 'minepos_sqlite_busy_events',
            'threshold' => '> 3',
            'anchor' => 'sqlite-busy-spike',
        ],
        'MineposSqliteErrors' => [
            'metric' => 'minepos_sqlite_error_events',
            'threshold' => '> 0',
            'anchor' => 'sqlite-errors',
        ],
        'MineposCollectorStale' => [
            'metric' => 'minepos_collector_last_success_timestamp_seconds',
            'threshold' => '> 300',
            'anchor' => 'collector-stale',
        ],
        'MineposCollectorMissing' => [
            'metric' => 'minepos_collector_last_success_timestamp_seconds',
            'threshold' => 'absent(',
            'anchor' => 'collector-missing',
        ],
        'MineposQueueBacklogHigh' => [
            'metric' => 'minepos_queue_backlog',
            'threshold' => '> 100',
            'anchor' => 'queue-backlog-high',
        ],
        'MineposQueueBacklogCritical' => [
            'metric' => 'minepos_queue_backlog',
            'threshold' => '> 500',
            'anchor' => 'queue-backlog-critical',
        ],
        'MineposFailedJobs' => [
            'metric' => 'minepos_failed_jobs',
            'threshold' => '> 0',
            'anchor' => 'failed-jobs',
        ],
        'MineposFailedJobsCritical' => [
            'metric' => 'minepos_failed_jobs',
            'threshold' => '> 10',
            'anchor' => 'failed-jobs-critical',
        ],
        'MineposBackupMissing' => [
            'metric' => 'minepos_backup_count',
            'threshold' => '== 0',
            'anchor' => 'backup-missing',
        ],
        'MineposBackupTooOld' => [
            'metric' => 'minepos_backup_age_seconds',
            'threshold' => '> 93600',
            'anchor' => 'backup-too-old',
        ],
        'MineposBackupCritical' => [
            'metric' => 'minepos_backup_age_seconds',
            'threshold' => '> 172800',
            'anchor' => 'backup-critical',
        ],
    ];

    public function test_prometheus_config_parses_and_scrapes_health_and_metrics(): void
    {
        $config = $this->yaml('docker/monitoring/prometheus.yml');

        $this->assertSame('60s', $config['global']['scrape_interval']);
        $this->assertSame('60s', $config['global']['evaluation_interval']);
        $this->assertContains('/etc/prometheus/alerts.yml', $config['rule_files']);

        $jobs = $this->scrapeJobs($config);

        $this->assertSame(
            ['prometheus', 'minepos-health', 'minepos-metrics'],
            array_keys($jobs),
        );

        $health = $jobs['minepos-health'];
        $this->assertSame('/probe', $health['metrics_path']);
        $this->assertSame('http_2xx', $health['params']['module'][0]);
        $this->assertSame('http://app:80/up', $health['static_configs'][0]['targets'][0]);
        $this->assertSame('30s', $health['scrape_interval']);

        $relabel = $health['relabel_configs'];
        $this->assertSame(['__address__'], $relabel[0]['source_labels']);
        $this->assertSame('__param_target', $relabel[0]['target_label']);
        $this->assertSame(['__param_target'], $relabel[1]['source_labels']);
        $this->assertSame('instance', $relabel[1]['target_label']);
        $this->assertSame('__address__', $relabel[2]['target_label']);
        $this->assertSame('blackbox-exporter:9115', $relabel[2]['replacement']);

        $this->assertSame(
            'node-exporter:9100',
            $jobs['minepos-metrics']['static_configs'][0]['targets'][0],
        );
    }

    public function test_blackbox_probe_accepts_only_http_200_without_redirects(): void
    {
        $config = $this->yaml('docker/monitoring/blackbox.yml');
        $module = $config['modules']['http_2xx'];

        $this->assertSame('http', $module['prober']);
        $this->assertSame('5s', $module['timeout']);
        $this->assertSame('GET', $module['http']['method']);
        $this->assertFalse($module['http']['follow_redirects']);
        $this->assertSame([200], $module['http']['valid_status_codes']);
        $this->assertSame(['HTTP/1.1', 'HTTP/2.0'], $module['http']['valid_http_versions']);
    }

    public function test_alert_rules_parse_and_cover_every_required_signal(): void
    {
        $groups = $this->yaml('docker/monitoring/alerts.yml')['groups'];

        $this->assertSame(
            ['minepos-availability', 'minepos-capacity', 'minepos-sqlite', 'minepos-queue', 'minepos-backup'],
            array_column($groups, 'name'),
        );

        $rules = $this->rules();
        $expected = array_keys(self::ALERTS);
        $actual = array_keys($rules);
        sort($expected);
        sort($actual);

        $this->assertSame($expected, $actual, 'Every alert must have a documented contract.');

        foreach (self::ALERTS as $name => $contract) {
            $this->assertStringContainsString(
                $contract['metric'],
                $rules[$name]['expr'],
                "{$name} must use {$contract['metric']}.",
            );
            $this->assertStringContainsString(
                $contract['threshold'],
                $rules[$name]['expr'],
                "{$name} must use the documented threshold.",
            );
        }
    }

    public function test_every_alert_has_labels_duration_and_runbook_anchor(): void
    {
        $runbook = (string) file_get_contents($this->projectPath('docker/monitoring/RUNBOOK.md'));

        foreach ($this->rules() as $name => $rule) {
            $this->assertMatchesRegularExpression('/^\d+[smhd]$/', $rule['for'], "{$name} needs a duration.");
            $this->assertContains($rule['labels']['severity'], ['warning', 'critical'], "{$name} severity.");
            $this->assertSame('minepos', $rule['labels']['service'], "{$name} service label.");
            $this->assertNotSame('', $rule['labels']['component'], "{$name} component label.");
            $this->assertStringStartsWith('docker/monitoring/RUNBOOK.md#', $rule['labels']['runbook']);
            $this->assertSame($rule['labels']['runbook'], $rule['annotations']['runbook_url']);
            $this->assertNotSame('', $rule['annotations']['summary']);
            $this->assertNotSame('', $rule['annotations']['description']);

            $anchor = substr($rule['labels']['runbook'], strpos($rule['labels']['runbook'], '#') + 1);

            $this->assertNotSame('', $anchor, "{$name} needs a runbook anchor.");
            $this->assertStringContainsString(
                'id="'.$anchor.'"',
                $runbook,
                "{$name} points at a missing runbook anchor.",
            );
        }
    }

    public function test_runbook_threshold_matrix_matches_alert_rules(): void
    {
        $runbook = (string) file_get_contents($this->projectPath('docker/monitoring/RUNBOOK.md'));

        foreach (self::ALERTS as $name => $contract) {
            $this->assertStringContainsString('`'.$name.'`', $runbook, "{$name} is missing from the matrix.");
            $this->assertStringContainsString($contract['threshold'], $runbook, "{$name} threshold is missing from the runbook.");
            $this->assertStringContainsString('id="'.$contract['anchor'].'"', $runbook);
        }
    }

    public function test_monitoring_compose_is_pinned_read_only_and_network_scoped(): void
    {
        $compose = $this->yaml('docker/monitoring/docker-compose.monitoring.yml');

        $this->assertSame('minepos-monitoring', $compose['name']);
        $this->assertSame(
            ['prometheus', 'blackbox-exporter', 'node-exporter'],
            array_keys($compose['services']),
        );

        foreach ($compose['services'] as $name => $service) {
            $this->assertMatchesRegularExpression(
                '/:[A-Za-z]*[0-9]+\.[0-9]+\.[0-9]+$/',
                $service['image'],
                "{$name} image must be pinned.",
            );
            $this->assertStringNotContainsString(':latest', $service['image']);
            $this->assertContains('no-new-privileges:true', $service['security_opt']);
        }

        $prometheus = $compose['services']['prometheus'];
        $this->assertContains(
            './prometheus.yml:/etc/prometheus/prometheus.yml:ro',
            $prometheus['volumes'],
        );
        $this->assertContains(
            './alerts.yml:/etc/prometheus/alerts.yml:ro',
            $prometheus['volumes'],
        );
        $this->assertSame('127.0.0.1:${PROMETHEUS_PORT:-9090}:9090', $prometheus['ports'][0]);

        $nodeVolume = $compose['services']['node-exporter']['volumes'][0];
        $this->assertStringContainsString('/var/lib/node_exporter/textfile', $nodeVolume);
        $this->assertStringEndsWith(':ro', $nodeVolume);

        $this->assertTrue($compose['networks']['minepos']['external']);
        $this->assertSame('${MINEPOS_NETWORK:-minepos-vps_minepos}', $compose['networks']['minepos']['name']);

        $raw = (string) file_get_contents($this->projectPath('docker/monitoring/docker-compose.monitoring.yml'));
        $this->assertDoesNotMatchRegularExpression('/privileged\s*:\s*true/i', $raw);
        $this->assertStringNotContainsString('/var/run/docker.sock', $raw);
        $this->assertDoesNotMatchRegularExpression('/network_mode\s*:\s*host/i', $raw);
        $this->assertDoesNotMatchRegularExpression('/pid\s*:\s*["\']?host/i', $raw);
        $this->assertDoesNotMatchRegularExpression('/cap_add\s*:/i', $raw);
    }

    public function test_monitoring_files_contain_no_committed_secrets(): void
    {
        $patterns = [
            '/-----BEGIN [A-Z ]*PRIVATE KEY-----/',
            self::SECRET_PATTERN,
            '/https:\/\/hooks\.slack\.com\/services\/[A-Za-z0-9\/]+/',
            '/https:\/\/discord(?:app)?\.com\/api\/webhooks\/\d+\/[A-Za-z0-9_-]+/',
            '/\bxox[baprs]-[A-Za-z0-9-]{10,}\b/',
            '/\bAKIA[0-9A-Z]{16}\b/',
            '/Authorization\s*:\s*Bearer\s+\S+/i',
        ];

        $files = $this->monitoringFiles();

        $this->assertArrayNotHasKey('docker/monitoring/.env', $files);

        foreach ($files as $relative => $absolute) {
            $contents = (string) file_get_contents($absolute);

            foreach ($patterns as $pattern) {
                $this->assertDoesNotMatchRegularExpression(
                    $pattern,
                    $contents,
                    "Possible secret material in {$relative}.",
                );
            }
        }
    }

    public function test_secret_pattern_catches_hardcoded_credentials_and_ignores_plain_settings(): void
    {
        $this->assertMatchesRegularExpression(self::SECRET_PATTERN, 'DATAMINING_API_KEY=super-secret-value');
        $this->assertMatchesRegularExpression(self::SECRET_PATTERN, "password: 'hunter2hunter2'");
        $this->assertDoesNotMatchRegularExpression(self::SECRET_PATTERN, 'MINEPOS_NETWORK=minepos-vps_minepos');
    }

    public function test_collector_and_wrapper_use_read_only_safe_commands(): void
    {
        $collectorPath = $this->projectPath('docker/monitoring/minepos-metrics.php');
        $collector = (string) file_get_contents($collectorPath);

        $this->assertStringContainsString('use Pdo\Sqlite;', $collector);
        $this->assertStringContainsString('Sqlite::OPEN_READONLY', $collector);
        $this->assertStringContainsString('PRAGMA query_only = ON', $collector);
        $this->assertStringContainsString('PRAGMA busy_timeout = 5000', $collector);
        $this->assertStringNotContainsString('PDO::SQLITE_OPEN_READONLY', $collector);

        $this->assertDoesNotMatchRegularExpression(
            '/(?<!->)\b(?:exec|shell_exec|system|passthru|proc_open|popen)\s*\(/',
            $collector,
        );
        $this->assertDoesNotMatchRegularExpression('/\beval\s*\(/', $collector);

        preg_match_all('/->exec\(\s*[\'"]([^\'"]+)[\'"]/', $collector, $execCalls);

        $this->assertNotSame([], $execCalls[1], 'Expected the read-only PRAGMA exec calls.');

        foreach ($execCalls[1] as $sql) {
            $this->assertMatchesRegularExpression(
                '/^PRAGMA (?:query_only|busy_timeout)\b/i',
                $sql,
                'Only connection-local read-only PRAGMAs may use exec().',
            );
        }

        preg_match_all('/->(?:query|prepare)\(\s*[\'"]([^\'"]+)[\'"]/', $collector, $queries);

        $this->assertNotSame([], $queries[1], 'Expected read-only SELECT queries.');

        foreach ($queries[1] as $sql) {
            $this->assertMatchesRegularExpression(
                '/^(?:SELECT|PRAGMA)\b/i',
                trim($sql),
                'Collector queries must be SELECT or read-only PRAGMA.',
            );
        }

        foreach ([
            '/\bDROP\s+(?:TABLE|INDEX|VIEW|TRIGGER)\b/i',
            '/\bDELETE\s+FROM\b/i',
            '/\bINSERT\s+INTO\b/i',
            '/\bUPDATE\s+\w+\s+SET\b/i',
            '/\bCREATE\s+TABLE\b/i',
            '/\bALTER\s+TABLE\b/i',
            '/\bTRUNCATE\s+TABLE\b/i',
            '/\bVACUUM\s+[A-Za-z]/i',
            '/\bPRAGMA\s+wal_checkpoint\b/i',
            '/\b(?:ATTACH|DETACH)\s+DATABASE\b/i',
            '/\bPRAGMA\s+journal_mode\s*=/i',
            '/\b(?:BEGIN|COMMIT|ROLLBACK)\b/',
        ] as $pattern) {
            $this->assertDoesNotMatchRegularExpression($pattern, $collector);
        }

        $wrapper = (string) file_get_contents($this->projectPath('docker/monitoring/run-monitor.sh'));

        $this->assertStringContainsString('set -euo pipefail', $wrapper);
        $this->assertStringContainsString(
            'exec "$PHP_BIN" "$SCRIPT_DIR/minepos-metrics.php" "${args[@]}" "$@"',
            $wrapper,
        );

        foreach ([
            'rm ',
            'rm -',
            'sudo ',
            'chmod ',
            'chown ',
            'dd ',
            'mkfs',
            'truncate ',
            'docker system prune',
            'git clean',
            'git reset --hard',
            'eval ',
            'curl ',
            'wget ',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $wrapper);
        }
    }

    public function test_collector_emits_required_metrics_from_a_hermetic_fixture(): void
    {
        $root = $this->temporaryDirectory();
        $backupDir = $root.DIRECTORY_SEPARATOR.'backups';
        $dbPath = $root.DIRECTORY_SEPARATOR.'database.sqlite';
        $logPath = $root.DIRECTORY_SEPARATOR.'app.log';
        $now = 1700000000;

        mkdir($backupDir, 0777, true);

        $pdo = null;

        try {
            $pdo = new PDO('sqlite:'.$dbPath, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            ]);
            $pdo->exec('PRAGMA journal_mode = WAL');
            $pdo->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, queue TEXT NOT NULL, payload TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, reserved_at INTEGER NULL, available_at INTEGER NOT NULL, created_at INTEGER NOT NULL)');
            $pdo->exec('CREATE TABLE failed_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT NOT NULL, connection TEXT NOT NULL, queue TEXT NOT NULL, payload TEXT NOT NULL, exception TEXT NOT NULL, failed_at TEXT NOT NULL)');

            $insert = $pdo->prepare('INSERT INTO jobs (queue, payload, attempts, available_at, created_at) VALUES (?, ?, 0, ?, ?)');
            $insert->execute(['default', '{}', $now - 120, $now - 300]);
            $insert->execute(['exports', '{}', $now - 60, $now - 240]);
            $insert->execute(['exports', '{}', $now + 60, $now - 180]);

            $failed = $pdo->prepare('INSERT INTO failed_jobs (uuid, connection, queue, payload, exception, failed_at) VALUES (?, ?, ?, ?, ?, ?)');
            $failed->execute(['uuid-1', 'database', 'default', '{}', 'boom', gmdate('Y-m-d H:i:s', $now - 60)]);

            clearstatcache(true, $dbPath.'-wal');
            $this->assertFileExists($dbPath.'-wal');
            $walBytes = (int) filesize($dbPath.'-wal');

            file_put_contents($backupDir.DIRECTORY_SEPARATOR.'sqlite-minepos-20261207T000000Z.sqlite', 'newest-backup');
            file_put_contents($backupDir.DIRECTORY_SEPARATOR.'sqlite-minepos-20261206T000000Z.sqlite', 'older');
            touch($backupDir.DIRECTORY_SEPARATOR.'sqlite-minepos-20261207T000000Z.sqlite', $now - 3600);
            touch($backupDir.DIRECTORY_SEPARATOR.'sqlite-minepos-20261206T000000Z.sqlite', $now - 7200);

            file_put_contents($logPath, implode(PHP_EOL, [
                'normal line',
                'SQLITE_BUSY: database is locked',
                'database table is locked',
                'SQLITE_BUSY_SNAPSHOT: database is locked',
                'SQLITE_CORRUPT: database disk image is malformed',
                'SQLITE_IOERR: disk I/O error',
                'SQLITE_IOERR_DELETE: disk I/O error',
                'another normal line',
            ]).PHP_EOL);

            $hashBefore = hash_file('sha256', $dbPath);

            $command = escapeshellarg(PHP_BINARY)
                .' '.escapeshellarg($this->projectPath('docker/monitoring/minepos-metrics.php'))
                .' --db='.escapeshellarg($dbPath)
                .' --backup-dir='.escapeshellarg($backupDir)
                .' --log-file='.escapeshellarg($logPath)
                .' --now='.$now
                .' --format=prometheus';

            exec($command.' 2>&1', $output, $exitCode);

            $output = array_map(
                static fn (string $line): string => rtrim($line, "\r"),
                $output,
            );

            $hashAfter = hash_file('sha256', $dbPath);

            $this->assertSame(0, $exitCode, implode(PHP_EOL, $output));
            $this->assertSame($hashBefore, $hashAfter, 'The collector must not modify the database.');
            $this->assertFileDoesNotExist($dbPath.'-journal');

            $metrics = implode("\n", $output);

            $this->assertMatchesRegularExpression('/^minepos_sqlite_db_bytes\{path="[^"]*"\} [1-9]\d*$/m', $metrics);
            $this->assertMatchesRegularExpression('/^minepos_sqlite_wal_bytes\{path="[^"]*"\} '.$walBytes.'$/m', $metrics);
            $this->assertMatchesRegularExpression('/^minepos_sqlite_schema_ready 1$/m', $metrics);
            $this->assertMatchesRegularExpression('/^minepos_disk_total_bytes\{path="[^"]*"\} [1-9]\d*$/m', $metrics);
            $this->assertMatchesRegularExpression('/^minepos_queue_backlog 3$/m', $metrics);
            $this->assertMatchesRegularExpression('/^minepos_queue_oldest_job_age_seconds 120$/m', $metrics);
            $this->assertMatchesRegularExpression('/^minepos_failed_jobs 1$/m', $metrics);
            $this->assertMatchesRegularExpression('/^minepos_failed_jobs_latest_age_seconds 60$/m', $metrics);
            $this->assertMatchesRegularExpression('/^minepos_backup_count\{dir="[^"]*"\} 2$/m', $metrics);
            $this->assertMatchesRegularExpression('/^minepos_backup_age_seconds\{dir="[^"]*"\} 3600$/m', $metrics);
            $this->assertMatchesRegularExpression('/^minepos_backup_latest_bytes\{dir="[^"]*"\} 13$/m', $metrics);
            $this->assertMatchesRegularExpression('/^minepos_sqlite_busy_events 3$/m', $metrics);
            $this->assertMatchesRegularExpression('/^minepos_sqlite_error_events 3$/m', $metrics);
            $this->assertMatchesRegularExpression('/^minepos_collector_errors 0$/m', $metrics);
            $this->assertMatchesRegularExpression('/^minepos_collector_last_success_timestamp_seconds 1700000000$/m', $metrics);
        } finally {
            $insert = null;
            $failed = null;
            $pdo = null;
            $this->removeDirectory($root);
        }
    }

    public function test_collector_fails_closed_without_creating_a_missing_database(): void
    {
        $root = $this->temporaryDirectory();
        $missing = $root.DIRECTORY_SEPARATOR.'missing.sqlite';
        $output = $root.DIRECTORY_SEPARATOR.'minepos.prom';

        try {
            $command = escapeshellarg(PHP_BINARY)
                .' '.escapeshellarg($this->projectPath('docker/monitoring/minepos-metrics.php'))
                .' --db='.escapeshellarg($missing)
                .' --backup-dir='.escapeshellarg($root)
                .' --output='.escapeshellarg($output)
                .' --now=1700000000';

            exec($command.' 2>&1', $lines, $exitCode);

            $this->assertSame(2, $exitCode);
            $this->assertFileDoesNotExist($missing);
            $this->assertFileExists($output);

            $contents = (string) file_get_contents($output);
            $this->assertStringContainsString('minepos_collector_errors 1', $contents);
            $this->assertStringContainsString('minepos_collector_last_success_timestamp_seconds 0', $contents);
        } finally {
            $this->removeDirectory($root);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function yaml(string $relative): array
    {
        return MiniYaml::parse((string) file_get_contents($this->projectPath($relative)));
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array<string, array<string, mixed>>
     */
    private function scrapeJobs(array $config): array
    {
        $jobs = [];

        foreach ($config['scrape_configs'] as $job) {
            $jobs[$job['job_name']] = $job;
        }

        return $jobs;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function rules(): array
    {
        $rules = [];

        foreach ($this->yaml('docker/monitoring/alerts.yml')['groups'] as $group) {
            foreach ($group['rules'] as $rule) {
                $rules[$rule['alert']] = $rule;
            }
        }

        return $rules;
    }

    /**
     * @return array<string, string> relative path => absolute path
     */
    private function monitoringFiles(): array
    {
        $projectRoot = dirname(__DIR__, 3);
        $root = $this->projectPath('docker/monitoring');
        $files = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }

            $path = $file->getPathname();
            $relative = str_replace('\\', '/', substr($path, strlen($projectRoot) + 1));
            $files[$relative] = $path;
        }

        ksort($files);

        return $files;
    }

    private function temporaryDirectory(): string
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'minepos-monitoring-'.bin2hex(random_bytes(6));

        mkdir($directory, 0777, true);

        return $directory;
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $file) {
            if ($file->isDir()) {
                @rmdir($file->getPathname());
            } else {
                @unlink($file->getPathname());
            }
        }

        @rmdir($directory);
    }

    private function projectPath(string $relative): string
    {
        return dirname(__DIR__, 3).DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }
}
