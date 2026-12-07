<?php

namespace App\Support\Datamining\Summary;

/**
 * Proyektor ringkasan bisnis untuk run association.
 */
final class AssociationSummary
{
    /**
     * @param  array<string, mixed>  $summary
     * @param  array<string, mixed>  $tables
     */
    public static function build(array $summary, array $tables): array
    {
        $rules = TableValues::rows($tables, 'rules');
        $top = TableValues::topBy($rules, 'lift');
        $totalTransactions = TableValues::intOrNull($summary['total_transactions'] ?? null);
        $totalRules = TableValues::intOrNull($summary['total_rules'] ?? null);
        $lift = $top === null ? null : TableValues::floatOrNull($top['lift'] ?? null);
        $confidence = $top === null ? null : TableValues::floatOrNull($top['confidence'] ?? null);
        $support = $top === null ? null : TableValues::floatOrNull($top['support'] ?? null);

        $metrics = [];

        if ($totalTransactions !== null) {
            $metrics[] = SummaryShape::metric('Jumlah Transaksi', SummaryShape::num($totalTransactions), 'Transaksi yang dianalisis.');
        }

        if ($totalRules !== null) {
            $metrics[] = SummaryShape::metric('Pasangan Ditemukan', SummaryShape::num($totalRules), 'Kombinasi menu yang sering dibeli bersama.');
        }

        if ($top !== null) {
            $metrics[] = SummaryShape::metric(
                'Pasangan Terkuat',
                ($top['menu_pertama'] ?? '-').' + '.($top['menu_kedua'] ?? '-'),
                'Kombinasi dengan keterkaitan tertinggi.',
            );
        }

        if ($confidence !== null) {
            $metrics[] = SummaryShape::metric(
                'Peluang Gabungan',
                SummaryShape::pct($confidence),
                'Peluang menu kedua ikut dibeli.',
            );
        }

        $meaning = array_values(array_filter([
            $top !== null && $confidence !== null
                ? sprintf(
                    'Jika pelanggan membeli "%s", sekitar %s juga membeli "%s".',
                    $top['menu_pertama'] ?? '-',
                    SummaryShape::pct($confidence),
                    $top['menu_kedua'] ?? '-',
                )
                : ($top !== null
                    ? 'Pasangan "'.($top['menu_pertama'] ?? '-').'" dan "'.($top['menu_kedua'] ?? '-')
                        .'" adalah kombinasi terkuat yang ditemukan.'
                    : 'Belum ada pasangan menu yang memenuhi ambang minimum.'),
            $support !== null
                ? 'Kombinasi ini muncul di sekitar '.SummaryShape::pct($support).' dari seluruh transaksi.'
                : null,
            'Gunakan pola ini untuk menawarkan paket atau menempatkan menu berdekatan.',
        ]));

        return SummaryShape::make(
            'Kombinasi Menu yang Sering Dibeli',
            $top !== null
                ? 'Tawarkan "'.($top['menu_pertama'] ?? '-').'" dan "'.($top['menu_kedua'] ?? '-').'" sebagai paket.'
                : 'Belum ada kombinasi menu yang cukup kuat.',
            $metrics,
            $meaning,
            AssociationSummarySupport::confidenceFromLift($lift),
            ['Asosiasi menunjukkan kebersamaan, bukan sebab-akibat.', 'Pasangan di bawah ambang minimum tidak ditampilkan.'],
            AssociationSummarySupport::details($rules),
        );
    }
}
