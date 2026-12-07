<?php

declare(strict_types=1);

use App\Enums\AdjustmentType;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\PaymentStatus;
use App\Models\IngredientBatch;
use App\Models\Order;
use App\Services\StockReconciliationService;
use App\Support\CodeGenerator;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$scenario = $argv[1] ?? '';
$databasePath = $argv[2] ?? '';
$barrierDir = $argv[3] ?? '';
$workerId = (int) ($argv[4] ?? 0);
$ingredientId = (int) ($argv[5] ?? 0);

$resultFile = $barrierDir.DIRECTORY_SEPARATOR.'result-'.$workerId.'.json';
$startedAt = hrtime(true);
$generatedCode = null;

$writeResult = static function (array $payload) use ($resultFile): void {
    file_put_contents(
        $resultFile,
        json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL,
    );
};

try {
    if ($scenario === '' || $databasePath === '' || $barrierDir === '' || $workerId < 1 || $ingredientId < 1) {
        throw new InvalidArgumentException('Missing code generation race worker arguments.');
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
        case 'order':
            $order = Order::create([
                'status' => OrderStatus::Pending->value,
                'order_type' => OrderType::Cashier->value,
                'total_amount' => 10_000,
            ]);
            $generatedCode = $order->order_code;
            break;

        case 'batch':
            $batch = IngredientBatch::create([
                'ingredient_id' => $ingredientId,
                'quantity' => 1,
                'total_cost' => 1_000,
                'payment_status' => PaymentStatus::Unpaid->value,
                'received_at' => now(),
            ]);
            $generatedCode = $batch->batch_code;
            break;

        case 'adjustment':
            // P2-10: the service allocates the ADJ code and inserts the row in
            // one BEGIN IMMEDIATE transaction (unique index + retry as the
            // second layer), mirroring createManualAdjustment().
            $adjustment = StockReconciliationService::createAdjustment([
                'ingredient_id' => $ingredientId,
                'adjustment_type' => AdjustmentType::Decrease->value,
                'quantity' => 1,
                'quantity_before' => 0,
                'quantity_after' => 0,
                'adjusted_at' => now(),
            ]);
            $generatedCode = $adjustment->code;
            break;

        case 'generator-order':
            $generatedCode = CodeGenerator::create(
                CodeGenerator::ORDER,
                static function (string $code): string {
                    DB::table('orders')->insert([
                        'order_code' => $code,
                        'status' => OrderStatus::Pending->value,
                        'order_type' => OrderType::Cashier->value,
                        'receipt_token' => (string) Str::uuid(),
                        'total_amount' => 10_000,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    return $code;
                },
            );
            break;

        case 'generator-batch':
            $generatedCode = CodeGenerator::create(
                CodeGenerator::BATCH,
                static function (string $code) use ($ingredientId): string {
                    DB::table('ingredient_batches')->insert([
                        'ingredient_id' => $ingredientId,
                        'quantity' => 1,
                        'batch_code' => $code,
                        'total_cost' => 1_000,
                        'payment_status' => PaymentStatus::Unpaid->value,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    return $code;
                },
            );
            break;

        case 'generator-adjustment':
            $generatedCode = CodeGenerator::create(
                CodeGenerator::ADJUSTMENT,
                static function (string $code) use ($ingredientId): string {
                    DB::table('stock_adjustments')->insert([
                        'code' => $code,
                        'ingredient_id' => $ingredientId,
                        'adjustment_type' => AdjustmentType::Decrease->value,
                        'quantity' => -1,
                        'quantity_before' => 0,
                        'quantity_after' => 0,
                        'adjusted_at' => now(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);

                    return $code;
                },
            );
            break;

        default:
            throw new InvalidArgumentException("Unknown code generation race scenario [{$scenario}].");
    }

    $writeResult([
        'worker' => $workerId,
        'scenario' => $scenario,
        'status' => 'ok',
        'code' => $generatedCode,
        'elapsed_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 3),
    ]);
} catch (Throwable $e) {
    $writeResult([
        'worker' => $workerId,
        'scenario' => $scenario,
        'status' => 'error',
        'code' => $generatedCode,
        'error_class' => $e::class,
        'error' => mb_substr($e->getMessage(), 0, 500),
        'elapsed_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 3),
    ]);

    exit(1);
}
