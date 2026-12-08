<?php

namespace Tests\Feature\Auth;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * P3-10b: bukti atomisitas lintas proses. Beberapa proses PHP menaikkan
 * counter yang sama pada database SQLite file-backed; hasil akhir harus sama
 * dengan jumlah increment, tanpa baris ganda.
 */
class DatabaseRateLimiterConcurrencyTest extends TestCase
{
    private const CONNECTION = 'rate_limiter_race';

    private const WORKERS = 4;

    private const INCREMENTS_PER_WORKER = 10;

    private const STARTUP_TIMEOUT_SECONDS = 30;

    private const RACE_TIMEOUT_SECONDS = 60;

    private string $directory;

    private string $databasePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'minepos-rate-limiter-race-'.bin2hex(random_bytes(8));

        if (! mkdir($this->directory, 0777, true) && ! is_dir($this->directory)) {
            $this->fail("Unable to create the rate limiter race directory [{$this->directory}].");
        }

        $this->databasePath = $this->directory.DIRECTORY_SEPARATOR.'race.sqlite';

        $config = config('database.connections.sqlite');
        $config['database'] = $this->databasePath;
        $config['url'] = null;
        $config['busy_timeout'] = 5000;
        $config['journal_mode'] = 'WAL';
        $config['synchronous'] = 'NORMAL';
        $config['transaction_mode'] = 'IMMEDIATE';

        config(['database.connections.'.self::CONNECTION => $config]);

        $exitCode = Artisan::call('migrate', [
            '--database' => self::CONNECTION,
            '--force' => true,
        ]);

        if ($exitCode !== 0) {
            $this->fail("Rate limiter race migration failed with exit code [{$exitCode}].\n".Artisan::output());
        }

        DB::purge(self::CONNECTION);
    }

    protected function tearDown(): void
    {
        DB::purge(self::CONNECTION);

        if (isset($this->directory) && is_dir($this->directory)) {
            $this->removeDirectory($this->directory);
        }

        parent::tearDown();
    }

    public function test_concurrent_increments_from_separate_processes_are_atomic(): void
    {
        // The multi-process harness needs PHP's proc_open function.
        // issue: P11-06; expires: 2027-03-31.
        if (! function_exists('proc_open')) {
            $this->markTestSkipped('proc_open is disabled; enable it in php.ini (remove proc_open from disable_functions) to run the multi-process rate limiter race.');
        }

        $key = 'race@example.test|192.0.2.55';
        $barrierDir = $this->directory.DIRECTORY_SEPARATOR.'barrier';

        if (! mkdir($barrierDir, 0777, true) && ! is_dir($barrierDir)) {
            $this->fail("Unable to create the race barrier directory [{$barrierDir}].");
        }

        $workerScript = __DIR__.DIRECTORY_SEPARATOR.'Concerns'.DIRECTORY_SEPARATOR.'rate_limiter_race_worker.php';

        if (! is_file($workerScript)) {
            $this->fail("Rate limiter race worker script is missing [{$workerScript}].");
        }

        $environment = $this->workerEnvironment();
        $processes = [];
        $stdoutPaths = [];
        $stderrPaths = [];

        try {
            for ($worker = 1; $worker <= self::WORKERS; $worker++) {
                $stdoutPath = $barrierDir.DIRECTORY_SEPARATOR."worker-{$worker}.stdout.log";
                $stderrPath = $barrierDir.DIRECTORY_SEPARATOR."worker-{$worker}.stderr.log";

                $stdoutPaths[$worker] = $stdoutPath;
                $stderrPaths[$worker] = $stderrPath;

                $command = [
                    PHP_BINARY,
                    $workerScript,
                    $this->databasePath,
                    $barrierDir,
                    (string) $worker,
                    (string) self::INCREMENTS_PER_WORKER,
                    $key,
                ];

                $process = proc_open($command, [
                    0 => ['pipe', 'r'],
                    1 => ['file', $stdoutPath, 'w'],
                    2 => ['file', $stderrPath, 'w'],
                ], $pipes, base_path(), $environment);

                if (! is_resource($process)) {
                    throw new RuntimeException("Unable to start rate limiter race worker [{$worker}].");
                }

                if (isset($pipes[0]) && is_resource($pipes[0])) {
                    fclose($pipes[0]);
                }

                $processes[$worker] = $process;
            }

            $this->waitUntilReady($processes, $barrierDir, $stderrPaths);

            if (file_put_contents($barrierDir.DIRECTORY_SEPARATOR.'go', 'go') === false) {
                throw new RuntimeException('Unable to release the rate limiter race start barrier.');
            }

            $this->waitForExit($processes);
        } finally {
            $this->closeProcesses($processes);
        }

        $errors = [];

        for ($worker = 1; $worker <= self::WORKERS; $worker++) {
            $resultPath = $barrierDir.DIRECTORY_SEPARATOR."result-{$worker}.json";
            $rawResult = is_file($resultPath) ? file_get_contents($resultPath) : false;
            $decoded = is_string($rawResult) ? json_decode($rawResult, true) : null;

            if (! is_array($decoded) || ($decoded['status'] ?? null) !== 'ok') {
                $stderr = is_file($stderrPaths[$worker])
                    ? trim((string) file_get_contents($stderrPaths[$worker]))
                    : '';

                $errors[] = sprintf(
                    'worker %d: %s%s',
                    $worker,
                    is_array($decoded)
                        ? (string) ($decoded['error_class'] ?? 'unknown').': '.(string) ($decoded['error'] ?? 'no message')
                        : 'no parsable result',
                    $stderr === '' ? '' : "\n".$stderr,
                );
            }
        }

        $this->assertSame([], $errors, "Rate limiter race workers failed:\n".implode("\n", $errors));

        $row = DB::connection(self::CONNECTION)
            ->table('rate_limits')
            ->where('key', $key)
            ->where('scope', 'race')
            ->first();

        $this->assertNotNull($row, 'The race did not produce a rate_limits row.');
        $this->assertSame(
            self::WORKERS * self::INCREMENTS_PER_WORKER,
            (int) $row->attempts,
            'Concurrent increments must add up exactly once per hit.',
        );
        $this->assertSame(
            1,
            DB::connection(self::CONNECTION)->table('rate_limits')->where('scope', 'race')->count(),
            'The unique (key, scope) index must keep one row.',
        );
        $this->assertTrue(Carbon::parse($row->expires_at)->isFuture());
    }

    /**
     * @param  array<int, resource>  $processes
     * @param  array<int, string>  $stderrPaths
     */
    private function waitUntilReady(array $processes, string $barrierDir, array $stderrPaths): void
    {
        $deadline = microtime(true) + self::STARTUP_TIMEOUT_SECONDS;

        while (true) {
            $missing = [];

            for ($worker = 1; $worker <= self::WORKERS; $worker++) {
                if (! is_file($barrierDir.DIRECTORY_SEPARATOR."ready-{$worker}")) {
                    $missing[] = $worker;
                }
            }

            if ($missing === []) {
                return;
            }

            foreach ($processes as $worker => $process) {
                $status = proc_get_status($process);

                if (($status['running'] ?? true) === false && in_array($worker, $missing, true)) {
                    $stderr = is_file($stderrPaths[$worker])
                        ? trim((string) file_get_contents($stderrPaths[$worker]))
                        : '';

                    throw new RuntimeException(
                        "Rate limiter race worker [{$worker}] exited before the start barrier."
                        .($stderr === '' ? '' : "\n".$stderr),
                    );
                }
            }

            if (microtime(true) > $deadline) {
                throw new RuntimeException(
                    'Timed out waiting for rate limiter race workers. Missing: '.implode(', ', $missing).'.',
                );
            }

            usleep(10_000);
        }
    }

    /**
     * @param  array<int, resource>  $processes
     */
    private function waitForExit(array $processes): void
    {
        $deadline = microtime(true) + self::RACE_TIMEOUT_SECONDS;
        $running = $processes;

        while ($running !== []) {
            foreach ($running as $worker => $process) {
                if (($status = proc_get_status($process)) && ($status['running'] ?? false) === false) {
                    unset($running[$worker]);
                }
            }

            if ($running === []) {
                return;
            }

            if (microtime(true) > $deadline) {
                foreach (array_keys($running) as $worker) {
                    proc_terminate($processes[$worker]);
                }

                throw new RuntimeException('Timed out waiting for rate limiter race workers.');
            }

            usleep(10_000);
        }
    }

    /**
     * @param  array<int, resource>  $processes
     */
    private function closeProcesses(array $processes): void
    {
        foreach ($processes as $process) {
            if (! is_resource($process)) {
                continue;
            }

            $status = proc_get_status($process);

            if (($status['running'] ?? false) === true) {
                proc_terminate($process);
                usleep(20_000);
            }

            proc_close($process);
        }
    }

    /**
     * @return array<string, string>
     */
    private function workerEnvironment(): array
    {
        $environment = getenv();
        $environment = is_array($environment) ? $environment : [];

        unset($environment['DB_URL']);

        return array_merge($environment, [
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'BCRYPT_ROUNDS' => '4',
            'BROADCAST_CONNECTION' => 'null',
            'CACHE_STORE' => 'array',
            'DB_CONNECTION' => 'sqlite',
            'DB_DATABASE' => $this->databasePath,
            'DB_FOREIGN_KEYS' => 'true',
            'DB_SQLITE_BUSY_TIMEOUT' => '5000',
            'DB_SQLITE_JOURNAL_MODE' => 'WAL',
            'DB_SQLITE_SYNCHRONOUS' => 'NORMAL',
            'DB_SQLITE_TRANSACTION_MODE' => 'IMMEDIATE',
            'LOG_CHANNEL' => 'errorlog',
            'MAIL_MAILER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'SESSION_DRIVER' => 'array',
        ]);
    }

    private function removeDirectory(string $directory): void
    {
        $items = scandir($directory);

        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $path = $directory.DIRECTORY_SEPARATOR.$item;

            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($directory);
    }
}
