<?php

namespace Tests\Feature\Concurrency;

use App\Services\StockReconciliationService;
use App\Support\CodeGenerator;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDOException;
use RuntimeException;
use Tests\TestCase;

/**
 * Format and gap-behavior tests for the reusable P2-05 code generator plus the
 * P2-10 service wiring for adjustment codes.
 *
 * The generator is exercised directly here; model/service wiring is verified
 * by the P2-10 cases at the end and by the race harness. Codes are inserted raw
 * so the test controls the exact suffixes and cannot accidentally rely on a
 * model hook that still uses the old logic.
 */
class CodeFormatTest extends TestCase
{
    use RefreshDatabase;

    private DateTimeImmutable $at;

    protected function setUp(): void
    {
        parent::setUp();

        $this->at = new DateTimeImmutable('2026-12-07 09:30:00', new DateTimeZone('UTC'));
    }

    public function test_order_code_uses_ord_ddmmyy_nnnn_format(): void
    {
        $code = CodeGenerator::order($this->at);

        $this->assertSame('ORD-071226-0001', $code);
        $this->assertMatchesRegularExpression('/^ORD-\d{6}-\d{4}$/', $code);
    }

    public function test_batch_code_uses_bat_ddmmyy_nnn_format(): void
    {
        $code = CodeGenerator::batch($this->at);

        $this->assertSame('BAT-071226-001', $code);
        $this->assertMatchesRegularExpression('/^BAT-\d{6}-\d{3}$/', $code);
    }

    public function test_adjustment_code_keeps_existing_adj_ddmmyy_n_format(): void
    {
        $code = CodeGenerator::adjustment($this->at);

        $this->assertSame('ADJ-071226-1', $code);
        $this->assertMatchesRegularExpression('/^ADJ-\d{6}-\d+$/', $code);
    }

    public function test_order_generator_uses_highest_suffix_not_row_count(): void
    {
        $this->insertOrder('ORD-071226-0001');
        $this->insertOrder('ORD-071226-0007');

        $this->assertSame(2, DB::table('orders')->count());
        $this->assertSame('ORD-071226-0008', CodeGenerator::order($this->at));
    }

    public function test_batch_generator_uses_highest_suffix_including_soft_deleted_rows(): void
    {
        $this->insertBatch('BAT-071226-001');
        $this->insertBatch('BAT-071226-007', deletedAt: $this->at);

        $this->assertSame(2, DB::table('ingredient_batches')->count());
        $this->assertSame('BAT-071226-008', CodeGenerator::batch($this->at));
    }

    public function test_adjustment_generator_uses_highest_suffix_not_count(): void
    {
        $this->insertAdjustment('ADJ-071226-1');
        $this->insertAdjustment('ADJ-071226-7');

        // COUNT(*) + 1 would return 3 here; MAX(SUBSTR(...)) must return 8.
        $this->assertSame(2, DB::table('stock_adjustments')->count());
        $this->assertSame('ADJ-071226-8', CodeGenerator::adjustment($this->at));
    }

    public function test_service_adjustment_generator_uses_highest_suffix_not_count(): void
    {
        $prefix = 'ADJ-'.now()->format('dmy').'-';

        $this->insertAdjustment($prefix.'1');
        $this->insertAdjustment($prefix.'7');

        // COUNT(*) + 1 would return 3 here; the wired service must return 8.
        $this->assertSame(2, DB::table('stock_adjustments')->count());
        $this->assertSame($prefix.'8', StockReconciliationService::generateAdjustmentCode());
    }

    public function test_generators_ignore_rows_from_another_date(): void
    {
        $this->insertOrder('ORD-061226-0099');
        $this->insertBatch('BAT-061226-099');
        $this->insertAdjustment('ADJ-061226-99');

        $this->assertSame('ORD-071226-0001', CodeGenerator::order($this->at));
        $this->assertSame('BAT-071226-001', CodeGenerator::batch($this->at));
        $this->assertSame('ADJ-071226-1', CodeGenerator::adjustment($this->at));
    }

    public function test_create_persists_the_generated_code(): void
    {
        $observedCode = null;

        $result = CodeGenerator::create(
            CodeGenerator::ORDER,
            function (string $code) use (&$observedCode): string {
                $observedCode = $code;
                $this->insertOrder($code);

                return $code;
            },
            $this->at,
        );

        $this->assertSame('ORD-071226-0001', $observedCode);
        $this->assertSame('ORD-071226-0001', $result);
        $this->assertDatabaseHas('orders', ['order_code' => 'ORD-071226-0001']);
    }

    public function test_create_rolls_back_the_persisted_row_when_callback_fails(): void
    {
        try {
            CodeGenerator::create(
                CodeGenerator::ORDER,
                function (string $code): never {
                    $this->insertOrder($code);

                    throw new RuntimeException('persist failed');
                },
                $this->at,
            );

            $this->fail('Callback failure should abort the generator transaction.');
        } catch (RuntimeException $e) {
            $this->assertSame('persist failed', $e->getMessage());
        }

        $this->assertDatabaseMissing('orders', ['order_code' => 'ORD-071226-0001']);
        $this->assertSame('ORD-071226-0001', CodeGenerator::order($this->at));
    }

    public function test_create_retries_when_the_persist_callback_hits_a_code_collision(): void
    {
        $attempts = 0;

        $result = CodeGenerator::create(
            CodeGenerator::ORDER,
            function (string $code, int $attempt) use (&$attempts): string {
                $attempts = $attempt;

                if ($attempt === 1) {
                    throw $this->uniqueViolation('orders_order_code_unique', ['order_code']);
                }

                $this->insertOrder($code);

                return $code;
            },
            $this->at,
        );

        $this->assertSame('ORD-071226-0001', $result);
        $this->assertSame(2, $attempts);
        $this->assertDatabaseHas('orders', ['order_code' => 'ORD-071226-0001']);
    }

    public function test_retry_on_collision_recovers_from_a_code_unique_violation(): void
    {
        $attempts = 0;

        $result = CodeGenerator::retryOnCollision(
            CodeGenerator::ORDER,
            function (int $attempt) use (&$attempts): string {
                $attempts = $attempt;

                if ($attempt === 1) {
                    throw $this->uniqueViolation('orders_order_code_unique', ['order_code']);
                }

                return 'recovered';
            },
        );

        $this->assertSame('recovered', $result);
        $this->assertSame(2, $attempts);
    }

    public function test_retry_on_collision_rethrows_unrelated_unique_violations(): void
    {
        $attempts = 0;

        try {
            CodeGenerator::retryOnCollision(
                CodeGenerator::ORDER,
                function () use (&$attempts): never {
                    $attempts++;

                    throw $this->uniqueViolation('users_email_unique', ['email']);
                },
            );

            $this->fail('Unrelated unique violations must not be retried.');
        } catch (UniqueConstraintViolationException $e) {
            $this->assertSame('users_email_unique', $e->index);
        }

        $this->assertSame(1, $attempts);
    }

    public function test_retry_on_collision_gives_up_after_the_cap(): void
    {
        $attempts = 0;

        try {
            CodeGenerator::retryOnCollision(
                CodeGenerator::ORDER,
                function () use (&$attempts): never {
                    $attempts++;

                    throw $this->uniqueViolation('orders_order_code_unique', ['order_code']);
                },
                3,
            );

            $this->fail('The retry helper should stop after the configured cap.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('3 percobaan', $e->getMessage());
            $this->assertInstanceOf(UniqueConstraintViolationException::class, $e->getPrevious());
        }

        $this->assertSame(3, $attempts);
    }

    public function test_generator_does_not_add_a_code_sequences_table(): void
    {
        $this->assertFalse(Schema::hasTable('code_sequences'));

        CodeGenerator::order($this->at);
        CodeGenerator::batch($this->at);
        CodeGenerator::adjustment($this->at);

        $this->assertFalse(Schema::hasTable('code_sequences'));
    }

    private function insertOrder(string $code): void
    {
        DB::table('orders')->insert([
            'order_code' => $code,
            'status' => 'pending',
            'order_type' => 'cashier',
            'receipt_token' => (string) Str::uuid(),
            'total_amount' => 10_000,
            'created_at' => $this->at,
            'updated_at' => $this->at,
        ]);
    }

    private function insertBatch(string $code, ?DateTimeInterface $deletedAt = null): void
    {
        DB::table('ingredient_batches')->insert([
            'ingredient_id' => $this->ingredientId(),
            'quantity' => 1,
            'batch_code' => $code,
            'total_cost' => 1_000,
            'payment_status' => 'unpaid',
            'created_at' => $this->at,
            'updated_at' => $this->at,
            'deleted_at' => $deletedAt,
        ]);
    }

    private function insertAdjustment(string $code): void
    {
        DB::table('stock_adjustments')->insert([
            'code' => $code,
            'ingredient_id' => $this->ingredientId(),
            'adjustment_type' => 'decrease',
            'quantity' => -1,
            'quantity_before' => 0,
            'quantity_after' => 0,
            'adjusted_at' => $this->at,
            'created_at' => $this->at,
            'updated_at' => $this->at,
        ]);
    }

    private function ingredientId(): int
    {
        return (int) DB::table('ingredients')->insertGetId([
            'name' => 'Code Format Ingredient',
            'unit' => 'gram',
            'batch_mode' => 'fefo',
            'created_at' => $this->at,
            'updated_at' => $this->at,
        ]);
    }

    /**
     * @param  list<string>  $columns
     */
    private function uniqueViolation(string $index, array $columns): UniqueConstraintViolationException
    {
        $previous = new PDOException("UNIQUE constraint failed: {$index}");

        return (new UniqueConstraintViolationException(
            'sqlite',
            'insert into "example" ("value") values (?)',
            ['value'],
            $previous,
        ))->setIndex($index)->setColumns($columns);
    }
}
