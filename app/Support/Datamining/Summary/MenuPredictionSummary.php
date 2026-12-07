<?php

namespace App\Support\Datamining\Summary;

/**
 * Proyektor ringkasan bisnis untuk run prediction menu.
 */
final class MenuPredictionSummary
{
    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $tables
     */
    public static function build(array $summary, array $tables): array
    {
        $predictions = TableValues::rows($tables, 'predictions');
        $horizon = TableValues::intOrNull($summary['horizon_days'] ?? null);
        $totalMenu = TableValues::intOrNull($summary['total_menu'] ?? null);
        $primaryField = ForecastSummarySupport::primaryField($predictions, $horizon);
        $totalPrimary = $primaryField === null ? null : TableValues::sumField($predictions, $primaryField);
        $top = $primaryField === null ? null : TableValues::topBy($predictions, $primaryField);
        $avgMape = TableValues::averageField($predictions, 'mape');
        [$weekday, $weekend] = ForecastSummarySupport::weekdayWeekend(TableValues::rows($tables, 'feature_importance'));

        $metrics = [];

        if (TableValues::hasField($predictions, 'forecast_7d')) {
            $metrics[] = SummaryShape::metric(
                'Perkiraan 7 Hari',
                SummaryShape::num(TableValues::sumField($predictions, 'forecast_7d') ?? 0).' unit',
                'Total porsi/unit yang diperkirakan terjual.',
            );
        }

        if (TableValues::hasField($predictions, 'forecast_30d')) {
            $metrics[] = SummaryShape::metric(
                'Perkiraan 30 Hari',
                SummaryShape::num(TableValues::sumField($predictions, 'forecast_30d') ?? 0).' unit',
                'Perkiraan jika pola penjualan saat ini berlanjut.',
            );
        }

        if (! TableValues::hasField($predictions, 'forecast_7d') && $primaryField !== null) {
            $metrics[] = SummaryShape::metric(
                ForecastSummarySupport::metricLabel($horizon, $primaryField),
                SummaryShape::num($totalPrimary ?? 0).' unit',
                'Total porsi/unit yang diperkirakan terjual.',
            );
        }

        if ($totalMenu !== null) {
            $metrics[] = SummaryShape::metric('Menu Diprediksi', SummaryShape::num($totalMenu), 'Menu yang punya cukup data historis.');
        }

        if ($top !== null) {
            $metrics[] = SummaryShape::metric(
                'Menu Teratas',
                (string) ($top['nama_menu'] ?? '-'),
                'Perkiraan penjualan tertinggi.',
            );
        }

        $meaning = array_values(array_filter([
            $totalMenu !== null && $primaryField !== null
                ? ForecastSummarySupport::sentence('penjualan', $totalPrimary, $horizon)
                : null,
            $top !== null && $primaryField !== null
                ? 'Menu "'.($top['nama_menu'] ?? '-').'" diperkirakan paling banyak terjual, sekitar '
                    .SummaryShape::num($top[$primaryField] ?? 0).' unit.'
                : null,
            ForecastSummarySupport::weekdayWeekendSentence($weekday, $weekend),
        ]));

        return SummaryShape::make(
            'Prakiraan Penjualan Menu',
            $top !== null
                ? 'Fokus ke menu "'.($top['nama_menu'] ?? '-').'" dan siapkan stok bahannya.'
                : 'Belum ada menu yang bisa diprakirakan.',
            $metrics,
            $meaning,
            ForecastSummarySupport::confidenceFromError($avgMape),
            array_values(array_filter([
                'Angka adalah perkiraan dari pola historis, bukan jaminan penjualan.',
                'Hari libur, promo, atau cuaca dapat mengubah hasil.',
            ])),
            ForecastSummarySupport::details(
                $predictions,
                $primaryField,
                'nama_menu',
                'unit',
                'Prakiraan menu teratas',
            ),
        );
    }
}
