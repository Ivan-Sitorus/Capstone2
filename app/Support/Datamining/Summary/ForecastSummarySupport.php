<?php

namespace App\Support\Datamining\Summary;

/**
 * Helper proyeksi ringkasan untuk tipe prediction: memilih field forecast,
 * menghitung pemakaian hari kerja/akhir pekan, keyakinan dari MAPE, dan detail
 * prakiraan.
 */
final class ForecastSummarySupport
{
    /**
     * @param  array<int, array<string, mixed>>  $predictions
     */
    public static function primaryField(array $predictions, ?int $horizon): ?string
    {
        $candidates = match ($horizon) {
            7 => ['forecast_7d', 'total_forecast'],
            30 => ['forecast_30d', 'total_forecast'],
            default => ['total_forecast', 'forecast_7d', 'forecast_30d'],
        };

        foreach ($candidates as $field) {
            if (TableValues::hasField($predictions, $field)) {
                return $field;
            }
        }

        return null;
    }

    public static function metricLabel(?int $horizon, string $field): string
    {
        return match ($field) {
            'forecast_7d' => 'Perkiraan 7 Hari',
            'forecast_30d' => 'Perkiraan 30 Hari',
            default => $horizon === null ? 'Perkiraan' : "Perkiraan {$horizon} Hari",
        };
    }

    public static function sentence(string $subject, ?float $total, ?int $horizon): string
    {
        $period = $horizon === null ? 'periode prakiraan' : "{$horizon} hari ke depan";

        return "Dalam {$period}, {$subject} diperkirakan sekitar ".SummaryShape::num($total ?? 0).' unit.';
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{0: ?float, 1: ?float}
     */
    public static function weekdayWeekend(array $rows): array
    {
        if ($rows === []
            || (! TableValues::hasField($rows, 'Weekday') && ! TableValues::hasField($rows, 'Weekend'))) {
            return [null, null];
        }

        return [
            TableValues::averageField($rows, 'Weekday'),
            TableValues::averageField($rows, 'Weekend'),
        ];
    }

    public static function weekdayWeekendSentence(?float $weekday, ?float $weekend): ?string
    {
        if ($weekday === null && $weekend === null) {
            return null;
        }

        $weekday ??= 0.0;
        $weekend ??= 0.0;

        if ($weekday <= 0 && $weekend <= 0) {
            return null;
        }

        if ($weekend > $weekday * 1.1) {
            return 'Penjualan cenderung lebih tinggi pada akhir pekan; tambah kesiapan stok Sabtu–Minggu.';
        }

        if ($weekday > $weekend * 1.1) {
            return 'Penjualan cenderung lebih tinggi pada hari kerja; fokuskan kesiapan Senin–Jumat.';
        }

        return 'Pola hari kerja dan akhir pekan relatif seimbang.';
    }

    public static function confidenceFromError(?float $mape): array
    {
        if ($mape === null) {
            return self::confidenceUnavailable();
        }

        if ($mape <= 15) {
            return ['level' => 'Tinggi', 'note' => 'Pola historis cukup stabil; perkiraan layak dijadikan acuan utama.'];
        }

        if ($mape <= 30) {
            return ['level' => 'Sedang', 'note' => 'Perkiraan cukup membantu, tetapi tetap bandingkan dengan kondisi lapangan.'];
        }

        return ['level' => 'Rendah', 'note' => 'Pola penjualan berfluktuasi; gunakan angka sebagai gambaran kasar.'];
    }

    /**
     * @param  array<int, array<string, mixed>>  $predictions
     * @return array<int, array<string, mixed>>
     */
    public static function details(
        array $predictions,
        ?string $field,
        string $nameKey,
        string $unit,
        string $title,
    ): array {
        if ($field === null) {
            return [];
        }

        $rows = TableValues::topByMany($predictions, $field, 5);

        if ($rows === []) {
            return [];
        }

        $title = match ($field) {
            'forecast_7d' => $title.' (7 hari)',
            'forecast_30d' => $title.' (30 hari)',
            default => $title,
        };

        return [[
            'title' => $title,
            'rows' => array_map(fn (array $row): array => [
                'label' => (string) ($row[$nameKey] ?? '-'),
                'value' => SummaryShape::num($row[$field] ?? 0).' '.($row['satuan'] ?? $unit),
            ], $rows),
        ]];
    }

    public static function confidenceUnavailable(): array
    {
        return ['level' => '-', 'note' => 'Tingkat keyakinan tidak tersedia pada payload ini.'];
    }
}
