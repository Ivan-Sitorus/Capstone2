<?php

namespace Tests\Feature\Cashier;

use App\Enums\UserRole;
use App\Filament\Resources\ReceivableResource\Pages\ListReceivables;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\Menu;
use App\Models\MenuIngredient;
use App\Models\Order;
use App\Models\User;
use App\Services\ReceivableService;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Tests\TestCase;

class CashierReceivableFlowTest extends TestCase
{
    use RefreshDatabase;

    private function cashier(): User
    {
        return User::factory()->create([
            'role' => UserRole::Cashier->value,
            'status' => 'active',
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create([
            'role' => UserRole::Admin->value,
            'status' => 'active',
        ]);
    }

    private function menu(int $price = 25000, int $costPrice = 10000, float $stock = 100): Menu
    {
        $category = Category::create(['name' => 'Kopi']);
        $menu = Menu::create([
            'category_id' => $category->id,
            'name' => 'Kopi Susu',
            'price' => $price,
            'cost_price' => $costPrice,
            'status' => 'active',
        ]);

        $ingredient = Ingredient::factory()->create([
            'unit' => 'gram',
            'batch_mode' => 'fefo',
        ]);

        IngredientBatch::factory()->create([
            'ingredient_id' => $ingredient->id,
            'quantity' => $stock,
            'initial_quantity' => $stock,
            'expiry_date' => null,
            'received_at' => now(),
            'payment_status' => 'paid',
        ]);

        MenuIngredient::create([
            'menu_id' => $menu->id,
            'ingredient_id' => $ingredient->id,
            'quantity_used' => 10,
            'unit' => 'gram',
        ]);

        return $menu;
    }

    public function test_cashier_can_create_pay_later_order_with_customer_phone(): void
    {
        $cashier = $this->cashier();
        $menu = $this->menu();

        $response = $this->actingAs($cashier, 'web')->post(route('kasir.order.create.store'), [
            'items' => [['menu_id' => $menu->id, 'quantity' => 2]],
            'payment_method' => 'pay_later',
            'customer_name' => 'Budi Santoso',
            'phone' => '081234567890',
        ]);

        $response->assertRedirect();
        $response->assertSessionHasNoErrors();

        $order = Order::query()->where('customer_name', 'Budi Santoso')->firstOrFail();

        $this->assertSame('pay_later', $order->payment_method->value);
        $this->assertSame('unpaid', $order->status->value);
        $this->assertSame('cashier', $order->order_type->value);
        $this->assertSame('081234567890', $order->phone);
        $this->assertSame(50000, (int) $order->total_amount);
        $this->assertSame(0, $order->paid_amount);
        $this->assertSame(50000, $order->remaining_amount);
        $this->assertFalse($order->is_paid);
    }

    public function test_active_orders_include_unpaid_debt_and_expose_payment_fields(): void
    {
        $cashier = $this->cashier();

        $debt = Order::factory()->payLater()->create([
            'cashier_id' => $cashier->id,
            'order_type' => 'cashier',
            'status' => 'unpaid',
            'total_amount' => 50000,
        ]);

        Order::factory()->create([
            'cashier_id' => $cashier->id,
            'order_type' => 'cashier',
            'status' => 'completed',
            'total_amount' => 20000,
        ]);

        $this->actingAs($cashier, 'web')
            ->get(route('kasir.active-orders'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cashier/ActiveOrders')
                ->has('orders.data', 1)
                ->where('orders.data.0.id', $debt->id)
                ->where('orders.data.0.is_paid', false)
                ->where('orders.data.0.paid_amount', 0)
                ->where('orders.data.0.remaining_amount', 50000)
                ->where('counts.belum_bayar', 1)
            );
    }

    public function test_partial_then_full_payment_recalculates_order_status(): void
    {
        $cashier = $this->cashier();
        $service = app(ReceivableService::class);

        $order = Order::factory()->payLater()->create([
            'status' => 'unpaid',
            'total_amount' => 100000,
        ]);

        $service->recordPayment($order, [
            'amount' => 40000,
            'payment_method' => 'cash',
        ], $cashier);

        $order->refresh();

        $this->assertSame(40000, $order->paid_amount);
        $this->assertSame(60000, $order->remaining_amount);
        $this->assertFalse($order->is_paid);
        $this->assertSame('unpaid', $order->status->value);

        $service->recordPayment($order, [
            'amount' => 60000,
            'payment_method' => 'transfer',
        ], $cashier);

        $order->refresh();

        $this->assertSame(100000, $order->paid_amount);
        $this->assertSame(0, $order->remaining_amount);
        $this->assertTrue($order->is_paid);
        $this->assertSame('completed', $order->status->value);
    }

    public function test_overpayment_is_rejected_and_does_not_add_a_row(): void
    {
        $cashier = $this->cashier();
        $service = app(ReceivableService::class);

        $order = Order::factory()->payLater()->create([
            'status' => 'unpaid',
            'total_amount' => 50000,
        ]);

        try {
            $service->recordPayment($order, [
                'amount' => 60000,
                'payment_method' => 'cash',
            ], $cashier);

            $this->fail('Overpayment should be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }

        $this->assertDatabaseCount('order_payments', 0);
        $this->assertSame(0, $order->fresh()->paid_amount);
    }

    public function test_second_payment_cannot_double_count_after_first_is_committed(): void
    {
        $cashier = $this->cashier();
        $service = app(ReceivableService::class);

        $order = Order::factory()->payLater()->create([
            'status' => 'unpaid',
            'total_amount' => 100000,
        ]);

        $service->recordPayment($order, ['amount' => 60000, 'payment_method' => 'cash'], $cashier);

        // Ini merepresentasikan kasir kedua yang membaca sisa lama 100.000.
        try {
            $service->recordPayment($order, ['amount' => 50000, 'payment_method' => 'cash'], $cashier);
            $this->fail('Second payment should see the committed remaining amount.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }

        $this->assertSame(60000, $order->fresh()->paid_amount);
        $this->assertSame(40000, $order->fresh()->remaining_amount);
        $this->assertDatabaseCount('order_payments', 1);
    }

    public function test_admin_void_payment_keeps_row_and_recalculates_status(): void
    {
        $admin = $this->admin();
        $cashier = $this->cashier();
        $service = app(ReceivableService::class);

        $order = Order::factory()->payLater()->create([
            'status' => 'unpaid',
            'total_amount' => 100000,
        ]);

        $service->recordPayment($order, ['amount' => 60000, 'payment_method' => 'cash'], $cashier);
        $final = $service->recordPayment($order, ['amount' => 40000, 'payment_method' => 'cash'], $cashier);

        $this->assertSame('completed', $order->fresh()->status->value);

        $service->voidPayment($final, $admin, 'Salah input');

        $this->assertDatabaseHas('order_payments', ['id' => $final->id]);
        $this->assertNotNull($final->fresh()->voided_at);
        $this->assertStringContainsString('Salah input', (string) $final->fresh()->note);
        $this->assertSame(60000, $order->fresh()->paid_amount);
        $this->assertSame(40000, $order->fresh()->remaining_amount);
        $this->assertSame('unpaid', $order->fresh()->status->value);
    }

    public function test_cashier_cannot_void_payment(): void
    {
        $cashier = $this->cashier();
        $service = app(ReceivableService::class);

        $order = Order::factory()->payLater()->create([
            'status' => 'unpaid',
            'total_amount' => 50000,
        ]);

        $payment = $service->recordPayment($order, ['amount' => 20000, 'payment_method' => 'cash'], $cashier);

        $this->expectException(AuthorizationException::class);

        $service->voidPayment($payment, $cashier, 'Coba void');
    }

    public function test_admin_receivable_creation_sets_order_type_cost_price_and_deducts_stock(): void
    {
        $admin = $this->admin();
        $cashier = $this->cashier();
        $menu = $this->menu(price: 25000, costPrice: 10000, stock: 100);

        $order = app(ReceivableService::class)->createReceivable([
            'cashier_id' => $cashier->id,
            'customer_name' => 'Siti Aminah',
            'phone' => '089876543210',
            'items' => [
                ['menu_id' => $menu->id, 'quantity' => 2, 'price_type' => 'normal'],
            ],
            'paid_amount' => 10000,
        ], $admin);

        $this->assertSame('cashier', $order->order_type->value);
        $this->assertSame('pay_later', $order->payment_method->value);
        $this->assertSame(50000, (int) $order->total_amount);
        $this->assertSame(10000, $order->paid_amount);
        $this->assertSame(40000, $order->remaining_amount);
        $this->assertSame(10000, (int) $order->items()->firstOrFail()->cost_price);

        $ingredient = Ingredient::query()->firstOrFail();
        $this->assertEquals(80, (float) $ingredient->batches()->sum('quantity'));
        $this->assertDatabaseHas('stock_movements', [
            'order_id' => $order->id,
            'movement_type' => 'sale',
        ]);
    }

    public function test_admin_filament_create_action_creates_receivable(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin, 'admin');
        Filament::setCurrentPanel('admin');

        $menu = $this->menu(price: 25000, costPrice: 10000, stock: 100);

        Livewire::test(ListReceivables::class)
            ->callAction('create', data: [
                'cashier_id' => $admin->id,
                'customer_name' => 'Siti Aminah',
                'phone' => '089876543210',
                'items' => [['menu_id' => $menu->id, 'quantity' => 2, 'price_type' => 'normal']],
                'paid_amount' => 0,
            ])
            ->assertHasNoActionErrors();

        $order = Order::query()->where('customer_name', 'Siti Aminah')->firstOrFail();

        $this->assertSame('cashier', $order->order_type->value);
        $this->assertSame('pay_later', $order->payment_method->value);
        $this->assertSame(50000, (int) $order->total_amount);
        $this->assertSame(10000, (int) $order->items()->firstOrFail()->cost_price);
        $this->assertDatabaseHas('stock_movements', [
            'order_id' => $order->id,
            'movement_type' => 'sale',
        ]);
    }

    public function test_cashier_records_payment_through_http_route(): void
    {
        $cashier = $this->cashier();
        $order = Order::factory()->payLater()->create([
            'status' => 'unpaid',
            'total_amount' => 50000,
        ]);

        $response = $this->actingAs($cashier, 'web')->postJson(
            route('kasir.receivables.pay', ['order' => $order->public_id]),
            [
                'amount' => 20000,
                'payment_method' => 'qris',
                'note' => 'DP',
            ],
        );

        $response->assertOk()
            ->assertJsonPath('paid_amount', 20000)
            ->assertJsonPath('remaining_amount', 30000)
            ->assertJsonPath('is_paid', false);

        $this->assertDatabaseHas('order_payments', [
            'order_id' => $order->id,
            'amount' => 20000,
            'cashier_id' => $cashier->id,
            'note' => 'DP',
        ]);
    }

    public function test_receivables_payment_on_cancelled_order_returns_409_and_writes_nothing(): void
    {
        $cashier = $this->cashier();
        $order = Order::factory()->payLater()->create([
            'status' => 'cancelled',
            'total_amount' => 50000,
        ]);

        $this->actingAs($cashier, 'web')->postJson(
            route('kasir.receivables.pay', ['order' => $order->public_id]),
            ['amount' => 10000, 'payment_method' => 'cash'],
        )
            ->assertStatus(409)
            ->assertJson([
                'message' => 'Pesanan sudah dibatalkan dan tidak dapat menerima pembayaran.',
            ]);

        $this->assertDatabaseCount('order_payments', 0);
        $this->assertSame('cancelled', $order->fresh()->status->value);
    }

    public function test_confirm_payment_on_cancelled_order_returns_409_and_writes_nothing(): void
    {
        $cashier = $this->cashier();
        $order = Order::factory()->payLater()->create([
            'status' => 'cancelled',
            'total_amount' => 50000,
        ]);

        $this->actingAs($cashier, 'web')
            ->patchJson(route('kasir.order.confirm-payment', $order), ['payment_method' => 'cash'])
            ->assertStatus(409)
            ->assertJson([
                'message' => 'Pesanan sudah dibatalkan dan tidak dapat menerima pembayaran.',
            ]);

        $this->assertDatabaseCount('order_payments', 0);
        $this->assertSame('cancelled', $order->fresh()->status->value);
    }

    public function test_receivable_list_filters_by_paid_status_using_the_shared_ledger_sql(): void
    {
        $cashier = $this->cashier();

        $unpaid = Order::factory()->payLater()->create([
            'status' => 'unpaid',
            'total_amount' => 50000,
        ]);

        $paid = Order::factory()->payLater()->create([
            'status' => 'unpaid',
            'total_amount' => 30000,
        ]);

        $paid->orderPayments()->create([
            'amount' => 30000,
            'payment_date' => now(),
            'payment_method' => 'cash',
            'cashier_id' => $cashier->id,
        ]);

        $this->actingAs($cashier, 'web')
            ->get(route('kasir.receivables.index', ['status' => 'unpaid']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cashier/Receivables/Index')
                ->has('orders.data', 1)
                ->where('orders.data.0.id', $unpaid->id)
            );

        $this->actingAs($cashier, 'web')
            ->get(route('kasir.receivables.index', ['status' => 'paid']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cashier/Receivables/Index')
                ->has('orders.data', 1)
                ->where('orders.data.0.id', $paid->id)
            );
    }

    public function test_receivable_list_filters_by_order_date_range(): void
    {
        $cashier = $this->cashier();

        $inRange = Order::factory()->payLater()->create([
            'status' => 'unpaid',
            'total_amount' => 50000,
            'created_at' => now()->subDays(5),
            'updated_at' => now()->subDays(5),
        ]);

        Order::factory()->payLater()->create([
            'status' => 'unpaid',
            'total_amount' => 50000,
            'created_at' => now()->subDays(20),
            'updated_at' => now()->subDays(20),
        ]);

        $this->actingAs($cashier, 'web')
            ->get(route('kasir.receivables.index', [
                'order_from' => now()->subDays(10)->toDateString(),
                'order_to' => now()->subDays(1)->toDateString(),
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cashier/Receivables/Index')
                ->has('orders.data', 1)
                ->where('orders.data.0.id', $inRange->id)
                ->where('filters.order_from', now()->subDays(10)->toDateString())
                ->where('filters.order_to', now()->subDays(1)->toDateString())
            );
    }

    public function test_receivable_list_ignores_removed_payment_date_parameters(): void
    {
        $cashier = $this->cashier();

        $older = Order::factory()->payLater()->create([
            'status' => 'unpaid',
            'total_amount' => 50000,
            'created_at' => now()->subDays(5),
            'updated_at' => now()->subDays(5),
        ]);
        $older->orderPayments()->create([
            'amount' => 10000,
            'payment_date' => '2026-01-10',
            'payment_method' => 'cash',
            'cashier_id' => $cashier->id,
        ]);

        $newer = Order::factory()->payLater()->create([
            'status' => 'unpaid',
            'total_amount' => 50000,
            'created_at' => now()->subDays(4),
            'updated_at' => now()->subDays(4),
        ]);

        $this->actingAs($cashier, 'web')
            ->get(route('kasir.receivables.index', [
                'payment_from' => '2030-01-01',
                'payment_to' => '2030-01-31',
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cashier/Receivables/Index')
                ->has('orders.data', 2)
                ->where('orders.data.0.id', $newer->id)
                ->where('orders.data.1.id', $older->id)
            );
    }

    public function test_receivable_list_rejects_invalid_order_date_filters(): void
    {
        $cashier = $this->cashier();

        $this->actingAs($cashier, 'web')
            ->get(route('kasir.receivables.index', ['order_from' => 'not-a-date']))
            ->assertSessionHasErrors('order_from');
    }

    public function test_receivable_list_rejects_reversed_date_range(): void
    {
        $cashier = $this->cashier();

        $this->actingAs($cashier, 'web')
            ->get(route('kasir.receivables.index', [
                'order_from' => '2026-03-10',
                'order_to' => '2026-03-01',
            ]))
            ->assertSessionHasErrors('order_to');
    }

    public function test_receivable_date_filters_persist_in_pagination_links(): void
    {
        $cashier = $this->cashier();

        for ($i = 0; $i < 27; $i++) {
            Order::factory()->payLater()->create([
                'status' => 'unpaid',
                'total_amount' => 50000,
                'created_at' => now()->subDays(5),
                'updated_at' => now()->subDays(5),
            ]);
        }

        $response = $this->actingAs($cashier, 'web')
            ->get(route('kasir.receivables.index', [
                'order_from' => now()->subDays(10)->toDateString(),
                'order_to' => now()->subDays(1)->toDateString(),
            ]))
            ->assertOk();

        $orders = $response->inertiaProps('orders');

        $this->assertCount(25, $orders['data']);
        $this->assertStringContainsString('order_from='.now()->subDays(10)->toDateString(), $orders['next_page_url']);
        $this->assertStringContainsString('order_to='.now()->subDays(1)->toDateString(), $orders['next_page_url']);

        $this->actingAs($cashier, 'web')
            ->get(route('kasir.receivables.index', [
                'page' => 2,
                'order_from' => now()->subDays(10)->toDateString(),
                'order_to' => now()->subDays(1)->toDateString(),
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('orders.data', 2));
    }

    public function test_cashier_overpayment_through_http_route_returns_422(): void
    {
        $cashier = $this->cashier();
        $order = Order::factory()->payLater()->create([
            'status' => 'unpaid',
            'total_amount' => 50000,
        ]);

        $this->actingAs($cashier, 'web')->postJson(
            route('kasir.receivables.pay', ['order' => $order->public_id]),
            ['amount' => 60000, 'payment_method' => 'cash'],
        )->assertStatus(422)->assertJsonValidationErrors('amount');

        $this->assertDatabaseCount('order_payments', 0);
    }
}
