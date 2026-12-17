<?php

namespace Tests\Feature\Models;

use App\Models\BatchPayment;
use App\Models\CashierHistory;
use App\Models\Category;
use App\Models\Concerns\HasPublicId;
use App\Models\DataminingRun;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderPayment;
use App\Models\ReportExport;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\User;
use App\Support\PublicId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PublicIdTraitTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<class-string> */
    private const MODELS = [
        User::class,
        Category::class,
        Menu::class,
        Ingredient::class,
        IngredientBatch::class,
        Order::class,
        OrderItem::class,
        OrderPayment::class,
        BatchPayment::class,
        StockAdjustment::class,
        StockMovement::class,
        CashierHistory::class,
        DataminingRun::class,
        ReportExport::class,
    ];

    public function test_public_id_generator_returns_a_36_character_uuid_v4(): void
    {
        $values = [];

        for ($i = 0; $i < 100; $i++) {
            $value = PublicId::generate();

            $this->assertSame(36, strlen($value));
            $this->assertSame(PublicId::LENGTH, strlen($value));
            $this->assertMatchesRegularExpression(
                '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
                $value,
            );
            $this->assertTrue(PublicId::isValid($value), "{$value} is not a valid UUID");
            $values[] = $value;
        }

        $this->assertCount(100, array_unique($values));
    }

    public function test_public_id_validator_rejects_non_uuid_values(): void
    {
        $this->assertFalse(PublicId::isValid(null));
        $this->assertFalse(PublicId::isValid(''));
        $this->assertFalse(PublicId::isValid('01JORDER000000000000000001'));
        $this->assertFalse(PublicId::isValid('not-a-uuid'));
        $this->assertTrue(PublicId::isValid((string) Str::uuid()));
    }

    public function test_all_fourteen_models_use_the_trait_and_public_id_route_key(): void
    {
        foreach (self::MODELS as $model) {
            $this->assertContains(
                HasPublicId::class,
                class_uses_recursive($model),
                "{$model} does not use HasPublicId",
            );

            $this->assertSame(
                'public_id',
                (new $model)->getRouteKeyName(),
                "{$model} does not use public_id as its route key",
            );
        }
    }

    public function test_creating_generates_public_id_and_never_overwrites_an_existing_value(): void
    {
        $generated = Category::create(['name' => 'Generated']);

        $this->assertTrue(PublicId::isValid($generated->public_id));

        $explicit = PublicId::generate();
        $preserved = new Category(['name' => 'Explicit']);
        $preserved->public_id = $explicit;
        $preserved->save();

        $this->assertSame($explicit, $preserved->public_id);
    }

    public function test_generated_public_ids_are_unique_across_records(): void
    {
        $values = [];

        for ($i = 0; $i < 25; $i++) {
            $values[] = Category::create(['name' => "Category {$i}"])->public_id;
        }

        $this->assertCount(25, array_unique($values));
    }
}
