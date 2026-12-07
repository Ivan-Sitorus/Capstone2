<?php

namespace Tests\Feature\Datamining;

use App\Support\Datamining\Summary\AssociationSummarySupport;
use App\Support\Datamining\Summary\ClusterSummarySupport;
use App\Support\Datamining\Summary\ForecastSummarySupport;
use App\Support\Datamining\Summary\SummaryShape;
use App\Support\Datamining\Summary\TableValues;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\TestCase;

class SummaryProjectionComponentsTest extends TestCase
{
    public function test_table_values_are_defensive_and_bounded(): void
    {
        $tables = [
            'rows' => [
                ['nama' => 'A', 'value' => 2],
                ['nama' => 'B', 'value' => null],
                ['nama' => 'C', 'value' => 5],
                'bukan-baris',
            ],
        ];

        $rows = TableValues::rows($tables, 'rows');

        $this->assertCount(3, $rows);
        $this->assertSame(7.0, TableValues::sumField($rows, 'value'));
        $this->assertSame(3.5, TableValues::averageField($rows, 'value'));
        $this->assertSame('C', TableValues::topBy($rows, 'value')['nama']);
        $this->assertSame(['C', 'A'], array_column(TableValues::topByMany($rows, 'value', 2), 'nama'));
        $this->assertTrue(TableValues::hasField($rows, 'value'));
        $this->assertFalse(TableValues::hasField($rows, 'missing'));
        $this->assertSame(4, TableValues::intOrNull(4));
        $this->assertNull(TableValues::intOrNull('4'));
        $this->assertSame(1.5, TableValues::floatOrNull(1.5));
        $this->assertNull(TableValues::floatOrNull('1.5'));
    }

    public function test_forecast_support_selects_fields_and_builds_details(): void
    {
        $predictions = DataminingPayloadFixtures::menuPrediction()['tables']['predictions'];

        $this->assertSame('forecast_7d', ForecastSummarySupport::primaryField($predictions, 7));
        $this->assertSame('forecast_30d', ForecastSummarySupport::primaryField($predictions, 30));
        $this->assertSame('total_forecast', ForecastSummarySupport::primaryField($predictions, null));
        $this->assertSame('Perkiraan 7 Hari', ForecastSummarySupport::metricLabel(7, 'forecast_7d'));
        $this->assertStringContainsString('7 hari ke depan', ForecastSummarySupport::sentence('penjualan', 10.0, 7));
        $this->assertSame(
            ['Tinggi', 'Sedang', 'Rendah', '-'],
            [
                ForecastSummarySupport::confidenceFromError(10.0)['level'],
                ForecastSummarySupport::confidenceFromError(20.0)['level'],
                ForecastSummarySupport::confidenceFromError(40.0)['level'],
                ForecastSummarySupport::confidenceFromError(null)['level'],
            ],
        );

        $details = ForecastSummarySupport::details(
            $predictions,
            'forecast_7d',
            'nama_menu',
            'unit',
            'Prakiraan menu teratas',
        );

        $this->assertSame('Prakiraan menu teratas (7 hari)', $details[0]['title']);
        $this->assertCount(2, $details[0]['rows']);
        $this->assertSame('35 unit', $details[0]['rows'][0]['value']);
    }

    public function test_forecast_support_summarizes_weekday_weekend(): void
    {
        $rows = DataminingPayloadFixtures::menuPrediction()['tables']['feature_importance'];

        [$weekday, $weekend] = ForecastSummarySupport::weekdayWeekend($rows);

        $this->assertSame(2.0, $weekday);
        $this->assertSame(4.0, $weekend);
        $this->assertStringContainsString(
            'akhir pekan',
            (string) ForecastSummarySupport::weekdayWeekendSentence($weekday, $weekend),
        );
        $this->assertStringContainsString(
            'hari kerja',
            (string) ForecastSummarySupport::weekdayWeekendSentence(4.0, 2.0),
        );
        $this->assertNull(ForecastSummarySupport::weekdayWeekendSentence(null, null));
    }

    public function test_cluster_support_labels_members_and_details(): void
    {
        $payload = DataminingPayloadFixtures::menuClustering();
        $clusterSummary = $payload['tables']['cluster_summary'];
        $tableRows = $payload['tables']['table_rows'];

        $labels = ClusterSummarySupport::menuLabels($clusterSummary);

        $this->assertSame('Paling Laris', $labels[1]);
        $this->assertSame('Laris', $labels[0]);
        $this->assertSame(1, (int) ClusterSummarySupport::topCluster($clusterSummary)['Klaster']);
        $this->assertSame(['Kopi'], ClusterSummarySupport::members($tableRows, 1, 'Nama Item'));
        $this->assertSame('Tinggi', ClusterSummarySupport::confidenceFromSilhouette(0.61)['level']);
        $this->assertSame('Sedang', ClusterSummarySupport::confidenceFromSilhouette(0.3)['level']);
        $this->assertSame('Rendah', ClusterSummarySupport::confidenceFromSilhouette(0.1)['level']);
        $this->assertSame('-', ClusterSummarySupport::confidenceFromSilhouette(null)['level']);

        $details = ClusterSummarySupport::details($labels, $tableRows, 'Nama Item');

        $this->assertSame('Isi setiap kelompok', $details[0]['title']);
        $this->assertCount(2, $details[0]['rows']);
    }

    public function test_ingredient_cluster_labels_use_usage_field(): void
    {
        $payload = DataminingPayloadFixtures::ingredientClustering();
        $labels = ClusterSummarySupport::ingredientLabels($payload['tables']['rata_rata_table']);

        $this->assertSame('Pemakaian Tertinggi', $labels[1]);
        $this->assertSame('Pemakaian Tinggi', $labels[0]);
    }

    public function test_association_support_formats_rules(): void
    {
        $rules = DataminingPayloadFixtures::association()['tables']['rules'];

        $this->assertSame('Tinggi', AssociationSummarySupport::confidenceFromLift(1.8)['level']);
        $this->assertSame('Sedang', AssociationSummarySupport::confidenceFromLift(1.2)['level']);
        $this->assertSame('Rendah', AssociationSummarySupport::confidenceFromLift(0.5)['level']);
        $this->assertSame('-', AssociationSummarySupport::confidenceFromLift(null)['level']);

        $details = AssociationSummarySupport::details($rules);

        $this->assertSame('Pasangan menu teratas', $details[0]['title']);
        $this->assertSame('Kopi → Roti', $details[0]['rows'][0]['label']);
        $this->assertStringContainsString('40,00%', $details[0]['rows'][0]['value']);
        $this->assertStringContainsString('1,80', $details[0]['rows'][0]['value']);
    }

    public function test_summary_shape_builds_empty_and_unsupported_states(): void
    {
        $empty = SummaryShape::empty();
        $unsupported = SummaryShape::unsupported();

        $this->assertSame('Ringkasan Bisnis', $empty['title']);
        $this->assertStringContainsString('Belum ada', $empty['headline']);
        $this->assertStringContainsString('tidak didukung', $unsupported['headline']);
        $this->assertSame([], $empty['metrics']);
        $this->assertSame([], $unsupported['details']);
        $this->assertSame('1.500', SummaryShape::num(1500));
        $this->assertSame('40,00%', SummaryShape::pct(0.4));
    }
}
