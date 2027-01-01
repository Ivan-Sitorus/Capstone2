<?php

namespace Tests\Feature\Admin;

use App\Models\Ingredient;
use App\Models\IngredientBatch;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PDOException;
use RuntimeException;
use Tests\TestCase;

class IngredientBatchCodeTest extends TestCase
{
    use RefreshDatabase;

    private const BATCH_CODE_PATTERN = '/^BAT-\d{6}-\d{3}$/';

    private function prefix(): string
    {
        return 'BAT-'.now()->format('dmy').'-';
    }

    private function ingredient(): Ingredient
    {
        return Ingredient::create([
            'name' => 'Bahan Kode Batch '.uniqid(),
            'unit' => 'gram', 'batch_mode' => 'fefo',
            'low_stock_threshold' => 10,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function batchAttributes(array $overrides = []): array
    {
        return array_merge([
            'ingredient_id' => $this->ingredient()->id,
            'quantity' => 10,
            'expiry_date' => now()->addDays(10)->toDateString(),
            'received_at' => now()->subDay(),
            'payment_status' => 'paid',
            'total_cost' => 1000,
        ], $overrides);
    }

    private function uniqueViolation(string $index, array $columns): UniqueConstraintViolationException
    {
        $previous = new PDOException("duplicate key value violates unique constraint \"{$index}\"");

        return (new UniqueConstraintViolationException(
            'pgsql',
            'insert into "ingredient_batches" ("batch_code") values (?)',
            ['BAT-000000-001'],
            $previous,
        ))->setIndex($index)->setColumns($columns);
    }

    public function test_first_batch_code_uses_canonical_bat_format(): void
    {
        $batch = IngredientBatch::create($this->batchAttributes());

        $this->assertSame($this->prefix().'001', $batch->batch_code);
        $this->assertMatchesRegularExpression(self::BATCH_CODE_PATTERN, $batch->batch_code);
    }

    public function test_sequential_batches_receive_padded_distinct_codes(): void
    {
        $prefix = $this->prefix();
        $codes = [];

        for ($i = 0; $i < 5; $i++) {
            $codes[] = IngredientBatch::create($this->batchAttributes())->batch_code;
        }

        $expected = array_map(
            fn (int $n): string => $prefix.str_pad((string) $n, 3, '0', STR_PAD_LEFT),
            range(1, 5),
        );

        $this->assertSame($expected, $codes);
        $this->assertCount(5, array_unique($codes), 'Setiap kode batch harus unik.');
    }

    public function test_generation_uses_highest_existing_suffix_not_row_count(): void
    {
        $prefix = $this->prefix();

        // Satu baris tersisa dengan sufiks 007: kode berikutnya harus 008,
        // bukan 002 seperti bila memakai count() + 1.
        IngredientBatch::create($this->batchAttributes(['batch_code' => $prefix.'007']));

        $this->assertSame($prefix.'008', IngredientBatch::generateBatchCode());

        $batch = IngredientBatch::create($this->batchAttributes());

        $this->assertSame($prefix.'008', $batch->batch_code);
    }

    public function test_soft_deleted_batch_code_is_not_reused(): void
    {
        $prefix = $this->prefix();

        IngredientBatch::create($this->batchAttributes(['batch_code' => $prefix.'009']))->delete();

        $this->assertSame($prefix.'010', IngredientBatch::create($this->batchAttributes())->batch_code);
    }

    public function test_create_gives_up_with_clear_exception_after_capped_retries(): void
    {
        $prefix = $this->prefix();
        IngredientBatch::create($this->batchAttributes(['batch_code' => $prefix.'001']));

        try {
            IngredientBatch::create($this->batchAttributes(['batch_code' => $prefix.'001']));
            $this->fail('Duplikat kode batch seharusnya menaikkan exception setelah batas percobaan.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('5 percobaan', $e->getMessage());
            $this->assertInstanceOf(UniqueConstraintViolationException::class, $e->getPrevious());
        }

        $this->assertSame(1, IngredientBatch::where('batch_code', $prefix.'001')->count());
    }

    public function test_retry_helper_recovers_from_batch_code_collision(): void
    {
        $attempts = 0;

        $result = IngredientBatch::retryOnCodeCollision(function (int $attempt) use (&$attempts) {
            $attempts++;

            if ($attempt === 1) {
                throw $this->uniqueViolation('ingredient_batches_batch_code_unique', ['batch_code']);
            }

            return 'recovered';
        });

        $this->assertSame('recovered', $result);
        $this->assertSame(2, $attempts);
    }

    public function test_retry_helper_does_not_swallow_unrelated_unique_violations(): void
    {
        $attempts = 0;

        try {
            IngredientBatch::retryOnCodeCollision(function () use (&$attempts) {
                $attempts++;
                throw $this->uniqueViolation('ingredients_name_unique', ['name']);
            });
            $this->fail('Unique violation yang tidak terkait tidak boleh di-retry.');
        } catch (UniqueConstraintViolationException $e) {
            $this->assertSame('ingredients_name_unique', $e->index);
        }

        $this->assertSame(1, $attempts);
    }
}
