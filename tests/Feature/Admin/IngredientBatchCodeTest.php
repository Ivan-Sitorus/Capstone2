<?php

namespace Tests\Feature\Admin;

use App\Models\Ingredient;
use App\Models\IngredientBatch;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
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

    /**
     * P2-02 archived the data migration; `minepos:normalize-batch-codes` is the
     * supported repair path on the current create-only migration baseline.
     */
    private function runBatchCodeNormalization(): void
    {
        $this->artisan('minepos:normalize-batch-codes')->assertExitCode(0);
    }

    private function insertLegacyBatch(string $code): int
    {
        return DB::table('ingredient_batches')->insertGetId([
            'ingredient_id' => $this->ingredient()->id,
            'quantity' => 5,
            'expiry_date' => '2026-12-31',
            'received_at' => '2026-06-28 09:00:00',
            'batch_code' => $code,
            'allow_expired_usage' => false,
            'initial_quantity' => 5,
            'supplier_name' => 'CV Tani Makmur',
            'total_cost' => 5000,
            'payment_status' => 'unpaid',
            'created_at' => '2026-06-28 09:00:00',
            'updated_at' => '2026-06-28 09:00:00',
        ]);
    }

    private function codeOf(int $id): string
    {
        return (string) DB::table('ingredient_batches')->where('id', $id)->value('batch_code');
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

    public function test_normalize_command_renames_bch_rows_and_pads_suffixes(): void
    {
        $unpadded = $this->insertLegacyBatch('BCH-010726-1');
        $twoDigits = $this->insertLegacyBatch('BCH-010726-12');
        $alreadyCanonical = $this->insertLegacyBatch('BAT-010726-003');

        $this->runBatchCodeNormalization();

        $this->assertSame('BAT-010726-001', $this->codeOf($unpadded));
        $this->assertSame('BAT-010726-012', $this->codeOf($twoDigits));
        $this->assertSame('BAT-010726-003', $this->codeOf($alreadyCanonical));
    }

    public function test_normalize_command_normalizes_unpadded_bat_codes(): void
    {
        $id = $this->insertLegacyBatch('BAT-020726-9');

        $this->runBatchCodeNormalization();

        $this->assertSame('BAT-020726-009', $this->codeOf($id));
    }

    public function test_normalize_command_avoids_collision_with_existing_canonical_code(): void
    {
        $canonical = $this->insertLegacyBatch('BAT-020726-001');
        $legacy = $this->insertLegacyBatch('BCH-020726-1');

        $this->runBatchCodeNormalization();

        $this->assertSame('BAT-020726-001', $this->codeOf($canonical));
        $this->assertSame('BAT-020726-002', $this->codeOf($legacy));
    }

    public function test_normalize_command_is_idempotent_and_leaves_foreign_codes_alone(): void
    {
        $legacy = $this->insertLegacyBatch('BCH-010726-1');
        $foreign = $this->insertLegacyBatch('BATCH-UJI');

        $this->runBatchCodeNormalization();
        $this->runBatchCodeNormalization();

        $this->assertSame('BAT-010726-001', $this->codeOf($legacy));
        $this->assertSame('BATCH-UJI', $this->codeOf($foreign));

        $nonCanonical = DB::table('ingredient_batches')
            ->pluck('batch_code')
            ->reject(fn (string $code): bool => $code === 'BATCH-UJI')
            ->reject(fn (string $code): bool => preg_match(self::BATCH_CODE_PATTERN, $code) === 1);

        $this->assertSame([], $nonCanonical->values()->all(), 'Semua kode batch harus berformat kanonik.');
    }
}
