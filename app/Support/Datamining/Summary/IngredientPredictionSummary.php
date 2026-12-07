<?php

namespace App\Support\Datamining\Summary;

/**
 * Proyektor ringkasan bisnis untuk run prediction bahan baku.
 */
final class IngredientPredictionSummary
{
    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $tables
     */
    public static function build(array $summary, array $tables): array
    {
        $predictions = TableValues::rows($tables, 'predictions');
        $horizon = TableValues::intOrNull($summary['horizon_days'] ?? null);
        $totalIngredients = TableValues::intOrNull($summary['total_ingredients'] ?? null);
        $primaryField = ForecastSummarySupport::primaryField($predictions, $horizon);
        $totalPrimary = $primaryField === null ? null : TableValues::sumField($predictions, $primaryField);
        $top = $primaryField === null ? null : TableValues::topBy($predictions, $primaryField);
        $avgMape = TableValues::averageField($predictions, 'mape');
        [$weekday, $weekend] = ForecastSummarySupport::weekdayWeekend(TableValues::rows($tables, 'feature_importance'));

        $metrics = [];

        if (TableValues::hasField($predictions, 'forecast_7d')) {
            $metrics[] = SummaryShape::metric(
                'Perkiraan Pemakaian 7 Hari',
                SummaryShape::num(TableValues::sumField($predictions, 'forecast_7d') ?? 0).' unit',
                'Total kebutuhan bahan baku.',
            );
        }

        if (TableValues::hasField($predictions, 'forecast_30d')) {
            $metrics[] = SummaryShape::metric(
                'Perkiraan Pemakaian 30 Hari',
                SummaryShape::num(TableValues::sumField($predictions, 'forecast_30d') ?? 0).' unit',
                'Untuk perencanaan belanja bulanan.',
            );
        }

        if (! TableValues::hasField($predictions, 'forecast_7d') && $primaryField !== null) {
            $metrics[] = SummaryShape::metric(
                ForecastSummarySupport::metricLabel($horizon, $primaryField),
                SummaryShape::num($totalPrimary ?? 0).' unit',
                'Total kebutuhan bahan baku.',
            );
        }

        if ($totalIngredients !== null) {
            $metrics[] = SummaryShape::metric('Bahan Diprediksi', SummaryShape::num($totalIngredients), 'Bahan dengan cukup data pemakaian.');
        }

        if ($top !== null) {
            $metrics[] = SummaryShape::metric(
                'Paling Dibutuhkan',
                (string) ($top['nama_bahan_baku'] ?? '-'),
                'Pemakaian tertinggi pada periode prakiraan.',
            );
        }

        $restock = $primaryField === null ? [] : TableValues::topByMany($predictions, $primaryField, 5);
        $restockText = collect($restock)
            ->map(fn (array $row): string => ($row['nama_bahan_baku'] ?? '-').' ('
                .SummaryShape::num($row[$primaryField] ?? 0).' '
                .($row['satuan'] ?? 'unit').')')
            ->implode(', ');

        $meaning = array_values(array_filter([
            $totalIngredients !== null && $primaryField !== null
                ? ForecastSummarySupport::sentence('kebutuhan bahan', $totalPrimary, $horizon)
                : null,
            $restockText !== '' ? "Siapkan bahan berikut lebih awal: {$restockText}." : null,
            ForecastSummarySupport::weekdayWeekendSentence($weekday, $weekend),
        ]));

        return SummaryShape::make(
            'Prakiraan Pemakaian Bahan Baku',
            'Gunakan angka ini untuk menyusun daftar belanja bahan mingguan.',
            $metrics,
            $meaning,
            ForecastSummarySupport::confidenceFromError($avgMape),
            ['Perkiraan memakai pola pemakaian historis; lonjakan pesanan mendadak tidak terhitung.'],
            ForecastSummarySupport::details(
                $predictions,
                $primaryField,
                'nama_bahan_baku',
                'unit',
                'Prakiraan bahan teratas',
            ),
        );
    }
}
