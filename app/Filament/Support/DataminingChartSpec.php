<?php

namespace App\Filament\Support;

use App\Models\DataminingRun;
use App\Support\DataminingPayload;
use Filament\Widgets\BarChartWidget;
use Filament\Widgets\BubbleChartWidget;
use Filament\Widgets\DoughnutChartWidget;
use Filament\Widgets\LineChartWidget;
use Filament\Widgets\PieChartWidget;
use Filament\Widgets\PolarAreaChartWidget;
use Filament\Widgets\RadarChartWidget;
use Filament\Widgets\ScatterChartWidget;
use JsonException;

/**
 * Pembaca chart spec kanonis payload data mining v2.
 *
 * Helper ini hanya membaca `DataminingPayload::charts()`; tidak ada fallback
 * ke key top-level v1. Chart spec berisi data JSON-safe (type/labels/datasets/
 * options); callback RawJs untuk format angka dibangun di widget renderer.
 */
final class DataminingChartSpec
{
    public const ASSOCIATION_RULES = 'frequent_items';

    public const CLUSTER_SIZES = 'cluster_sizes';

    public const ELBOW = 'elbow';

    public const FEATURE_IMPORTANCE = 'feature_importance';

    public const FORECAST_TEST = 'forecast_test';

    public const FORECAST_ALL = 'forecast_all';

    public const FORECAST_INGREDIENTS = 'forecast_ingredients';

    public const SILHOUETTE_CURVE = 'silhouette_curve';

    public const ALL_ITEMS = 'all_items';

    /**
     * Tipe chart spec v2 ke widget Filament yang merender tipe tersebut.
     *
     * @var array<string, class-string>
     */
    private const WIDGETS = [
        'line' => LineChartWidget::class,
        'bar' => BarChartWidget::class,
        'area' => LineChartWidget::class,
        'pie' => PieChartWidget::class,
        'doughnut' => DoughnutChartWidget::class,
        'radar' => RadarChartWidget::class,
        'polarArea' => PolarAreaChartWidget::class,
        'scatter' => ScatterChartWidget::class,
        'bubble' => BubbleChartWidget::class,
    ];

    /** @var list<string> */
    private const NON_CARTESIAN_TYPES = ['pie', 'doughnut', 'polarArea', 'radar'];

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function charts(?DataminingRun $run): array
    {
        return DataminingPayload::charts($run);
    }

    /**
     * Ambil chart spec pertama yang ada dari daftar nama kanonis.
     *
     * @param  array<string, mixed>  $charts
     * @return array<string, mixed>|null
     */
    public static function find(array $charts, string ...$names): ?array
    {
        foreach ($names as $name) {
            $spec = $charts[$name] ?? null;

            if (is_array($spec) && $spec !== []) {
                return $spec;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function forRun(?DataminingRun $run, string ...$names): ?array
    {
        return self::find(self::charts($run), ...$names);
    }

    /**
     * Panel hasil split default `all_items_1..N` (atau chart `all_items` tunggal).
     *
     * @param  array<string, mixed>  $charts
     * @return array<string, array<string, mixed>>
     */
    public static function panels(array $charts, string $prefix): array
    {
        $panels = [];

        foreach ($charts as $name => $spec) {
            if (! is_string($name) || ! is_array($spec) || $spec === []) {
                continue;
            }

            if ($name !== $prefix && ! str_starts_with($name, $prefix.'_')) {
                continue;
            }

            $panels[$name] = $spec;
        }

        return $panels;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function runPanels(?DataminingRun $run, string $prefix): array
    {
        return self::panels(self::charts($run), $prefix);
    }

    /**
     * @param  array<string, mixed>|null  $spec
     */
    public static function type(?array $spec, string $default = 'line'): string
    {
        $type = $spec['type'] ?? null;

        if (is_string($type) && array_key_exists($type, self::WIDGETS)) {
            return $type;
        }

        return $default;
    }

    /**
     * Tipe Chart.js yang dirender; `area` adalah line dengan fill.
     *
     * @param  array<string, mixed>|null  $spec
     */
    public static function renderType(?array $spec, string $default = 'line'): string
    {
        $type = self::type($spec, $default);

        return $type === 'area' ? 'line' : $type;
    }

    /**
     * Widget Filament yang sesuai untuk tipe chart spec.
     *
     * @param  array<string, mixed>|null  $spec
     * @return class-string
     */
    public static function widgetClass(?array $spec, string $default = 'line'): string
    {
        return self::WIDGETS[self::type($spec, $default)];
    }

    /**
     * @param  array<string, mixed>|null  $spec
     * @return list<string|int|float>
     */
    public static function labels(?array $spec): array
    {
        $labels = $spec['labels'] ?? [];

        return is_array($labels) ? array_values($labels) : [];
    }

    /**
     * Dataset siap render Filament; hanya label/data dari spec kanonis.
     *
     * @param  array<string, mixed>|null  $spec
     * @return list<array<string, mixed>>
     */
    public static function datasets(?array $spec): array
    {
        if ($spec === null) {
            return [];
        }

        $type = self::type($spec);
        $datasets = [];

        foreach (array_values(is_array($spec['datasets'] ?? null) ? $spec['datasets'] : []) as $index => $dataset) {
            if (! is_array($dataset)) {
                continue;
            }

            $data = array_map(
                static fn (mixed $point): int|float|null => match (true) {
                    $point === null => null,
                    is_int($point) => $point,
                    is_float($point) => $point,
                    default => null,
                },
                is_array($dataset['data'] ?? null) ? array_values($dataset['data']) : [],
            );

            $prepared = [
                'label' => (string) ($dataset['label'] ?? ''),
                'data' => $data,
            ];

            if (in_array($type, self::NON_CARTESIAN_TYPES, true)) {
                $prepared['backgroundColor'] = ChartPalette::colors(max(1, count($data)));
                $prepared['borderWidth'] = 0;

                $datasets[] = $prepared;

                continue;
            }

            $color = ChartPalette::colors($index + 1)[$index];

            if ($type === 'bar') {
                $prepared['backgroundColor'] = $color;
                $prepared['borderRadius'] = 6;
                $prepared['borderWidth'] = 0;
            } else {
                $prepared['borderColor'] = $color;
                $prepared['backgroundColor'] = $color;
                $prepared['borderWidth'] = 2;
                $prepared['fill'] = $type === 'area';
            }

            $datasets[] = $prepared;
        }

        return $datasets;
    }

    /**
     * Bentuk `getData()` chart widget Filament.
     *
     * @param  array<string, mixed>|null  $spec
     * @return array{datasets: list<array<string, mixed>>, labels: list<string|int|float>}
     */
    public static function data(?array $spec): array
    {
        return [
            'datasets' => self::datasets($spec),
            'labels' => self::labels($spec),
        ];
    }

    /**
     * Options dari payload; tetap JSON-safe dan tanpa callback.
     *
     * @param  array<string, mixed>|null  $spec
     * @return array<string, mixed>
     */
    public static function options(?array $spec): array
    {
        $options = $spec['options'] ?? [];

        return is_array($options) ? $options : [];
    }

    /**
     * Options sebagai objek JSON agar aman disisipkan ke RawJs di renderer.
     *
     * @param  array<string, mixed>|null  $spec
     *
     * @throws JsonException
     */
    public static function optionsJson(?array $spec): string
    {
        return json_encode((object) self::options($spec), JSON_THROW_ON_ERROR);
    }
}
