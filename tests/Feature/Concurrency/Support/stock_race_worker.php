<?php

declare(strict_types=1);

use App\Exceptions\InsufficientStockException;
use App\Models\Order;
use App\Models\OrderPayment;
use App\Models\User;
use App\Services\InventoryService;
use App\Services\ReceivableService;
use App\Services\Stock\StockReservationService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

$scenario = $argv[1] ?? '';
$databasePath = $argv[2] ?? '';
$barrierDir = $argv[3] ?? '';
$workerId = (int) ($argv[4] ?? 0);
$payloadPath = $argv[5] ?? '';

$resultFile = $barrierDir.DIRECTORY_SEPARATOR.'result-'.$workerId.'.json';
$startedAt = hrtime(true);

$writeResult = static function (array $payload) use ($resultFile): void {
    file_put_contents(
        $resultFile,
        json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL,
    );
};

try {
    if ($scenario === '' || $databasePath === '' || $barrierDir === '' || $workerId < 1 || $payloadPath === '') {
        throw new InvalidArgumentException('Missing stock race worker arguments.');
    }

    $rawPayload = file_get_contents($payloadPath);

    if (! is_string($rawPayload)) {
        throw new InvalidArgumentException("Unable to read worker payload [{$payloadPath}].");
    }

    /** @var array<string, mixed> $payload */
    $payload = json_decode($rawPayload, true, 512, JSON_THROW_ON_ERROR);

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
    ]);

    DB::purge('sqlite');
    // Open and pragma the connection before the barrier so connection setup
    // does not skew the race.
    DB::connection('sqlite')->getPdo();

    file_put_contents($barrierDir.DIRECTORY_SEPARATOR.'ready-'.$workerId, 'ready');

    $barrierDeadline = microtime(true) + 30;

    while (! is_file($barrierDir.DIRECTORY_SEPARATOR.'go')) {
        if (microtime(true) > $barrierDeadline) {
            throw new RuntimeException('Timed out waiting for the race start barrier.');
        }

        usleep(1000);
    }

    switch ($scenario) {
        case 'deduct':
            $menuId = (int) ($payload['menu_id'] ?? 0);
            $quantity = (int) ($payload['quantity'] ?? 0);

            app(InventoryService::class)->decreaseStockForOrder([[
                'menu_id' => $menuId,
                'quantity' => $quantity,
                'reference' => 'race',
                'usage_date' => now()->toDateString(),
            ]]);
            break;

        case 'reserve':
            $order = Order::query()->findOrFail((int) ($payload['order_id'] ?? 0));
            $menuId = (int) ($payload['menu_id'] ?? 0);
            $quantity = (int) ($payload['quantity'] ?? 0);
            $reservations = app(StockReservationService::class);

            DB::transaction(function () use ($reservations, $order, $menuId, $quantity): void {
                $reservations->reserveForOrder($order, [$menuId => $quantity]);
            }, 1);
            break;

        case 'payment':
            $order = Order::query()->findOrFail((int) ($payload['order_id'] ?? 0));
            $actor = User::query()->findOrFail((int) ($payload['user_id'] ?? 0));

            app(ReceivableService::class)->recordPayment($order, [
                'amount' => (int) ($payload['amount'] ?? 0),
                'payment_method' => 'cash',
                'payment_date' => now(),
            ], $actor);
            break;

        case 'void':
            $payment = OrderPayment::query()->findOrFail((int) ($payload['payment_id'] ?? 0));
            $actor = User::query()->findOrFail((int) ($payload['user_id'] ?? 0));

            app(ReceivableService::class)->voidPayment(
                $payment,
                $actor,
                (string) ($payload['reason'] ?? 'race'),
            );
            break;

        case 'receivable':
            $actor = User::query()->findOrFail((int) ($payload['user_id'] ?? 0));

            app(ReceivableService::class)->createReceivable([
                'customer_name' => 'Race Receivable',
                'cashier_id' => $actor->id,
                'items' => [[
                    'menu_id' => (int) ($payload['menu_id'] ?? 0),
                    'quantity' => (int) ($payload['quantity'] ?? 0),
                ]],
                'paid_amount' => (int) ($payload['paid_amount'] ?? 0),
            ], $actor);
            break;

        default:
            throw new InvalidArgumentException("Unknown stock race scenario [{$scenario}].");
    }

    $writeResult([
        'worker' => $workerId,
        'scenario' => $scenario,
        'status' => 'ok',
        'elapsed_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 3),
    ]);
} catch (InsufficientStockException|ValidationException $e) {
    $writeResult([
        'worker' => $workerId,
        'scenario' => $scenario,
        'status' => 'rejected',
        'error_class' => $e::class,
        'error' => mb_substr($e->getMessage(), 0, 500),
        'elapsed_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 3),
    ]);
} catch (Throwable $e) {
    $writeResult([
        'worker' => $workerId,
        'scenario' => $scenario,
        'status' => 'error',
        'error_class' => $e::class,
        'error' => mb_substr($e->getMessage(), 0, 500),
        'elapsed_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 3),
    ]);

    exit(1);
}
