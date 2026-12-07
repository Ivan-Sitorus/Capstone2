<?php

namespace App\Support\Datamining\Summary;

/**
 * Helper proyeksi ringkasan association: keyakinan dari lift dan detail
 * pasangan menu teratas.
 */
final class AssociationSummarySupport
{
    public static function confidenceFromLift(?float $lift): array
    {
        if ($lift === null) {
            return ForecastSummarySupport::confidenceUnavailable();
        }

        if ($lift >= 1.5) {
            return ['level' => 'Tinggi', 'note' => 'Keterkaitan antar menu kuat.'];
        }

        if ($lift >= 1.0) {
            return ['level' => 'Sedang', 'note' => 'Ada keterkaitan, tetapi tidak terlalu kuat.'];
        }

        return ['level' => 'Rendah', 'note' => 'Keterkaitan lemah; hati-hati menyimpulkan pola.'];
    }

    /**
     * @param  array<int, array<string, mixed>>  $rules
     * @return array<int, array<string, mixed>>
     */
    public static function details(array $rules): array
    {
        if ($rules === []) {
            return [];
        }

        return [[
            'title' => 'Pasangan menu teratas',
            'rows' => array_map(function (array $rule): array {
                $confidence = TableValues::floatOrNull($rule['confidence'] ?? null);
                $lift = TableValues::floatOrNull($rule['lift'] ?? null);

                return [
                    'label' => ($rule['menu_pertama'] ?? '-').' → '.($rule['menu_kedua'] ?? '-'),
                    'value' => implode(', ', array_filter([
                        $confidence === null ? null : 'peluang '.SummaryShape::pct($confidence),
                        $lift === null ? null : 'lift '.number_format($lift, 2, ',', '.'),
                    ])) ?: '-',
                ];
            }, array_slice($rules, 0, 5)),
        ]];
    }
}
