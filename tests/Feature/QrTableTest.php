<?php

namespace Tests\Feature;

use App\Models\CafeTable;
use App\Support\ShortCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QrTableTest extends TestCase
{
    use RefreshDatabase;

    public function test_short_code_is_auto_generated_as_eight_base62_characters(): void
    {
        $table = CafeTable::create(['table_number' => 1]);

        $this->assertNotNull($table->short_code);
        $this->assertSame(8, strlen($table->short_code));
        $this->assertMatchesRegularExpression('/^[0-9A-Za-z]{8}$/', $table->short_code);
        $this->assertNotSame(ShortCode::ALPHABET, $table->short_code);
    }

    public function test_short_codes_are_unique_across_tables(): void
    {
        $codes = [];

        for ($i = 1; $i <= 25; $i++) {
            $codes[] = CafeTable::create(['table_number' => $i])->short_code;
        }

        $this->assertCount(25, array_unique($codes));
    }

    public function test_create_retries_when_generated_short_code_collides(): void
    {
        CafeTable::create([
            'table_number' => 1,
            'short_code' => 'AAAAAAAA',
        ]);

        RetryableCafeTable::$generatedCodes = ['AAAAAAAA', 'BBBBBBBB'];

        $table = RetryableCafeTable::create(['table_number' => 2]);

        $this->assertSame('BBBBBBBB', $table->short_code);
        $this->assertDatabaseHas('cafe_tables', [
            'table_number' => 2,
            'short_code' => 'BBBBBBBB',
        ]);
    }

    public function test_qr_url_is_derived_from_short_code(): void
    {
        $table = CafeTable::create(['table_number' => 2]);

        $this->assertSame(
            route('customer.entry', ['meja' => $table->short_code]),
            $table->qr_url
        );
        parse_str((string) parse_url($table->qr_url, PHP_URL_QUERY), $query);

        $this->assertSame($table->short_code, $query['meja'] ?? null);
    }

    public function test_qr_images_render_from_derived_url(): void
    {
        $table = CafeTable::create(['table_number' => 3]);

        $this->assertStringContainsString('<svg', $table->qr_svg);
        $this->assertStringStartsWith('data:image/png;base64,', $table->qr_png_data_uri);
        $this->assertSame("\x89PNG", substr($table->generatePngDownload(), 0, 4));
    }

    public function test_menu_page_resolves_meja_and_the_legacy_table_parameter(): void
    {
        $table = CafeTable::create(['table_number' => 8]);

        $this->get(route('customer.menu', ['meja' => $table->short_code]))->assertOk();
        // Query lama tetap bekerja agar bookmark menu hasil scan sebelumnya tidak rusak.
        $this->get(route('customer.menu', ['table' => $table->short_code]))->assertOk();
        $this->get(route('customer.menu', ['meja' => (string) $table->id]))->assertNotFound();
        $this->get(route('customer.menu', ['meja' => 'abc']))->assertNotFound();
    }

    public function test_order_entry_route_is_gone(): void
    {
        $table = CafeTable::create(['table_number' => 4]);

        $this->get('/order?table='.$table->short_code)->assertNotFound();
    }
}

class RetryableCafeTable extends CafeTable
{
    /** @var list<string> */
    public static array $generatedCodes = [];

    public static function generateShortCode(): string
    {
        return array_shift(self::$generatedCodes) ?? parent::generateShortCode();
    }
}
