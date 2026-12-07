<?php

namespace Tests\Feature\Datamining;

use App\Support\Datamining\JsonSafety;
use App\Support\Datamining\MapName;
use App\Support\Datamining\SummaryValidator;
use App\Support\Datamining\TablesValidator;
use InvalidArgumentException;
use stdClass;
use Tests\Feature\Datamining\Fixtures\DataminingPayloadFixtures;
use Tests\TestCase;

class PayloadValidationComponentsTest extends TestCase
{
    public function test_json_safety_rejects_closure(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('JSON-safe');

        JsonSafety::assertSafe(['handler' => static fn (): int => 1], 'payload');
    }

    public function test_json_safety_rejects_object(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('JSON-safe');

        JsonSafety::assertSafe(['object' => new stdClass], 'payload');
    }

    public function test_json_safety_rejects_forbidden_key_and_base64(): void
    {
        try {
            JsonSafety::assertSafe(['chart_path' => '/tmp/a.png'], 'payload');
            $this->fail('Expected forbidden key rejection.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('tidak diizinkan', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('base64');

        JsonSafety::assertSafe(['label' => 'iVBORw0KGgoAAAANSUhEUg=='], 'payload');
    }

    public function test_summary_validator_enforces_run_type_matrix(): void
    {
        $association = DataminingPayloadFixtures::association()['summary'];
        SummaryValidator::validate($association, 'association');

        $association['best_k'] = 2;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('best_k');

        SummaryValidator::validate($association, 'association');
    }

    public function test_summary_validator_requires_horizon_for_prediction(): void
    {
        $summary = DataminingPayloadFixtures::menuPrediction()['summary'];
        unset($summary['horizon_days']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('horizon_days');

        SummaryValidator::validate($summary, 'prediction');
    }

    public function test_summary_validator_rejects_unknown_type(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('tidak dikenal');

        SummaryValidator::validate(DataminingPayloadFixtures::association()['summary'], 'drop-table');
    }

    public function test_summary_validator_orders_canonical_keys(): void
    {
        $summary = array_reverse(DataminingPayloadFixtures::association()['summary'], true);

        $this->assertSame(
            ['total_menu', 'total_ingredients', 'best_k', 'silhouette_score', 'total_rules', 'total_transactions', 'horizon_days'],
            array_keys(SummaryValidator::ordered($summary)),
        );
    }

    public function test_tables_validator_bounds_rows_and_requires_scalars(): void
    {
        TablesValidator::validate(['bulk' => array_fill(0, 500, ['value' => 1])]);

        try {
            TablesValidator::validate(['bulk' => array_fill(0, 501, ['value' => 1])]);
            $this->fail('Expected row cap rejection.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('500', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('skalar');

        TablesValidator::validate(['rows' => [['value' => ['nested' => true]]]]);
    }

    public function test_map_name_requires_snake_case(): void
    {
        MapName::assert('table_rows', 'tables');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('snake_case');

        MapName::assert('Bad-Name', 'tables');
    }
}
