<?php

namespace Tests\Feature\Concurrency\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * File-backed SQLite fixture and small multi-process barrier runner for the
 * P1-16 stock/payment contention tests.
 *
 * Each test owns a private database file; production and the phpunit in-memory
 * connection are never touched. Workers are separate PHP processes so the two
 * writes really overlap at the SQLite lock boundary.
 */
trait InteractsWithRaceDatabase
{
    protected string $raceDirectory;

    protected string $raceDatabasePath;

    protected string $raceConnection = 'p1_16_race';

    protected string $busyConnection = 'p1_16_busy_worker';

    protected function bootRaceDatabase(): void
    {
        $this->raceDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'minepos-p1-16-'.bin2hex(random_bytes(8));

        if (! mkdir($this->raceDirectory, 0777, true) && ! is_dir($this->raceDirectory)) {
            throw new RuntimeException("Unable to create the race temp directory [{$this->raceDirectory}].");
        }

        $this->raceDatabasePath = $this->raceDirectory.DIRECTORY_SEPARATOR.'race.sqlite';

        config(['database.connections.'.$this->raceConnection => $this->raceConnectionConfig()]);

        $exitCode = Artisan::call('migrate', [
            '--database' => $this->raceConnection,
            '--force' => true,
        ]);

        if ($exitCode !== 0) {
            throw new RuntimeException(
                "Race database migration failed with exit code [{$exitCode}].\n".Artisan::output()
            );
        }

        DB::purge($this->raceConnection);
    }

    protected function shutdownRaceDatabase(): void
    {
        config(['database.default' => 'sqlite']);

        DB::purge($this->busyConnection);
        DB::purge($this->raceConnection);

        if (isset($this->raceDirectory) && is_dir($this->raceDirectory)) {
            $this->removeDirectory($this->raceDirectory);
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function raceConnectionConfig(): array
    {
        return [
            'driver' => 'sqlite',
            'database' => $this->raceDatabasePath,
            'prefix' => '',
            'foreign_key_constraints' => true,
            'busy_timeout' => 5000,
            'journal_mode' => 'WAL',
            'synchronous' => 'NORMAL',
            'transaction_mode' => 'IMMEDIATE',
        ];
    }

    /**
     * @return array{menu_id: int, ingredient_id: int, batch_id: int}
     */
    protected function seedStockMenu(float $quantity = 1.0, string $label = 'Race'): array
    {
        $db = DB::connection($this->raceConnection);

        $categoryId = (int) $db->table('menu_categories')->insertGetId([
            'name' => $label.' Category',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $ingredientId = (int) $db->table('ingredients')->insertGetId([
            'name' => $label.' Ingredient',
            'unit' => 'gram',
            'low_stock_threshold' => null,
            'batch_mode' => 'fefo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $menuId = (int) $db->table('menus')->insertGetId([
            'category_id' => $categoryId,
            'name' => $label.' Menu',
            'price' => 10_000,
            'cost_price' => 5_000,
            'image' => null,
            'status' => 'active',
            'discounted_price' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $db->table('menu_ingredients')->insert([
            'menu_id' => $menuId,
            'ingredient_id' => $ingredientId,
            'quantity_used' => 1,
            'unit' => 'gram',
        ]);

        $batchId = (int) $db->table('ingredient_batches')->insertGetId([
            'ingredient_id' => $ingredientId,
            'quantity' => $quantity,
            'expiry_date' => null,
            'received_at' => now(),
            'batch_code' => 'RACE-'.Str::upper(Str::random(12)),
            'allow_expired_usage' => false,
            'initial_quantity' => $quantity,
            'supplier_name' => null,
            'total_cost' => 0,
            'payment_status' => 'unpaid',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return [
            'menu_id' => $menuId,
            'ingredient_id' => $ingredientId,
            'batch_id' => $batchId,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    protected function insertRaceOrder(array $attributes = []): int
    {
        $db = DB::connection($this->raceConnection);

        return (int) $db->table('orders')->insertGetId(array_merge([
            'customer_name' => 'Race Customer',
            'phone' => null,
            'order_code' => 'ORD-RACE-'.Str::upper(Str::random(16)),
            'table_id' => null,
            'cashier_id' => null,
            'processed_by' => null,
            'status' => 'pending',
            'order_type' => 'qr',
            'receipt_token' => (string) Str::uuid(),
            'qris_resubmit_attempts' => 0,
            'qris_status' => null,
            'total_amount' => 0,
            'payment_method' => null,
            'payment_proof' => null,
            'rejection_note' => null,
            'qris_note' => null,
            'processed_at' => null,
            'completed_at' => null,
            'cancelled_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));
    }

    protected function insertRaceUser(string $role = 'cashier'): int
    {
        $db = DB::connection($this->raceConnection);

        return (int) $db->table('users')->insertGetId([
            'name' => 'Race Cashier',
            'email' => 'race-'.Str::lower(Str::random(16)).'@example.test',
            'role' => $role,
            'status' => 'active',
            'email_verified_at' => now(),
            'password' => bcrypt('password'),
            'must_change_password' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Run N worker processes behind a shared start barrier.
     *
     * @param  list<array<string, mixed>>  $payloads  one payload per worker
     * @return array<int, array<string, mixed>>
     */
    protected function runRaceWorkers(string $scenario, array $payloads): array
    {
        $workers = count($payloads);
        $barrierDir = $this->raceDirectory.DIRECTORY_SEPARATOR
            .'barrier-'.$scenario.'-'.bin2hex(random_bytes(4));

        if (! mkdir($barrierDir, 0777, true) && ! is_dir($barrierDir)) {
            throw new RuntimeException("Unable to create the race barrier directory [{$barrierDir}].");
        }

        $workerScript = __DIR__.DIRECTORY_SEPARATOR.'stock_race_worker.php';

        if (! is_file($workerScript)) {
            throw new RuntimeException("Race worker script is missing [{$workerScript}].");
        }

        $environment = $this->workerEnvironment();
        $processes = [];
        $stdoutPaths = [];
        $stderrPaths = [];
        $exitCodes = [];
        $timedOut = false;

        try {
            for ($worker = 1; $worker <= $workers; $worker++) {
                $payloadPath = $barrierDir.DIRECTORY_SEPARATOR."payload-{$worker}.json";
                $stdoutPath = $barrierDir.DIRECTORY_SEPARATOR."worker-{$worker}.stdout.log";
                $stderrPath = $barrierDir.DIRECTORY_SEPARATOR."worker-{$worker}.stderr.log";

                if (file_put_contents($payloadPath, json_encode($payloads[$worker - 1], JSON_THROW_ON_ERROR)) === false) {
                    throw new RuntimeException("Unable to write the worker payload [{$payloadPath}].");
                }

                $stdoutPaths[$worker] = $stdoutPath;
                $stderrPaths[$worker] = $stderrPath;

                $command = [
                    PHP_BINARY,
                    $workerScript,
                    $scenario,
                    $this->raceDatabasePath,
                    $barrierDir,
                    (string) $worker,
                    $payloadPath,
                ];

                $process = proc_open($command, [
                    0 => ['pipe', 'r'],
                    1 => ['file', $stdoutPath, 'w'],
                    2 => ['file', $stderrPath, 'w'],
                ], $pipes, base_path(), $environment);

                if (! is_resource($process)) {
                    throw new RuntimeException("Unable to start race worker [{$worker}] for scenario [{$scenario}].");
                }

                if (isset($pipes[0]) && is_resource($pipes[0])) {
                    fclose($pipes[0]);
                }

                $processes[$worker] = $process;
            }

            $this->waitUntilReady($processes, $barrierDir, $workers, $stderrPaths);

            if (file_put_contents($barrierDir.DIRECTORY_SEPARATOR.'go', 'go') === false) {
                throw new RuntimeException('Unable to release the race start barrier.');
            }

            $timedOut = ! $this->waitForExit($processes, 30);
        } finally {
            $exitCodes = $this->closeProcesses($processes);
        }

        $results = [];

        for ($worker = 1; $worker <= $workers; $worker++) {
            $resultPath = $barrierDir.DIRECTORY_SEPARATOR."result-{$worker}.json";
            $rawResult = is_file($resultPath) ? file_get_contents($resultPath) : false;
            $decoded = is_string($rawResult) ? json_decode($rawResult, true) : null;

            if (is_array($decoded)) {
                $results[$worker] = $decoded;

                continue;
            }

            $stderr = is_file($stderrPaths[$worker])
                ? trim((string) file_get_contents($stderrPaths[$worker]))
                : '';

            $results[$worker] = [
                'worker' => $worker,
                'scenario' => $scenario,
                'status' => 'error',
                'error_class' => 'MissingRaceWorkerResult',
                'error' => 'The worker did not write a parsable result file.'
                    .($timedOut ? ' Worker timed out.' : '')
                    .($stderr === '' ? '' : "\n".$stderr),
            ];
        }

        return $results;
    }

    /**
     * @param  array<int, array<string, mixed>>  $results
     * @param  list<string>  $expected
     */
    protected function assertWorkerStatuses(array $results, array $expected): void
    {
        $actual = array_map(
            static fn (array $result): string => (string) ($result['status'] ?? 'missing'),
            array_values($results),
        );

        $errors = array_filter(
            array_values($results),
            static fn (array $result): bool => ($result['status'] ?? null) === 'error',
        );

        $detail = $errors === []
            ? ''
            : "\nWorker errors:\n".implode("\n", array_map(
                static fn (array $result): string => sprintf(
                    'worker %s [%s]: %s',
                    $result['worker'] ?? '?',
                    $result['error_class'] ?? 'unknown',
                    $result['error'] ?? 'no message',
                ),
                $errors,
            ));

        sort($actual);
        sort($expected);

        $this->assertSame($expected, $actual, 'Unexpected worker outcome.'.$detail);
    }

    /**
     * @param  array<int, resource>  $processes
     * @param  array<int, string>  $stderrPaths
     */
    private function waitUntilReady(array $processes, string $barrierDir, int $workers, array $stderrPaths): void
    {
        $deadline = microtime(true) + 30;

        while (true) {
            $missing = [];

            for ($worker = 1; $worker <= $workers; $worker++) {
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
                        "Race worker [{$worker}] exited before reaching the start barrier."
                        .($stderr === '' ? '' : "\n".$stderr)
                    );
                }
            }

            if (microtime(true) > $deadline) {
                throw new RuntimeException(
                    'Timed out waiting for race workers. Missing: '.implode(', ', $missing).'.'
                );
            }

            usleep(10_000);
        }
    }

    /**
     * @param  array<int, resource>  $processes
     */
    private function waitForExit(array $processes, int $timeoutSeconds): bool
    {
        $deadline = microtime(true) + $timeoutSeconds;
        $running = $processes;

        while ($running !== []) {
            foreach ($running as $worker => $process) {
                $status = proc_get_status($process);

                if (($status['running'] ?? false) === false) {
                    unset($running[$worker]);
                }
            }

            if ($running === []) {
                return true;
            }

            if (microtime(true) > $deadline) {
                foreach (array_keys($running) as $worker) {
                    proc_terminate($processes[$worker]);
                }

                return false;
            }

            usleep(10_000);
        }

        return true;
    }

    /**
     * @param  array<int, resource>  $processes
     * @return array<int, int|null>
     */
    private function closeProcesses(array $processes): array
    {
        $exitCodes = [];

        foreach ($processes as $worker => $process) {
            if (! is_resource($process)) {
                continue;
            }

            $status = proc_get_status($process);

            if (($status['running'] ?? false) === true) {
                proc_terminate($process);
                usleep(20_000);
            }

            $exitCodes[$worker] = proc_close($process);
        }

        return $exitCodes;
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
            'DB_DATABASE' => $this->raceDatabasePath,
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
