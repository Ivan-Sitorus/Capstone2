<?php

declare(strict_types=1);

use App\Support\DatabaseRateLimiter;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;

$databasePath = $argv[1] ?? '';
$barrierDir = $argv[2] ?? '';
$workerId = (int) ($argv[3] ?? 0);
$increments = (int) ($argv[4] ?? 0);
$key = $argv[5] ?? '';

$resultFile = $barrierDir.DIRECTORY_SEPARATOR.'result-'.$workerId.'.json';

$writeResult = static function (array $payload) use ($resultFile): void {
    file_put_contents(
        $resultFile,
        json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES).PHP_EOL,
    );
};

try {
    if ($databasePath === '' || $barrierDir === '' || $workerId < 1 || $increments < 1 || $key === '') {
        throw new InvalidArgumentException('Missing rate limiter race worker arguments.');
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
        'cache.default' => 'array',
    ]);

    DB::purge('sqlite');
    DB::connection('sqlite')->getPdo();

    file_put_contents($barrierDir.DIRECTORY_SEPARATOR.'ready-'.$workerId, 'ready');

    $barrierDeadline = microtime(true) + 30;

    while (! is_file($barrierDir.DIRECTORY_SEPARATOR.'go')) {
        if (microtime(true) > $barrierDeadline) {
            throw new RuntimeException('Timed out waiting for the race start barrier.');
        }

        usleep(1_000);
    }

    $limiter = new DatabaseRateLimiter(
        cache: $app->make('cache')->store('array'),
        connection: DB::connection('sqlite'),
        table: 'rate_limits',
        scope: 'race',
    );

    for ($i = 0; $i < $increments; $i++) {
        $limiter->increment($key, 300);
    }

    $writeResult([
        'worker' => $workerId,
        'status' => 'ok',
        'attempts' => $limiter->attempts($key),
    ]);
} catch (Throwable $e) {
    $writeResult([
        'worker' => $workerId,
        'status' => 'error',
        'error_class' => $e::class,
        'error' => $e->getMessage(),
    ]);
}
