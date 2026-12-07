<?php

namespace Tests\Feature\Datamining;

use App\Support\Datamining\ChartSpecValidator;
use InvalidArgumentException;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\TestCase;

class ChartSpecValidatorTest extends TestCase
{
    public function test_all_items_44_is_split_into_20_20_4(): void
    {
        $charts = DataminingPayloadFixtures::allItems44()['charts'];
        $charts = ChartSpecValidator::validate($charts);
        $split = ChartSpecValidator::splitAllItems($charts);

        $this->assertArrayNotHasKey('all_items', $split);
        $this->assertSame(['all_items_1', 'all_items_2', 'all_items_3'], array_keys($split));
        $this->assertSame([20, 20, 4], array_map(
            static fn (array $chart): int => count($chart['datasets']),
            array_values($split),
        ));
        $this->assertSame(['2026-11-01', '2026-11-02', '2026-11-03'], $split['all_items_1']['labels']);
    }

    public function test_all_items_at_or_below_cap_is_not_split(): void
    {
        $chart = DataminingPayloadFixtures::chart(
            'line',
            ['2026-11-01'],
            array_fill(0, 20, ['label' => 'Bahan', 'data' => [1]]),
        );

        $charts = ChartSpecValidator::validate(['all_items' => $chart]);

        $this->assertSame($charts, ChartSpecValidator::splitAllItems($charts));
    }

    public function test_non_all_items_chart_rejects_more_than_20_series(): void
    {
        $chart = DataminingPayloadFixtures::chart(
            'bar',
            ['A'],
            array_fill(0, 21, ['label' => 'S', 'data' => [1]]),
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('20 series');

        ChartSpecValidator::validate(['raw' => $chart]);
    }

    public function test_dataset_data_must_match_label_length(): void
    {
        $chart = DataminingPayloadFixtures::chart(
            'bar',
            ['A', 'B'],
            [['label' => 'S', 'data' => [1]]],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('sepanjang labels');

        ChartSpecValidator::validate(['raw' => $chart]);
    }

    public function test_split_collision_is_rejected(): void
    {
        $charts = DataminingPayloadFixtures::allItems44()['charts'];
        $charts['all_items_1'] = DataminingPayloadFixtures::chart(
            'line',
            ['2026-11-01'],
            [['label' => 'Bentrok', 'data' => [1]]],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('bertabrakan');

        ChartSpecValidator::splitAllItems($charts);
    }
}
