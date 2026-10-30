<?php

namespace App\Support;

use App\Models\DataminingRun;

/**
 * Memo per request untuk run data-mining.
 *
 * Filament merender beberapa widget untuk satu run dalam request yang sama.
 * Setiap widget sebelumnya memanggil DataminingRun::find() dan men-decode
 * payload lagi. Ini menyimpan satu instance model (dan karena itu satu payload
 * ter-decode) per id run selama request, lalu dibersihkan saat request selesai.
 */
final class DataminingPayload
{
    /** @var array<int, DataminingRun|null> */
    private static array $runs = [];

    private static bool $flushRegistered = false;

    public static function run(?int $runId): ?DataminingRun
    {
        if ($runId === null) {
            return null;
        }

        if (! array_key_exists($runId, self::$runs)) {
            self::$runs[$runId] = DataminingRun::find($runId);
            self::registerFlush();
        }

        return self::$runs[$runId];
    }

    public static function payload(?int $runId): array
    {
        return self::run($runId)?->payload ?? [];
    }

    public static function flush(): void
    {
        self::$runs = [];
        self::$flushRegistered = false;
        DataminingSummary::flush();
    }

    private static function registerFlush(): void
    {
        if (self::$flushRegistered) {
            return;
        }

        self::$flushRegistered = true;

        app()->terminating(function (): void {
            self::flush();
        });
    }
}
