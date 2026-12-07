<?php

namespace App\Support\Datamining;

use App\Models\DataminingRun;
use App\Support\DataminingPayload;

/**
 * Memo payload kanonis per run untuk satu request.
 *
 * Filament merender beberapa widget untuk satu run; memo ini menjaga satu
 * instance model (dan satu payload tervalidasi) per id. Payload non-v2 tetap
 * null dan tidak dijadikan fallback.
 */
final class PayloadCache
{
    /** @var array<int, DataminingRun|null> */
    private static array $runs = [];

    /** @var array<int, array<string, mixed>|null> */
    private static array $canonical = [];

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

    /**
     * @return array<string, mixed>|null
     */
    public static function canonical(?DataminingRun $run): ?array
    {
        if (! $run instanceof DataminingRun) {
            return null;
        }

        $key = $run->getKey();

        if ($key !== null && array_key_exists($key, self::$canonical)) {
            return self::$canonical[$key];
        }

        $payload = $run->payload;
        $canonical = is_array($payload) ? PayloadParser::parse($payload, $run->type) : null;

        if ($key !== null) {
            self::$canonical[$key] = $canonical;
        }

        return $canonical;
    }

    /**
     * @return array<string, mixed>
     */
    public static function payload(?int $runId): array
    {
        return self::canonical(self::run($runId)) ?? [];
    }

    public static function flush(): void
    {
        self::$runs = [];
        self::$canonical = [];
        self::$flushRegistered = false;
    }

    private static function registerFlush(): void
    {
        if (self::$flushRegistered) {
            return;
        }

        self::$flushRegistered = true;

        app()->terminating(function (): void {
            DataminingPayload::flush();
        });
    }
}
