<?php

namespace Tests\Feature\Datamining;

use App\Services\Datamining\RunRecorder;
use App\Support\DataminingSelection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\TestCase;

class RunRecorderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
    }

    public function test_start_creates_running_run_with_parameters(): void
    {
        $run = (new RunRecorder)->start(
            'prediction',
            '2026-01-01',
            '2026-01-31',
            DataminingSelection::fromInput([1, 2], null, 7),
        );

        $this->assertSame('running', $run->status);
        $this->assertSame('prediction', $run->type);
        $this->assertSame('2026-01-01', $run->parameters['date_from']);
        $this->assertSame([1, 2], $run->parameters['menu_ids']);
        $this->assertSame(7, $run->parameters['horizon_days']);
    }

    public function test_adopt_cached_marks_run_completed_with_canonical_payload(): void
    {
        $recorder = new RunRecorder;
        $run = $recorder->start('prediction', null, null, DataminingSelection::none());
        $canonical = DataminingPayloadFixtures::menuPrediction();

        $completed = $recorder->adoptCached($run, $canonical);

        $this->assertSame('completed', $completed->status);
        $this->assertNull($completed->error);
        $this->assertEquals($canonical, $completed->payload);
    }

    public function test_complete_and_fail_update_status(): void
    {
        $recorder = new RunRecorder;
        $run = $recorder->start('association', null, null, DataminingSelection::none());

        $recorder->complete($run, DataminingPayloadFixtures::association());
        $this->assertSame('completed', $run->refresh()->status);

        $failed = $recorder->start('association', null, null, DataminingSelection::none());
        $recorder->fail($failed, str_repeat('x', 2500));

        $failed->refresh();

        $this->assertSame('failed', $failed->status);
        $this->assertSame(2000, mb_strlen((string) $failed->error));
    }

    public function test_cache_stores_payload(): void
    {
        $payload = DataminingPayloadFixtures::menuPrediction();

        (new RunRecorder)->cache('datamining:test', $payload);

        $this->assertEquals($payload, Cache::get('datamining:test'));
    }
}
