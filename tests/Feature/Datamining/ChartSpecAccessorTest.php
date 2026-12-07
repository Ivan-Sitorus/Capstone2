<?php

namespace Tests\Feature\Datamining;

use App\Models\DataminingRun;
use App\Support\Datamining\ChartSpecAccessor;
use App\Support\DataminingPayload;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\TestCase;

class ChartSpecAccessorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        DataminingPayload::flush();
    }

    protected function tearDown(): void
    {
        DataminingPayload::flush();

        parent::tearDown();
    }

    public function test_charts_reads_canonical_payload_only(): void
    {
        $run = $this->makeRun('prediction', DataminingPayloadFixtures::menuPrediction());

        $charts = ChartSpecAccessor::charts($run);

        $this->assertArrayHasKey('forecast_all', $charts);
        $this->assertSame('line', $charts['forecast_all']['type']);
    }

    public function test_find_and_for_run_choose_first_existing_spec(): void
    {
        $run = $this->makeRun('prediction', DataminingPayloadFixtures::menuPrediction());
        $charts = ChartSpecAccessor::charts($run);

        $this->assertSame($charts['forecast_all'], ChartSpecAccessor::find($charts, 'missing', 'forecast_all'));
        $this->assertSame($charts['forecast_all'], ChartSpecAccessor::forRun($run, 'missing', 'forecast_all'));
        $this->assertNull(ChartSpecAccessor::find($charts, 'missing'));
    }

    public function test_panels_match_prefixed_split_charts(): void
    {
        $run = $this->makeRun('prediction-bahan-baku', DataminingPayloadFixtures::allItems44());

        $panels = ChartSpecAccessor::runPanels($run, 'all_items');

        $this->assertSame(['all_items_1', 'all_items_2', 'all_items_3'], array_keys($panels));
        $this->assertSame([20, 20, 4], array_map(
            static fn (array $panel): int => count($panel['datasets']),
            array_values($panels),
        ));
    }

    public function test_legacy_payload_exposes_no_charts(): void
    {
        $run = $this->makeRun('prediction', DataminingPayloadFixtures::legacyV1());

        $this->assertSame([], ChartSpecAccessor::charts($run));
        $this->assertSame([], ChartSpecAccessor::runPanels($run, 'all_items'));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function makeRun(string $type, array $payload): DataminingRun
    {
        return new DataminingRun([
            'type' => $type,
            'status' => 'completed',
            'payload' => $payload,
        ]);
    }
}
