<?php

namespace Tests\Feature\Stock;

use App\Enums\OrderStatus;
use App\Enums\ReservationStatus;
use App\Models\CafeTable;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\Menu;
use App\Models\MenuIngredient;
use App\Models\Order;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\Stock\MenuStockService;
use App\Services\Stock\StockReservationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * End-to-end contract for the single stock policy:
 * - QR orders reserve servings for 30 minutes without touching batches;
 * - cashier orders deduct batches immediately;
 * - confirming a QR order consumes its reservation and deducts once;
 * - cancelling or expiring releases the hold.
 */
class StockReservationTest extends TestCase
{
    use RefreshDatabase;

    private function makeMenu(string $name = 'Kopi Susu'): Menu
    {
        return Menu::create([
            'category_id' => Category::create(['name' => 'Kopi'])->id,
            'name' => $name,
            'price' => 12000,
            'cost_price' => 7000,
            'status' => 'active',
        ]);
    }

    private function makeIngredient(string $name = 'Kopi Bubuk'): Ingredient
    {
        return Ingredient::factory()->create([
            'name' => $name,
            'unit' => 'gram',
            'batch_mode' => 'fefo',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeBatch(Ingredient $ingredient, float $quantity, array $attributes = []): IngredientBatch
    {
        return IngredientBatch::factory()->create([
            'ingredient_id' => $ingredient->id,
            'quantity' => $quantity,
            'expiry_date' => null,
            'payment_status' => 'unpaid',
            ...$attributes,
        ]);
    }

    private function attachRecipe(Menu $menu, Ingredient $ingredient, float $quantityUsed): void
    {
        MenuIngredient::create([
            'menu_id' => $menu->id,
            'ingredient_id' => $ingredient->id,
            'quantity_used' => $quantityUsed,
            'unit' => 'gram',
        ]);
    }

    /**
     * Menu with `$servings` servings available (one ingredient, 1 unit per serving).
     */
    private function makeMenuWithServings(float $servings, string $name = 'Kopi Susu'): Menu
    {
        $menu = $this->makeMenu($name);
        $ingredient = $this->makeIngredient($name.' Bahan');
        $this->makeBatch($ingredient, $servings);
        $this->attachRecipe($menu, $ingredient, 1);

        return $menu;
    }

    private function makeTable(): CafeTable
    {
        return CafeTable::create(['table_number' => 1]);
    }

    /**
     * @return array<string, mixed>
     */
    private function qrPayload(CafeTable $table, Menu $menu, int $quantity): array
    {
        return [
            'customer_name' => 'Budi',
            'phone' => '081200000001',
            'table_code' => $table->short_code,
            'items' => [['menu_id' => $menu->id, 'quantity' => $quantity]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function cashierPayload(Menu $menu, int $quantity): array
    {
        return [
            'payment_method' => 'cash',
            'customer_name' => 'Budi',
            'items' => [['menu_id' => $menu->id, 'quantity' => $quantity]],
        ];
    }

    private function availability(Menu $menu): int|float|null
    {
        return app(MenuStockService::class)
            ->availableServingsForMenus([$menu->id])[$menu->id] ?? null;
    }

    // ── Availability enforcement ────────────────────────────────────────

    public function test_qr_order_with_zero_stock_returns_422_stok_habis(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenu();
        $ingredient = $this->makeIngredient();
        $this->makeBatch($ingredient, 0);
        $this->attachRecipe($menu, $ingredient, 2);

        $response = $this->postJson(
            route('customer.order.store'),
            $this->qrPayload($table, $menu, 1)
        );

        $response->assertStatus(422);
        $response->assertJson(['message' => 'Stok habis']);
        $response->assertJsonPath('errors.items.0', 'Stok habis');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('stock_reservations', 0);
    }

    public function test_qr_order_for_menu_without_recipe_is_allowed_and_not_reserved(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenu();

        $this->postJson(route('customer.order.store'), $this->qrPayload($table, $menu, 3))
            ->assertCreated();

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('stock_reservations', 0);
        $this->assertNull($this->availability($menu));
    }

    public function test_qr_order_excludes_expired_batches(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenu();
        $ingredient = $this->makeIngredient();
        $this->makeBatch($ingredient, 10, ['expiry_date' => now()->subDay()->toDateString()]);
        $this->attachRecipe($menu, $ingredient, 2);

        $this->postJson(route('customer.order.store'), $this->qrPayload($table, $menu, 1))
            ->assertStatus(422)
            ->assertJson(['message' => 'Stok habis']);

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_cashier_store_rejects_soft_deleted_menu(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $menu = $this->makeMenuWithServings(5);
        $menu->delete();

        $this->actingAs($cashier)
            ->postJson(route('kasir.order.create.store'), $this->cashierPayload($menu, 1))
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.menu_id');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_qr_store_rejects_soft_deleted_menu(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenuWithServings(5);
        $menu->delete();

        $this->postJson(route('customer.order.store'), $this->qrPayload($table, $menu, 1))
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.menu_id');

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_cashier_store_returns_422_when_stock_is_insufficient(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $menu = $this->makeMenu();
        $ingredient = $this->makeIngredient();
        $this->makeBatch($ingredient, 1);
        $this->attachRecipe($menu, $ingredient, 2);

        $this->actingAs($cashier)
            ->postJson(route('kasir.order.create.store'), $this->cashierPayload($menu, 1))
            ->assertStatus(422)
            ->assertJson(['message' => 'Stok habis']);

        $this->assertDatabaseCount('orders', 0);
    }

    // ── QR reservation ──────────────────────────────────────────────────

    public function test_qr_order_reserves_stock_without_deducting_batches(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenuWithServings(5);

        $this->postJson(route('customer.order.store'), $this->qrPayload($table, $menu, 2))
            ->assertCreated();

        $order = Order::query()->latest('id')->firstOrFail();

        $this->assertDatabaseHas('stock_reservations', [
            'order_id' => $order->id,
            'menu_id' => $menu->id,
            'quantity' => 2,
            'status' => ReservationStatus::Active->value,
        ]);

        $reservation = StockReservation::query()->where('order_id', $order->id)->firstOrFail();
        $this->assertTrue($reservation->expires_at->between(now()->addMinutes(29), now()->addMinutes(31)));

        $this->assertSame(5.0, (float) $menu->menuIngredients()->first()->ingredient->batches()->sum('quantity'));
        $this->assertSame(3, $this->availability($menu));
    }

    public function test_qr_order_cannot_exceed_stock_held_by_active_reservations(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenuWithServings(5);

        $this->postJson(route('customer.order.store'), $this->qrPayload($table, $menu, 3))
            ->assertCreated();

        $this->assertSame(2, $this->availability($menu));

        // Simulasi pelanggan lain: sesi berbeda tidak mengganti draft pertama.
        $this->flushSession();

        $this->postJson(route('customer.order.store'), $this->qrPayload($table, $menu, 3))
            ->assertStatus(422)
            ->assertJson(['message' => 'Stok habis']);

        $this->flushSession();

        $this->postJson(route('customer.order.store'), $this->qrPayload($table, $menu, 2))
            ->assertCreated();

        $this->assertSame(0, $this->availability($menu));
        $this->assertSame(5, (int) StockReservation::query()->where('status', 'active')->sum('quantity'));
    }

    public function test_cashier_create_deducts_stock_immediately_without_reservation(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $menu = $this->makeMenu();
        $ingredient = $this->makeIngredient();
        $this->makeBatch($ingredient, 10);
        $this->attachRecipe($menu, $ingredient, 2);

        $this->actingAs($cashier)
            ->from(route('kasir.order.create'))
            ->post(route('kasir.order.create.store'), $this->cashierPayload($menu, 2))
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(6.0, (float) $ingredient->batches()->sum('quantity'));
        $this->assertDatabaseCount('stock_reservations', 0);
        $this->assertSame(3, $this->availability($menu));
    }

    // ── Release and consume ─────────────────────────────────────────────

    public function test_cancelling_qr_order_releases_the_reservation(): void
    {
        $table = $this->makeTable();
        $cashier = User::factory()->create(['role' => 'cashier']);
        $menu = $this->makeMenuWithServings(5);

        $this->postJson(route('customer.order.store'), $this->qrPayload($table, $menu, 2))
            ->assertCreated();

        $order = Order::query()->latest('id')->firstOrFail();
        $this->assertSame(3, $this->availability($menu));

        $this->actingAs($cashier)
            ->patchJson(route('kasir.order.cancel', $order), ['reason' => 'Salah pesan'])
            ->assertOk();

        $this->assertDatabaseHas('stock_reservations', [
            'order_id' => $order->id,
            'status' => ReservationStatus::Released->value,
            'release_reason' => 'cancelled',
        ]);
        $this->assertSame(5, $this->availability($menu));
    }

    public function test_expired_reservation_is_ignored_and_released_by_the_command(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenuWithServings(5);

        $this->postJson(route('customer.order.store'), $this->qrPayload($table, $menu, 2))
            ->assertCreated();

        $order = Order::query()->latest('id')->firstOrFail();
        $this->assertSame(3, $this->availability($menu));

        $this->travel(31)->minutes();

        // Expired hold no longer blocks new sales even before the command runs.
        $this->assertSame(5, $this->availability($menu));

        $this->artisan('stock:release-expired-reservations')->assertSuccessful();

        $this->assertDatabaseHas('stock_reservations', [
            'order_id' => $order->id,
            'status' => ReservationStatus::Released->value,
            'release_reason' => 'expired',
        ]);
        $this->assertSame(5, $this->availability($menu));
    }

    public function test_cashier_confirmation_consumes_reservation_and_deducts_stock_once(): void
    {
        $table = $this->makeTable();
        $cashier = User::factory()->create(['role' => 'cashier']);
        $menu = $this->makeMenu();
        $ingredient = $this->makeIngredient();
        $this->makeBatch($ingredient, 10);
        $this->attachRecipe($menu, $ingredient, 2);

        $this->postJson(route('customer.order.store'), $this->qrPayload($table, $menu, 2))
            ->assertCreated();

        $order = Order::query()->latest('id')->firstOrFail();

        $this->postJson(route('customer.payment.cash', $order))->assertOk();

        // Submitted -> pending requires explicit cashier acceptance.
        $this->actingAs($cashier)
            ->patchJson(route('kasir.order.update-status', $order), ['status' => 'pending'])
            ->assertOk();

        $this->actingAs($cashier)
            ->patchJson(route('kasir.order.confirm-cash', $order))
            ->assertOk();

        $this->assertSame(6.0, (float) $ingredient->batches()->sum('quantity'));
        $this->assertDatabaseHas('stock_reservations', [
            'order_id' => $order->id,
            'status' => ReservationStatus::Consumed->value,
        ]);
        $this->assertSame(OrderStatus::Processing, $order->fresh()->status);
        $this->assertSame(3, $this->availability($menu));

        // Idempotency: a second confirmation must not deduct twice.
        $this->actingAs($cashier)
            ->patchJson(route('kasir.order.confirm-cash', $order))
            ->assertStatus(409);

        $this->assertSame(6.0, (float) $ingredient->batches()->sum('quantity'));
    }

    // ── Concurrency/oversell ────────────────────────────────────────────

    public function test_twenty_qr_orders_cannot_oversell_remaining_stock(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenuWithServings(5);

        $accepted = 0;
        $rejected = 0;

        // SQLite serialises writers, so the loop models the same contention a
        // concurrent burst produces: every attempt must re-read held stock.
        // Each iteration is a separate customer session so a draft is not
        // replaced by the duplicate-checkout rule.
        for ($i = 0; $i < 20; $i++) {
            $this->flushSession();

            $response = $this->postJson(
                route('customer.order.store'),
                $this->qrPayload($table, $menu, 1)
            );

            if ($response->status() === 201) {
                $accepted++;
            } elseif ($response->status() === 422) {
                $rejected++;
            }
        }

        $this->assertSame(5, $accepted);
        $this->assertSame(15, $rejected);
        $this->assertSame(5, (int) StockReservation::query()->where('status', 'active')->sum('quantity'));
        $this->assertSame(0, $this->availability($menu));
        $this->assertSame(5.0, (float) $menu->menuIngredients()->first()->ingredient->batches()->sum('quantity'));
    }

    public function test_reservation_service_releases_expired_rows_in_bulk(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenuWithServings(5);

        $this->postJson(route('customer.order.store'), $this->qrPayload($table, $menu, 2))
            ->assertCreated();

        $this->travel(31)->minutes();

        $released = app(StockReservationService::class)->releaseExpired();

        $this->assertSame(1, $released);
        $this->assertSame(0, StockReservation::query()->where('status', 'active')->count());
    }
}
