<?php

namespace Tests\Feature\Vps;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Static and hermetic contract for the P5-08 deploy/rollback scripts.
 *
 * Docker and a live VPS are not available in this environment. These tests
 * run `bash -n`, exercise the safe refusal paths and --help, and inspect the
 * actual script functions for required commands and execution order. They do
 * not claim a live deploy, rollback, image build, or /up smoke pass.
 */
class DeployRollbackScriptsTest extends TestCase
{
    private string $repo;

    private string $deploy;

    private string $rollback;

    protected function setUp(): void
    {
        parent::setUp();

        $this->repo = dirname(__DIR__, 3);
        $this->deploy = $this->repo.DIRECTORY_SEPARATOR.'scripts'.DIRECTORY_SEPARATOR.'deploy-vps.sh';
        $this->rollback = $this->repo.DIRECTORY_SEPARATOR.'scripts'.DIRECTORY_SEPARATOR.'rollback-vps.sh';

        $this->assertFileExists($this->deploy);
        $this->assertFileExists($this->rollback);
    }

    public function test_scripts_pass_bash_syntax_check(): void
    {
        foreach ([$this->deploy, $this->rollback] as $script) {
            $process = new Process(['bash', '-n', $script], $this->repo, null, null, 60);
            $process->run();

            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        }
    }

    public function test_help_is_side_effect_free_without_docker(): void
    {
        foreach ([$this->deploy, $this->rollback] as $script) {
            $process = new Process(['bash', $script, '--help'], $this->repo, null, null, 30);
            $process->run();

            $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            $this->assertStringContainsString('Usage:', $process->getOutput());
        }
    }

    public function test_deploy_refuses_missing_or_latest_tag_before_docker(): void
    {
        $work = $this->tempDirectory('p508-refusal');

        try {
            foreach (['' => 'IMAGE_TAG is required', 'latest' => "IMAGE_TAG 'latest' is not an immutable release"] as $tag => $message) {
                $process = new Process(
                    ['bash', $this->deploy],
                    $this->repo,
                    [
                        'IMAGE_TAG' => $tag,
                        'BACKUP_DIR' => $work.'/backups',
                        'DEPLOY_STATE_DIR' => $work.'/state',
                        'DEPLOY_LOG_DIR' => $work.'/logs',
                    ],
                    null,
                    30,
                );
                $process->run();

                $this->assertNotSame(0, $process->getExitCode());
                $this->assertStringContainsString($message, $process->getErrorOutput());
            }
        } finally {
            $this->removeDirectory($work);
        }
    }

    public function test_rollback_refuses_without_confirmation_before_docker(): void
    {
        $process = new Process(
            ['bash', $this->rollback],
            $this->repo,
            ['ROLLBACK_CONFIRM' => ''],
            null,
            30,
        );
        $process->run();

        $this->assertNotSame(0, $process->getExitCode());
        $this->assertStringContainsString('without --yes', $process->getErrorOutput());
    }

    public function test_deploy_requires_a_verified_backup_before_migration(): void
    {
        $main = $this->functionBody($this->deploy, 'main');
        $backup = $this->functionBody($this->deploy, 'take_backup');
        $migrations = $this->functionBody($this->deploy, 'run_migrations');

        $this->assertCallOrder($main, ['take_backup', 'stop_writers', 'run_migrations']);

        $this->assertStringContainsString('backup-sqlite.sh', $backup);
        $this->assertStringContainsString('SQLITE_CONTAINER', $backup);
        $this->assertStringContainsString('sha256sum -c', $backup);
        $this->assertStringContainsString('integrity_check', $backup);
        $this->assertStringContainsString('foreign_key_violations', $backup);
        $this->assertStringContainsString('BACKUP_FILE', $backup);
        $this->assertStringContainsString('refusing to stop services or migrate', $backup);

        $this->assertStringContainsString('migrate --force', $migrations);
        $this->assertStringContainsString('refusing to migrate without a verified pre-migrate backup', $migrations);
        $this->assertStringContainsString('BACKUP_SHA256', $migrations);
    }

    public function test_deploy_records_and_verifies_the_image_digest(): void
    {
        $preflight = $this->functionBody($this->deploy, 'preflight');
        $resolve = $this->functionBody($this->deploy, 'resolve_image_digest');
        $state = $this->functionBody($this->deploy, 'write_state');

        $this->assertStringContainsString('IMAGE_TAG is required', $preflight);
        $this->assertStringContainsString("IMAGE_TAG 'latest' is not an immutable release", $preflight);
        $this->assertStringContainsString('docker image inspect --format', $resolve);
        $this->assertStringContainsString('IMAGE_DIGEST', $resolve);
        $this->assertStringContainsString('image digest mismatch', $resolve);
        $this->assertStringContainsString('IMAGE_ID=', $state);
        $this->assertStringContainsString('IMAGE_DIGEST=', $state);
        $this->assertStringContainsString('PREVIOUS_IMAGE_REF=', $state);
        $this->assertStringContainsString('BACKUP_FILE=', $state);
    }

    public function test_deploy_flow_stops_writers_rebuilds_caches_and_smokes_up(): void
    {
        $main = $this->functionBody($this->deploy, 'main');
        $stop = $this->functionBody($this->deploy, 'stop_writers');
        $caches = $this->functionBody($this->deploy, 'warm_caches');
        $services = $this->functionBody($this->deploy, 'start_services');
        $smoke = $this->functionBody($this->deploy, 'smoke');

        $this->assertCallOrder($main, [
            'stop_writers',
            'start_app_for_migration',
            'run_migrations',
            'warm_caches',
            'start_services',
            'run_post_deploy_checks',
            'smoke',
            'finish_deploy',
        ]);

        $this->assertStringContainsString('worker mining-worker scheduler app', $stop);
        $this->assertStringContainsString('docker ps -q --filter', $stop);

        foreach (['optimize:clear', 'config:cache', 'route:cache', 'view:cache', 'filament:upgrade', 'filament:assets --force', 'storage:link'] as $command) {
            $this->assertStringContainsString($command, $caches);
        }

        $this->assertStringContainsString('up -d --no-build', $services);
        $this->assertStringContainsString('queue:restart', $services);
        $this->assertStringContainsString('for service in app worker mining-worker scheduler', $services);
        $this->assertStringContainsString('wait_for_healthy "$service"', $services);

        $this->assertStringContainsString('curl -fsS', $smoke);
        $this->assertStringContainsString('status=200', $smoke);
        $this->assertStringContainsString('/up', (string) file_get_contents($this->deploy));
    }

    public function test_production_paths_have_no_destructive_migration_or_volume_commands(): void
    {
        $scripts = [
            'deploy' => (string) file_get_contents($this->deploy),
            'rollback' => (string) file_get_contents($this->rollback),
        ];

        foreach ($scripts as $name => $contents) {
            $this->assertDoesNotMatchRegularExpression(
                '/artisan\s+migrate:(rollback|fresh|reset|refresh)/',
                $contents,
                "$name must not run a down/fresh/reset migration",
            );
            $this->assertDoesNotMatchRegularExpression(
                '/artisan\s+db:wipe/',
                $contents,
                "$name must not wipe the database",
            );
            $this->assertDoesNotMatchRegularExpression(
                '/docker\s+volume\s+rm/',
                $contents,
                "$name must not remove the data volume",
            );
            $this->assertDoesNotMatchRegularExpression(
                '/compose\b[^\n]*\bdown\b[^\n]*(-v|--volumes)/',
                $contents,
                "$name must not destroy compose volumes",
            );
        }

        $this->assertStringContainsString('migrate --force', $scripts['deploy']);
    }

    public function test_rollback_verifies_previous_image_and_snapshot_before_stopping(): void
    {
        $main = $this->functionBody($this->rollback, 'main');
        $state = $this->functionBody($this->rollback, 'resolve_target_image');
        $snapshot = $this->functionBody($this->rollback, 'verify_snapshot');
        $confirm = $this->functionBody($this->rollback, 'confirm_rollback');

        $this->assertStringContainsString('refusing destructive rollback without --yes', $confirm);
        $this->assertStringContainsString('PREVIOUS_IMAGE_REF', $state);
        $this->assertStringContainsString('docker image inspect --format', $state);
        $this->assertStringContainsString('previous image digest mismatch', $state);

        $this->assertStringContainsString('BACKUP_FILE', $snapshot);
        $this->assertStringContainsString('sha256sum -c', $snapshot);
        $this->assertStringContainsString('integrity_check', $snapshot);
        $this->assertStringContainsString('foreign_key_violations', $snapshot);
        $this->assertStringContainsString('BACKUP_SHA256', $snapshot);
        $this->assertStringContainsString('image-only', $snapshot);

        $this->assertCallOrder($main, [
            'resolve_target_image',
            'verify_snapshot',
            'stop_services',
            'restore_snapshot',
            'start_previous_release',
            'run_integrity_checks',
            'smoke',
            'finish_rollback',
        ]);
    }

    public function test_rollback_restores_volume_and_rechecks_integrity(): void
    {
        $stop = $this->functionBody($this->rollback, 'stop_services');
        $restore = $this->functionBody($this->rollback, 'restore_snapshot');
        $start = $this->functionBody($this->rollback, 'start_previous_release');
        $checks = $this->functionBody($this->rollback, 'run_integrity_checks');
        $smoke = $this->functionBody($this->rollback, 'smoke');
        $finish = $this->functionBody($this->rollback, 'finish_rollback');
        $write = $this->functionBody($this->rollback, 'write_state');

        $this->assertStringContainsString('stop "${services[@]}"', $stop);
        $this->assertStringContainsString('volume=$SQLITE_VOLUME', $stop);

        $this->assertStringContainsString('-v "$SQLITE_VOLUME:/data"', $restore);
        $this->assertStringContainsString('VACUUM INTO', $restore);
        $this->assertStringContainsString('integrity_check', $restore);
        $this->assertStringContainsString('foreign_key_check', $restore);
        $this->assertStringContainsString('row count mismatch', $restore);
        $this->assertStringContainsString('pre-restore safety', $restore);
        $this->assertStringContainsString('copy($src, $dst)', $restore);
        $this->assertStringContainsString('chown($dst', $restore);

        $this->assertStringContainsString('up -d --no-build', $start);
        $this->assertStringContainsString('config:cache', $start);
        $this->assertStringContainsString('route:cache', $start);
        $this->assertStringContainsString('view:cache', $start);
        $this->assertStringContainsString('storage:link', $start);
        $this->assertStringContainsString('queue:restart', $start);

        $this->assertStringContainsString('db:doctor', $checks);
        $this->assertStringContainsString('PRAGMA integrity_check', $checks);
        $this->assertStringContainsString('PRAGMA foreign_key_check', $checks);
        $this->assertStringContainsString('migrate --force', $checks);

        $this->assertStringContainsString('curl -fsS', $smoke);
        $this->assertStringContainsString('status=200', $smoke);
        $this->assertStringContainsString('DOWNTIME_SECONDS', $finish);
        $this->assertStringContainsString('DATA_LOSS_WINDOW_SECONDS', $finish);
        $this->assertStringContainsString('DOWNTIME_SECONDS=', $write);
        $this->assertStringContainsString('DATA_LOSS_WINDOW_SECONDS=', $write);
        $this->assertStringContainsString('STATUS=rolled_back', $write);
    }

    public function test_deploy_and_rollback_share_a_single_lock(): void
    {
        foreach ([$this->deploy, $this->rollback] as $script) {
            $lock = $this->functionBody($script, 'acquire_lock');

            $this->assertStringContainsString('vps-release.lock', (string) file_get_contents($script));
            $this->assertStringContainsString('mkdir "$LOCK_DIR"', $lock);
            $this->assertStringContainsString('kill -0', $lock);
            $this->assertStringContainsString('stale', $lock);
        }
    }

    /**
     * Extract a top-level bash function body.
     */
    private function functionBody(string $script, string $name): string
    {
        $contents = (string) file_get_contents($script);
        $pattern = '/^'.preg_quote($name, '/').'\(\)\s*\{\r?\n(.*?)^\}\s*$/ms';

        $this->assertSame(1, preg_match($pattern, $contents, $matches), "function $name not found in $script");

        return $matches[1];
    }

    /**
     * Assert function calls occur in the given order inside one function body.
     *
     * @param  list<string>  $calls
     */
    private function assertCallOrder(string $body, array $calls): void
    {
        $positions = [];

        foreach ($calls as $call) {
            $position = strpos($body, $call);
            $this->assertNotFalse($position, "expected call to $call");
            $positions[$call] = $position;
        }

        $sorted = $positions;
        asort($sorted);

        $this->assertSame(
            array_keys($positions),
            array_keys($sorted),
            'calls are not in the required order: '.implode(' -> ', $calls),
        );
    }

    private function tempDirectory(string $prefix): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.$prefix.'-'.bin2hex(random_bytes(6));
        mkdir($path, 0777, true);

        return $path;
    }

    private function removeDirectory(string $directory): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $entries = scandir($directory);
        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory.DIRECTORY_SEPARATOR.$entry;
            if (is_dir($path) && ! is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($directory);
    }
}
