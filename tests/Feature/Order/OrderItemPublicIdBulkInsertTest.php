<?php

namespace Tests\Feature\Order;

use App\Enums\UserRole;
use App\Models\CafeTable;
use App\Models\Category;
use App\Models\Menu;
use App\Models\User;
use App\Services\ReceivableService;
use App\Support\PublicId;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Regression for P6-07: `OrderItem::insert()` bypasses Eloquent model events,
 * so every order entry point must add `public_id` to the rows itself.
 */
class OrderItemPublicIdBulkInsertTest extends TestCase
{
    use RefreshDatabase;

    public function test_qr_order_bulk_insert_stores_public_ids_and_verify_reports_zero_null(): void
    {
        $table = CafeTable::create(['table_number' => 1]);
        $menu = $this->menu();

        $this->postJson(route('customer.order.store'), [
            'customer_name' => 'Budi',
            'phone' => '081200000001',
            'table_code' => $table->short_code,
            'items' => [['menu_id' => $menu->id, 'quantity' => 2]],
        ])->assertCreated();

        $this->assertOrderItemsHavePublicIds();
    }

    public function test_cashier_order_bulk_insert_stores_public_ids_and_verify_reports_zero_null(): void
    {
        $cashier = User::factory()->create(['role' => UserRole::Cashier->value]);
        $menu = $this->menu();

        $this->actingAs($cashier)
            ->post(route('kasir.order.create.store'), [
                'payment_method' => 'cash',
                'customer_name' => 'Budi',
                'items' => [['menu_id' => $menu->id, 'quantity' => 1]],
            ])
            ->assertRedirect();

        $this->assertOrderItemsHavePublicIds();
    }

    public function test_receivable_order_bulk_insert_stores_public_ids_and_verify_reports_zero_null(): void
    {
        $cashier = User::factory()->create(['role' => UserRole::Cashier->value]);
        $menu = $this->menu();

        app(ReceivableService::class)->createReceivable([
            'cashier_id' => $cashier->id,
            'customer_name' => 'Siti',
            'items' => [['menu_id' => $menu->id, 'quantity' => 1]],
            'paid_amount' => 0,
        ], $cashier);

        $this->assertOrderItemsHavePublicIds();
    }

    private function menu(): Menu
    {
        return Menu::create([
            'category_id' => Category::create(['name' => 'Kopi'])->id,
            'name' => 'Espresso',
            'price' => 12000,
            'cost_price' => 7000,
            'status' => 'active',
        ]);
    }

    private function assertOrderItemsHavePublicIds(): void
    {
        $items = DB::table('order_items')->get();

        $this->assertNotEmpty($items, 'The real order path must create order_items.');
        $this->assertSame(
            0,
            DB::table('order_items')->whereNull(PublicId::COLUMN)->count(),
            'order_items.public_id must never be NULL after a bulk insert.',
        );

        foreach ($items as $item) {
            $this->assertTrue(
                PublicId::isValid($item->public_id),
                "order_items.public_id [{$item->public_id}] is not a valid UUID.",
            );
        }

        $this->artisan('public_ids:verify')->assertExitCode(0);
    }
}
