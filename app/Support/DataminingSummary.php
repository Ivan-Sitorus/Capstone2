<?php

namespace App\Support;

use App\Models\DataminingRun;
use App\Support\Datamining\Summary\SummaryProjector;
use App\Support\Datamining\Summary\SummaryShape;

/**
 * Ringkasan bisnis dari payload data mining v2.
 *
 * Kelas ini hanya membaca kontrak kanonis `summary` dan `tables`. Payload v1
 * (top-level `predictions`, `table_rows`, `cluster_summary`, dan seterusnya)
 * tidak dibaca dan tidak dijadikan fallback. Key summary yang null berarti
 * "tidak berlaku" dan harus dilewati, bukan dirender sebagai 0.
 */
final class DataminingSummary
{
    /** @var array<int, array> */
    private static array $cache = [];

    public static function for(?DataminingRun $run): array
    {
        if (! $run) {
            return SummaryShape::empty();
        }

        $key = $run->getKey();

        if ($key === null) {
            return self::build($run);
        }

        if (! array_key_exists($key, self::$cache)) {
            self::$cache[$key] = self::build($run);
        }

        return self::$cache[$key];
    }

    public static function flush(): void
    {
        self::$cache = [];
    }

    private static function build(DataminingRun $run): array
    {
        $payload = DataminingPayload::canonical($run);

        if ($payload === null) {
            return SummaryShape::unsupported();
        }

        ['summary' => $summary, 'tables' => $tables] = $payload;

        return SummaryProjector::project($run->type, $summary, $tables);
    }
}
