<?php

namespace Tests\Feature\Models;

use App\Models\BatchPayment;
use App\Models\CashierHistory;
use App\Models\Category;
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
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Application-layer contract: every supported write path gets a `public_id`
 * even though the database column stays nullable. Raw DB inserts bypass this
 * contract and are detected by `public_ids:verify`.
 */
class PublicIdRequiredTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_of_the_fourteen_models_gets_a_public_id_on_create(): void
    {
        $user = User::create([
            'name' => 'Required User',
            'email' => 'required@example.test',
            'password' => 'password',
            'role' => 'admin',
            'status' => 'active',
        ]);

        $category = Category::create(['name' => 'Required Category']);

        $menu = Menu::create([
            'category_id' => $category->id,
            'name' => 'Required Menu',
            'price' => 15000,
            'status' => 'active',
        ]);

        $ingredient = Ingredient::create([
            'name' => 'Required Ingredient',
            'unit' => 'gram',
            'batch_mode' => 'fefo',
        ]);

        $batch = IngredientBatch::create([
            'ingredient_id' => $ingredient->id,
            'quantity' => 100,
            'total_cost' => 50000,
            'payment_status' => 'unpaid',
        ]);

        $order = Order::create([
            'customer_name' => 'Required Order',
            'status' => 'pending',
            'order_type' => 'cashier',
            'payment_method' => 'cash',
            'total_amount' => 15000,
        ]);

        $orderItem = OrderItem::create([
            'order_id' => $order->id,
            'menu_id' => $menu->id,
            'quantity' => 1,
            'unit_price' => 15000,
            'subtotal' => 15000,
        ]);

        $orderPayment = OrderPayment::create([
            'order_id' => $order->id,
            'amount' => 15000,
            'payment_date' => now(),
            'payment_method' => 'cash',
            'cashier_id' => $user->id,
        ]);

        $batchPayment = BatchPayment::create([
            'ingredient_batch_id' => $batch->id,
            'amount' => 50000,
            'payment_date' => now(),
            'payment_method' => 'cash',
        ]);

        $adjustment = StockAdjustment::create([
            'ingredient_id' => $ingredient->id,
            'adjustment_type' => 'increase',
            'quantity' => 10,
            'quantity_before' => 90,
            'quantity_after' => 100,
            'reported_by' => $user->id,
        ]);

        $movement = StockMovement::create([
            'ingredient_id' => $ingredient->id,
            'ingredient_batch_id' => $batch->id,
            'order_id' => $order->id,
            'order_item_id' => $orderItem->id,
            'stock_adjustment_id' => $adjustment->id,
            'movement_type' => 'sale',
            'quantity_before' => 100,
            'quantity_change' => -1,
            'quantity_after' => 99,
        ]);

        $history = CashierHistory::create([
            'user_id' => $user->id,
            'session_id' => 'required-session',
            'started_at' => now(),
            'is_active' => true,
        ]);

        $run = DataminingRun::create([
            'type' => 'sales_forecast',
            'status' => 'completed',
        ]);

        $export = ReportExport::create([
            'user_id' => $user->id,
            'report_type' => 'sales',
            'date_from' => now()->toDateString(),
            'date_to' => now()->toDateString(),
            'status' => 'pending',
        ]);

        $models = [
            'users' => $user,
            'menu_categories' => $category,
            'menus' => $menu,
            'ingredients' => $ingredient,
            'ingredient_batches' => $batch,
            'orders' => $order,
            'order_items' => $orderItem,
            'order_payments' => $orderPayment,
            'batch_payments' => $batchPayment,
            'stock_adjustments' => $adjustment,
            'stock_movements' => $movement,
            'cashier_histories' => $history,
            'datamining_runs' => $run,
            'report_exports' => $export,
        ];

        $this->assertSame(PublicId::TABLES, array_keys($models));

        $publicIds = [];

        foreach ($models as $table => $model) {
            $this->assertTrue(
                PublicId::isValid($model->public_id),
                "{$table} did not receive a valid public_id on create",
            );

            $publicIds[] = $model->public_id;
        }

        $this->assertCount(14, array_unique($publicIds));
    }

    public function test_explicit_public_id_is_preserved(): void
    {
        $explicit = PublicId::generate();

        $category = new Category(['name' => 'Explicit Public Id']);
        $category->public_id = $explicit;
        $category->save();

        $this->assertSame($explicit, $category->fresh()->public_id);
    }

    public function test_factory_and_model_paths_used_by_seeders_fill_public_id(): void
    {
        $models = [
            User::factory()->create(['role' => 'admin', 'status' => 'active']),
            Category::factory()->create(),
            Menu::factory()->create(),
            Order::factory()->create(),
        ];

        foreach ($models as $model) {
            $this->assertTrue(PublicId::isValid($model->public_id));
        }
    }

    public function test_user_email_is_stored_lowercase(): void
    {
        $user = User::create([
            'name' => 'Mixed Case Email',
            'email' => '  Mixed.Case@Example.COM ',
            'password' => 'password',
            'role' => 'cashier',
            'status' => 'active',
        ]);

        $this->assertSame('mixed.case@example.com', $user->email);
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'email' => 'mixed.case@example.com',
        ]);
    }

    public function test_raw_insert_without_public_id_is_not_a_supported_path(): void
    {
        DB::table('menu_categories')->insert(['name' => 'Raw Insert']);

        $this->assertSame(1, DB::table('menu_categories')->whereNull('public_id')->count());

        $this->artisan('public_ids:verify')->assertExitCode(1);
    }
}
