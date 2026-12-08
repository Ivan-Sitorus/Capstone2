<?php

namespace Tests\Feature\Concurrency;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Tests\TestCase;

/**
 * Multi-process SQLite race harness for the three code generators.
 *
 * Skipped by default (RUN_RACE_TESTS=1 enables it). The original P1-07
 * scenarios cover the model/service call sites; after P2-10 the adjustment
 * scenario uses StockReconciliationService::createAdjustment(), which
 * allocates the ADJ code and inserts the row in one BEGIN IMMEDIATE
 * transaction. P2-05 adds generator-* scenarios that call
 * App\Support\CodeGenerator directly (generate + insert in one BEGIN
 * IMMEDIATE transaction) so the reusable generator is proven independently of
 * the call-site wiring.
 *
 * RACE_WORKERS may lower the worker count for local diagnosis; the default and
 * evidence target is 20 separate PHP processes.
 */
class CodeGenerationRaceTest extends TestCase
{
    private const DEFAULT_WORKERS = 20;

    private const STARTUP_TIMEOUT_SECONDS = 30;

    private const RACE_TIMEOUT_SECONDS = 90;

    private string $tempDir;

    private string $databasePath;

    protected function setUp(): void
    {
        parent::setUp();

        // Opt-in harness: the default suite keeps its runtime budget; the race
        // job runs it with RUN_RACE_TESTS=1. issue: P11-06; expires: 2027-03-31.
        if (! $this->raceTestsEnabled()) {
            $this->markTestSkipped('Set RUN_RACE_TESTS=1 (RACE_WORKERS optionally overrides the 20-process default) to run the multi-process code generation race harness.');
        }

        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'minepos-code-race-'.bin2hex(random_bytes(8));

        if (! mkdir($this->tempDir, 0777, true) && ! is_dir($this->tempDir)) {
            $this->fail("Unable to create the code generation race temp directory [{$this->tempDir}].");
        }

        $this->databasePath = $this->tempDir.DIRECTORY_SEPARATOR.'race.sqlite';
        $this->prepareDatabase();
    }

    protected function tearDown(): void
    {
        if (isset($this->tempDir) && is_dir($this->tempDir)) {
            $this->removeDirectory($this->tempDir);
        }

        parent::tearDown();
    }

    public function test_order_codes_are_unique_across_concurrent_workers(): void
    {
        $race = $this->runRace('order');

        $this->assertRaceOutcome(
            race: $race,
            scenario: 'order',
            table: 'orders',
            column: 'order_code',
            pattern: '/^ORD-\d{6}-\d{4}$/',
        );
    }

    public function test_batch_codes_are_unique_across_concurrent_workers(): void
    {
        $race = $this->runRace('batch');

        $this->assertRaceOutcome(
            race: $race,
            scenario: 'batch',
            table: 'ingredient_batches',
            column: 'batch_code',
            pattern: '/^BAT-\d{6}-\d{3}$/',
        );
    }

    public function test_adjustment_codes_are_unique_across_concurrent_workers(): void
    {
        $race = $this->runRace('adjustment');

        $this->assertRaceOutcome(
            race: $race,
            scenario: 'adjustment',
            table: 'stock_adjustments',
            column: 'code',
            pattern: '/^ADJ-\d{6}-\d+$/',
        );
    }

    public function test_generator_order_codes_are_unique_across_concurrent_workers(): void
    {
        $race = $this->runRace('generator-order');

        $this->assertRaceOutcome(
            race: $race,
            scenario: 'generator-order',
            table: 'orders',
            column: 'order_code',
            pattern: '/^ORD-\d{6}-\d{4}$/',
        );
    }

    public function test_generator_batch_codes_are_unique_across_concurrent_workers(): void
    {
        $race = $this->runRace('generator-batch');

        $this->assertRaceOutcome(
            race: $race,
            scenario: 'generator-batch',
            table: 'ingredient_batches',
            column: 'batch_code',
            pattern: '/^BAT-\d{6}-\d{3}$/',
        );
    }

    public function test_generator_adjustment_codes_are_unique_across_concurrent_workers(): void
    {
        $race = $this->runRace('generator-adjustment');

        $this->assertRaceOutcome(
            race: $race,
            scenario: 'generator-adjustment',
            table: 'stock_adjustments',
            column: 'code',
            pattern: '/^ADJ-\d{6}-\d+$/',
        );
    }

    private function raceTestsEnabled(): bool
    {
        return getenv('RUN_RACE_TESTS') === '1'
            || ($_SERVER['RUN_RACE_TESTS'] ?? null) === '1';
    }

    private function workerCount(): int
    {
        $override = getenv('RACE_WORKERS');

        if ($override === false || $override === '') {
            return self::DEFAULT_WORKERS;
        }

        return max(2, min(50, (int) $override));
    }

    private function prepareDatabase(): void
    {
        $connection = config('database.connections.sqlite');
        $connection['database'] = $this->databasePath;
        $connection['url'] = null;
        $connection['busy_timeout'] = 5000;
        $connection['journal_mode'] = 'WAL';
        $connection['synchronous'] = 'NORMAL';
        $connection['transaction_mode'] = 'IMMEDIATE';

        config(['database.connections.race_sqlite' => $connection]);

        $exitCode = Artisan::call('migrate', [
            '--database' => 'race_sqlite',
            '--force' => true,
        ]);

        $output = Artisan::output();

        if ($exitCode !== 0) {
            $this->fail("Race database migration failed with exit code [{$exitCode}].\n{$output}");
        }

        DB::connection('race_sqlite')->table('ingredients')->insert([
            'name' => 'Race Ingredient',
            'unit' => 'gram',
            'batch_mode' => 'fefo',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::purge('race_sqlite');
    }

    /**
     * @return array{
     *     results: array<int, array<string, mixed>>,
     *     exit_codes: array<int, int|null>,
     *     stdout: array<int, string>,
     *     stderr: array<int, string>,
     *     missing_results: list<int>,
     *     timed_out: bool
     * }
     */
    private function runRace(string $scenario): array
    {
        $workers = $this->workerCount();
        $barrierDir = $this->tempDir.DIRECTORY_SEPARATOR.'barrier-'.$scenario;
        $workerScript = __DIR__.DIRECTORY_SEPARATOR.'Support'.DIRECTORY_SEPARATOR.'code_generation_race_worker.php';

        if (! mkdir($barrierDir, 0777, true) && ! is_dir($barrierDir)) {
            throw new RuntimeException("Unable to create the race barrier directory [{$barrierDir}].");
        }

        if (! is_file($workerScript)) {
            throw new RuntimeException("Race worker script is missing [{$workerScript}].");
        }

        $ingredientId = $this->ingredientId();
        $environment = $this->workerEnvironment();
        $processes = [];
        $stdoutPaths = [];
        $stderrPaths = [];
        $exitCodes = [];
        $timedOut = false;

        try {
            for ($worker = 1; $worker <= $workers; $worker++) {
                $stdoutPath = $barrierDir.DIRECTORY_SEPARATOR."worker-{$worker}.stdout.log";
                $stderrPath = $barrierDir.DIRECTORY_SEPARATOR."worker-{$worker}.stderr.log";

                $stdoutPaths[$worker] = $stdoutPath;
                $stderrPaths[$worker] = $stderrPath;

                $descriptors = [
                    0 => ['pipe', 'r'],
                    1 => ['file', $stdoutPath, 'w'],
                    2 => ['file', $stderrPath, 'w'],
                ];

                $command = [
                    PHP_BINARY,
                    $workerScript,
                    $scenario,
                    $this->databasePath,
                    $barrierDir,
                    (string) $worker,
                    (string) $ingredientId,
                ];

                $process = proc_open($command, $descriptors, $pipes, base_path(), $environment);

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

            $timedOut = ! $this->waitForExit($processes, self::RACE_TIMEOUT_SECONDS);
        } finally {
            $exitCodes = $this->closeProcesses($processes);
        }

        $results = [];
        $stdout = [];
        $stderr = [];
        $missingResults = [];

        for ($worker = 1; $worker <= $workers; $worker++) {
            $resultPath = $barrierDir.DIRECTORY_SEPARATOR."result-{$worker}.json";
            $rawResult = is_file($resultPath) ? file_get_contents($resultPath) : false;
            $decoded = is_string($rawResult) ? json_decode($rawResult, true) : null;

            if (is_array($decoded)) {
                $results[$worker] = $decoded;
            } else {
                $missingResults[] = $worker;
                $results[$worker] = [
                    'worker' => $worker,
                    'scenario' => $scenario,
                    'status' => 'error',
                    'code' => null,
                    'error_class' => 'MissingRaceWorkerResult',
                    'error' => 'The worker did not write a parsable result file.',
                ];
            }

            $stdout[$worker] = is_file($stdoutPaths[$worker])
                ? (string) file_get_contents($stdoutPaths[$worker])
                : '';
            $stderr[$worker] = is_file($stderrPaths[$worker])
                ? (string) file_get_contents($stderrPaths[$worker])
                : '';
        }

        return [
            'results' => $results,
            'exit_codes' => $exitCodes,
            'stdout' => $stdout,
            'stderr' => $stderr,
            'missing_results' => $missingResults,
            'timed_out' => $timedOut,
        ];
    }

    /**
     * @param  array<int, resource>  $processes
     * @param  array<int, string>  $stderrPaths
     */
    private function waitUntilReady(array $processes, string $barrierDir, int $workers, array $stderrPaths): void
    {
        $deadline = microtime(true) + self::STARTUP_TIMEOUT_SECONDS;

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
                    throw new RuntimeException(
                        "Race worker [{$worker}] exited before reaching the start barrier."
                        .$this->stderrSuffix($stderrPaths[$worker]),
                    );
                }
            }

            if (microtime(true) > $deadline) {
                throw new RuntimeException(
                    'Timed out waiting for race workers to become ready. Missing workers: '
                    .implode(', ', $missing)
                    .$this->stderrSuffix($stderrPaths[$missing[0]] ?? ''),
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

    private function ingredientId(): int
    {
        $pdo = $this->pdo();
        $ingredientId = (int) $pdo->query('select id from ingredients order by id limit 1')->fetchColumn();
        $pdo = null;

        if ($ingredientId < 1) {
            throw new RuntimeException('Race database has no seeded ingredient.');
        }

        return $ingredientId;
    }

    /**
     * @param  array{
     *     results: array<int, array<string, mixed>>,
     *     exit_codes: array<int, int|null>,
     *     stdout: array<int, string>,
     *     stderr: array<int, string>,
     *     missing_results: list<int>,
     *     timed_out: bool
     * }  $race
     */
    private function assertRaceOutcome(
        array $race,
        string $scenario,
        string $table,
        string $column,
        string $pattern,
    ): void {
        $expectedWorkers = $this->workerCount();
        $results = array_values($race['results']);
        $successful = array_values(array_filter(
            $results,
            static fn (array $result): bool => ($result['status'] ?? null) === 'ok',
        ));
        $errors = array_values(array_filter(
            $results,
            static fn (array $result): bool => ($result['status'] ?? null) === 'error',
        ));

        $generatedCodes = [];

        foreach ($results as $result) {
            if (isset($result['code']) && is_string($result['code']) && $result['code'] !== '') {
                $generatedCodes[] = $result['code'];
            }
        }

        $codeCounts = $generatedCodes === [] ? [] : array_count_values($generatedCodes);
        $duplicateCodes = array_keys(array_filter(
            $codeCounts,
            static fn (int $count): bool => $count > 1,
        ));
        $formatViolations = array_values(array_filter(
            $generatedCodes,
            static fn (string $code): bool => preg_match($pattern, $code) !== 1,
        ));

        $pdo = $this->pdo();
        $rowCount = (int) $pdo->query("select count(*) from \"{$table}\"")->fetchColumn();
        $distinctCount = (int) $pdo->query("select count(distinct \"{$column}\") from \"{$table}\"")->fetchColumn();
        $duplicateRows = $pdo->query(
            "select \"{$column}\", count(*) as aggregate from \"{$table}\" "
            ."group by \"{$column}\" having count(*) > 1",
        )->fetchAll(PDO::FETCH_ASSOC);
        $pdo = null;

        $message = $this->raceFailureMessage(
            scenario: $scenario,
            expectedWorkers: $expectedWorkers,
            results: $results,
            errors: $errors,
            codeCounts: $codeCounts,
            duplicateCodes: $duplicateCodes,
            formatViolations: $formatViolations,
            table: $table,
            column: $column,
            rowCount: $rowCount,
            distinctCount: $distinctCount,
            duplicateRows: $duplicateRows,
            race: $race,
        );

        $this->assertFalse($race['timed_out'], $message);
        $this->assertCount($expectedWorkers, $results, $message);
        $this->assertCount($expectedWorkers, $successful, $message);
        $this->assertSame([], $duplicateCodes, $message);
        $this->assertSame([], $formatViolations, $message);
        $this->assertSame($expectedWorkers, $rowCount, $message);
        $this->assertSame($expectedWorkers, $distinctCount, $message);
        $this->assertSame([], $duplicateRows, $message);
    }

    /**
     * @param  array<int, array<string, mixed>>  $results
     * @param  array<int, array<string, mixed>>  $errors
     * @param  array<string, int>  $codeCounts
     * @param  list<string>  $duplicateCodes
     * @param  list<string>  $formatViolations
     * @param  array<int, array<string, mixed>>  $duplicateRows
     * @param  array{
     *     results: array<int, array<string, mixed>>,
     *     exit_codes: array<int, int|null>,
     *     stdout: array<int, string>,
     *     stderr: array<int, string>,
     *     missing_results: list<int>,
     *     timed_out: bool
     * }  $race
     */
    private function raceFailureMessage(
        string $scenario,
        int $expectedWorkers,
        array $results,
        array $errors,
        array $codeCounts,
        array $duplicateCodes,
        array $formatViolations,
        string $table,
        string $column,
        int $rowCount,
        int $distinctCount,
        array $duplicateRows,
        array $race,
    ): string {
        $lines = [
            "Code generation race failed for scenario [{$scenario}].",
            "Workers requested: {$expectedWorkers}; results parsed: ".count($results)
                .'; ok: '.(count($results) - count($errors)).'; errors: '.count($errors)
                .'; timed out: '.($race['timed_out'] ? 'yes' : 'no').'.',
            'Missing result files: '.($race['missing_results'] === [] ? 'none' : implode(', ', $race['missing_results'])).'.',
            'Generated code counts: '.json_encode($codeCounts, JSON_UNESCAPED_SLASHES).'.',
            'Duplicate generated codes: '.json_encode($duplicateCodes, JSON_UNESCAPED_SLASHES).'.',
            'Format violations: '.json_encode($formatViolations, JSON_UNESCAPED_SLASHES).'.',
            "Persisted {$table} rows: {$rowCount}; distinct {$column}: {$distinctCount}.",
            'Duplicate persisted rows: '.json_encode($duplicateRows, JSON_UNESCAPED_SLASHES).'.',
        ];

        foreach ($errors as $error) {
            $lines[] = sprintf(
                'Worker %s error [%s]: %s',
                $error['worker'] ?? '?',
                $error['error_class'] ?? 'unknown',
                $error['error'] ?? 'no message',
            );
        }

        foreach ($race['stderr'] as $worker => $stderr) {
            if (trim($stderr) !== '') {
                $lines[] = "Worker {$worker} stderr:\n".mb_substr(trim($stderr), 0, 2000);
            }
        }

        $lines[] = 'Exit codes: '.json_encode($race['exit_codes'], JSON_UNESCAPED_SLASHES).'.';

        return implode("\n", $lines);
    }

    private function stderrSuffix(string $path): string
    {
        if ($path === '' || ! is_file($path)) {
            return '';
        }

        $stderr = trim((string) file_get_contents($path));

        return $stderr === '' ? '' : "\nstderr:\n".mb_substr($stderr, 0, 2000);
    }

    private function pdo(): PDO
    {
        $pdo = new PDO('sqlite:'.$this->databasePath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        $pdo->exec('PRAGMA busy_timeout = 5000');

        return $pdo;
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
