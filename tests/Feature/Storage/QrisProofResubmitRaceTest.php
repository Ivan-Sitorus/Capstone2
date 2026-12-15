<?php

namespace Tests\Feature\Storage;

use App\Actions\UploadQrisProofAction;
use App\Enums\QrisStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Feature\Concurrency\Support\InteractsWithRaceDatabase;
use Tests\TestCase;

/**
 * Two real processes resubmit the last allowed QRIS proof. SQLite has no row
 * locks, so the cap must be re-read inside the immediate transaction: exactly
 * one upload may succeed and the counter must stop at the configured maximum.
 */
class QrisProofResubmitRaceTest extends TestCase
{
    use InteractsWithRaceDatabase;

    private string $storageRoot;

    protected function setUp(): void
    {
        parent::setUp();

        $this->bootRaceDatabase();

        $this->storageRoot = $this->raceDirectory.DIRECTORY_SEPARATOR.'storage';

        if (! mkdir($this->storageRoot, 0777, true) && ! is_dir($this->storageRoot)) {
            throw new RuntimeException("Unable to create the race storage directory [{$this->storageRoot}].");
        }

        config(['filesystems.disks.private.root' => $this->storageRoot]);
        Storage::forgetDisk(UploadQrisProofAction::disk());
    }

    protected function tearDown(): void
    {
        Storage::forgetDisk(UploadQrisProofAction::disk());

        $this->shutdownRaceDatabase();

        parent::tearDown();
    }

    public function test_concurrent_resubmits_at_the_cap_boundary_accept_only_one(): void
    {
        $orderId = $this->insertRaceOrder([
            'status' => 'pending',
            'payment_method' => 'qris',
            'qris_status' => QrisStatus::Rejected->value,
            'qris_resubmit_attempts' => UploadQrisProofAction::MAX_RESUBMIT_ATTEMPTS - 1,
        ]);

        $results = $this->runQrisRaceWorkers($orderId);

        $this->assertWorkerStatuses($results, ['ok', 'rejected']);

        $db = DB::connection($this->raceConnection);
        $order = $db->table('orders')
            ->where('id', $orderId)
            ->first(['qris_resubmit_attempts', 'qris_status', 'payment_method', 'payment_proof']);

        $this->assertSame(UploadQrisProofAction::MAX_RESUBMIT_ATTEMPTS, (int) $order->qris_resubmit_attempts);
        $this->assertSame(QrisStatus::ProofSubmitted->value, (string) $order->qris_status);
        $this->assertSame('qris', (string) $order->payment_method);
        $this->assertNotNull($order->payment_proof);

        // The rejected worker must delete its own upload; only the winning
        // proof remains on the private disk.
        $files = Storage::disk(UploadQrisProofAction::disk())->files(UploadQrisProofAction::DIRECTORY);

        $this->assertSame([(string) $order->payment_proof], $files);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function runQrisRaceWorkers(int $orderId): array
    {
        $workers = 2;
        $barrierDir = $this->raceDirectory.DIRECTORY_SEPARATOR.'barrier-qris-'.bin2hex(random_bytes(4));

        if (! mkdir($barrierDir, 0777, true) && ! is_dir($barrierDir)) {
            throw new RuntimeException("Unable to create the race barrier directory [{$barrierDir}].");
        }

        $workerScript = __DIR__.DIRECTORY_SEPARATOR.'Support'.DIRECTORY_SEPARATOR.'qris_resubmit_race_worker.php';

        if (! is_file($workerScript)) {
            throw new RuntimeException("Race worker script is missing [{$workerScript}].");
        }

        $environment = $this->workerEnvironment();
        $processes = [];
        $stdoutPaths = [];
        $stderrPaths = [];

        try {
            for ($worker = 1; $worker <= $workers; $worker++) {
                $payloadPath = $barrierDir.DIRECTORY_SEPARATOR."payload-{$worker}.json";
                $stdoutPath = $barrierDir.DIRECTORY_SEPARATOR."worker-{$worker}.stdout.log";
                $stderrPath = $barrierDir.DIRECTORY_SEPARATOR."worker-{$worker}.stderr.log";

                if (file_put_contents($payloadPath, json_encode(['order_id' => $orderId], JSON_THROW_ON_ERROR)) === false) {
                    throw new RuntimeException("Unable to write the worker payload [{$payloadPath}].");
                }

                $stdoutPaths[$worker] = $stdoutPath;
                $stderrPaths[$worker] = $stderrPath;

                $command = [
                    PHP_BINARY,
                    $workerScript,
                    $this->raceDatabasePath,
                    $barrierDir,
                    (string) $worker,
                    $payloadPath,
                    $this->storageRoot,
                ];

                $process = proc_open($command, [
                    0 => ['pipe', 'r'],
                    1 => ['file', $stdoutPath, 'w'],
                    2 => ['file', $stderrPath, 'w'],
                ], $pipes, base_path(), $environment);

                if (! is_resource($process)) {
                    throw new RuntimeException("Unable to start QRIS race worker [{$worker}].");
                }

                if (isset($pipes[0]) && is_resource($pipes[0])) {
                    fclose($pipes[0]);
                }

                $processes[$worker] = $process;
            }

            $this->waitUntilQrisWorkersReady($processes, $barrierDir, $workers, $stderrPaths);

            if (file_put_contents($barrierDir.DIRECTORY_SEPARATOR.'go', 'go') === false) {
                throw new RuntimeException('Unable to release the QRIS race start barrier.');
            }

            $this->waitForQrisWorkersExit($processes, 30);
        } finally {
            $this->closeQrisProcesses($processes);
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
                'status' => 'error',
                'error_class' => 'MissingRaceWorkerResult',
                'error' => 'The worker did not write a parsable result file.'
                    .($stderr === '' ? '' : "\n".$stderr),
            ];
        }

        return $results;
    }

    /**
     * @param  array<int, resource>  $processes
     * @param  array<int, string>  $stderrPaths
     */
    private function waitUntilQrisWorkersReady(array $processes, string $barrierDir, int $workers, array $stderrPaths): void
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
                        "QRIS race worker [{$worker}] exited before reaching the start barrier."
                        .($stderr === '' ? '' : "\n".$stderr)
                    );
                }
            }

            if (microtime(true) > $deadline) {
                throw new RuntimeException(
                    'Timed out waiting for QRIS race workers. Missing: '.implode(', ', $missing).'.'
                );
            }

            usleep(10_000);
        }
    }

    /**
     * @param  array<int, resource>  $processes
     */
    private function waitForQrisWorkersExit(array $processes, int $timeoutSeconds): void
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
                return;
            }

            if (microtime(true) > $deadline) {
                foreach (array_keys($running) as $worker) {
                    proc_terminate($processes[$worker]);
                }

                throw new RuntimeException('Timed out waiting for QRIS race workers to finish.');
            }

            usleep(10_000);
        }
    }

    /**
     * @param  array<int, resource>  $processes
     */
    private function closeQrisProcesses(array $processes): void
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
}
