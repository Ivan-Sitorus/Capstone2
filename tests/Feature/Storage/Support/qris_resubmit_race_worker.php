<?php

declare(strict_types=1);

use App\Actions\UploadQrisProofAction;
use App\Models\Order;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

$databasePath = $argv[1] ?? '';
$barrierDir = $argv[2] ?? '';
$workerId = (int) ($argv[3] ?? 0);
$payloadPath = $argv[4] ?? '';
$storageRoot = $argv[5] ?? '';

$resultFile = $barrierDir.DIRECTORY_SEPARATOR.'result-'.$workerId.'.json';
$startedAt = hrtime(true);

$writeResult = static function (array $payload) use ($resultFile): void {
    file_put_contents(
        $resultFile,
        json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL,
    );
};

try {
    if ($databasePath === '' || $barrierDir === '' || $workerId < 1 || $payloadPath === '' || $storageRoot === '') {
        throw new InvalidArgumentException('Missing QRIS resubmit race worker arguments.');
    }

    $rawPayload = file_get_contents($payloadPath);

    if (! is_string($rawPayload)) {
        throw new InvalidArgumentException("Unable to read worker payload [{$payloadPath}].");
    }

    /** @var array<string, mixed> $payload */
    $payload = json_decode($rawPayload, true, 512, JSON_THROW_ON_ERROR);
    $orderId = (int) ($payload['order_id'] ?? 0);

    if ($orderId < 1) {
        throw new InvalidArgumentException('Missing race order id.');
    }

    $basePath = dirname(__DIR__, 4);

    require $basePath.'/vendor/autoload.php';

    /** @var Application $app */
    $app = require $basePath.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();

    config([
        'database.default' => 'sqlite',
        'database.connections.sqlite.database' => $databasePath,
        'database.connections.sqlite.foreign_key_constraints' => true,
        'database.connections.sqlite.busy_timeout' => 5000,
        'database.connections.sqlite.journal_mode' => 'WAL',
        'database.connections.sqlite.synchronous' => 'NORMAL',
        'database.connections.sqlite.transaction_mode' => 'IMMEDIATE',
        'filesystems.disks.private.root' => $storageRoot,
    ]);

    DB::purge('sqlite');
    Storage::forgetDisk('private');
    // Open and pragma the connection before the barrier so connection setup
    // does not skew the race.
    DB::connection('sqlite')->getPdo();

    // Both workers bind the row while it still has two attempts, so both pass
    // the action's fast-path cap check before either transaction starts.
    $order = Order::query()->findOrFail($orderId);

    $request = Request::create(
        '/api/pesanan/'.$order->public_id.'/bukti-qris',
        'POST',
        [],
        [],
        ['proof' => UploadedFile::fake()->image('proof.png')],
        ['HTTP_ACCEPT' => 'application/json'],
    );

    file_put_contents($barrierDir.DIRECTORY_SEPARATOR.'ready-'.$workerId, 'ready');

    $barrierDeadline = microtime(true) + 30;

    while (! is_file($barrierDir.DIRECTORY_SEPARATOR.'go')) {
        if (microtime(true) > $barrierDeadline) {
            throw new RuntimeException('Timed out waiting for the race start barrier.');
        }

        usleep(1000);
    }

    $response = app(UploadQrisProofAction::class)->handle($request, $order);
    $httpStatus = $response->getStatusCode();
    $body = $response->getData(true);

    $writeResult([
        'worker' => $workerId,
        'http_status' => $httpStatus,
        'status' => match ($httpStatus) {
            200 => 'ok',
            409 => 'rejected',
            default => 'error',
        },
        'message' => $body['message'] ?? null,
        'attempts' => $order->fresh()?->qris_resubmit_attempts,
        'elapsed_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 3),
    ]);
} catch (Throwable $e) {
    $writeResult([
        'worker' => $workerId,
        'status' => 'error',
        'error_class' => $e::class,
        'error' => mb_substr($e->getMessage(), 0, 500),
        'elapsed_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 3),
    ]);

    exit(1);
}
