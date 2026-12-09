<?php

namespace Tests\Feature\Stock;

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
use App\Services\Stock\ExpiredReservationReleaser;
use App\Support\OpportunisticThrottle;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Opportunistic expiry release: Vercel Hobby and Android have no scheduler
 * daemon, so order creation and availability reads must release expired
 * holds themselves. The release unit is conditional and throttled.
 */
class OpportunisticReservationReleaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        OpportunisticThrottle::flush();
    }

    private function makeMenuWithServings(float $servings, string $name = 'Kopi Susu'): Menu
    {
        $menu = Menu::create([
            'category_id' => Category::create(['name' => 'Kopi'])->id,
            'name' => $name,
            'price' => 12000,
            'cost_price' => 7000,
            'status' => 'active',
        ]);

        $ingredient = Ingredient::factory()->create([
            'name' => $name.' Bahan',
            'unit' => 'gram',
            'batch_mode' => 'fefo',
        ]);

        IngredientBatch::factory()->create([
            'ingredient_id' => $ingredient->id,
            'quantity' => $servings,
            'expiry_date' => null,
            'payment_status' => 'unpaid',
        ]);

        MenuIngredient::create([
            'menu_id' => $menu->id,
            'ingredient_id' => $ingredient->id,
            'quantity_used' => 1,
            'unit' => 'gram',
        ]);

        return $menu;
    }

    private function makeTable(): CafeTable
    {
        return CafeTable::create(['table_number' => 1]);
    }

    private function makeReservation(
        Menu $menu,
        CarbonInterface $expiresAt,
        int $quantity = 1,
    ): StockReservation {
        $order = Order::factory()->create(['cashier_id' => null]);

        return StockReservation::create([
            'order_id' => $order->id,
            'menu_id' => $menu->id,
            'quantity' => $quantity,
            'status' => ReservationStatus::Active->value,
            'expires_at' => $expiresAt,
        ]);
    }

    private function assertReleased(StockReservation $reservation): void
    {
        $reservation->refresh();

        $this->assertSame(ReservationStatus::Released, $reservation->status);
        $this->assertSame(ExpiredReservationReleaser::RELEASE_REASON, $reservation->release_reason);
        $this->assertNotNull($reservation->released_at);
    }

    private function assertStillActive(StockReservation $reservation): void
    {
        $reservation->refresh();

        $this->assertSame(ReservationStatus::Active, $reservation->status);
        $this->assertNull($reservation->released_at);
        $this->assertNull($reservation->release_reason);
    }

    public function test_config_defaults_enable_opportunistic_release_every_sixty_seconds(): void
    {
        $this->assertTrue((bool) config('stock.opportunistic_release.enabled'));
        $this->assertSame(60, (int) config('stock.opportunistic_release.interval_seconds'));
        $this->assertSame(200, (int) config('stock.opportunistic_release.limit'));
    }

    public function test_cashier_order_creation_releases_an_expired_reservation_without_a_scheduler(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $menu = $this->makeMenuWithServings(5);
        $reservation = $this->makeReservation($menu, now()->subMinute(), quantity: 2);

        $this->actingAs($cashier)
            ->from(route('kasir.order.create'))
            ->post(route('kasir.order.create.store'), [
                'payment_method' => 'cash',
                'customer_name' => 'Budi',
                'items' => [['menu_id' => $menu->id, 'quantity' => 1]],
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertReleased($reservation);
        $this->assertDatabaseCount('orders', 2); // fixture order + cashier sale
    }

    public function test_customer_order_creation_releases_an_expired_reservation_without_a_scheduler(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenuWithServings(5);
        $reservation = $this->makeReservation($menu, now()->subMinute());

        $this->postJson(route('customer.order.store'), [
            'customer_name' => 'Budi',
            'phone' => '081200000001',
            'table_code' => $table->short_code,
            'items' => [['menu_id' => $menu->id, 'quantity' => 1]],
        ])->assertCreated();

        $this->assertReleased($reservation);
    }

    public function test_customer_menu_read_releases_an_expired_reservation_without_a_scheduler(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenuWithServings(5);
        $reservation = $this->makeReservation($menu, now()->subMinute());

        $this->get(route('customer.menu', ['meja' => $table->short_code]))->assertOk();

        $this->assertReleased($reservation);
    }

    public function test_cashier_menu_grid_read_releases_an_expired_reservation_without_a_scheduler(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $menu = $this->makeMenuWithServings(5);
        $reservation = $this->makeReservation($menu, now()->subMinute());

        $this->actingAs($cashier)
            ->get(route('kasir.order.create'))
            ->assertOk();

        $this->assertReleased($reservation);
    }

    public function test_live_reservation_is_not_released_by_the_opportunistic_path(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenuWithServings(5);
        $reservation = $this->makeReservation($menu, now()->addMinutes(30));

        $this->get(route('customer.menu', ['meja' => $table->short_code]))->assertOk();

        $this->assertStillActive($reservation);
    }

    public function test_throttle_allows_at_most_one_opportunistic_run_per_interval(): void
    {
        $menu = $this->makeMenuWithServings(5);
        $releaser = new ExpiredReservationReleaser;

        $first = $this->makeReservation($menu, now()->subMinute());
        $this->assertSame(1, $releaser->releaseOpportunistically());
        $this->assertReleased($first);

        $second = $this->makeReservation($menu, now()->subMinute());
        $this->assertSame(0, $releaser->releaseOpportunistically());
        $this->assertStillActive($second);

        $this->travel(61)->seconds();

        $this->assertSame(1, $releaser->releaseOpportunistically());
        $this->assertReleased($second);
    }

    public function test_an_idle_run_does_not_consume_the_throttle_window(): void
    {
        $menu = $this->makeMenuWithServings(5);
        $releaser = new ExpiredReservationReleaser;

        // No due rows: the exists() probe returns false before the throttle.
        $this->assertSame(0, $releaser->releaseOpportunistically());

        $reservation = $this->makeReservation($menu, now()->subMinute());

        // Still inside the nominal 60 s window, but the idle run must not have
        // consumed it: the first real work is released immediately.
        $this->assertSame(1, $releaser->releaseOpportunistically());
        $this->assertReleased($reservation);
    }

    public function test_disabled_toggle_skips_the_opportunistic_release(): void
    {
        config(['stock.opportunistic_release.enabled' => false]);

        $table = $this->makeTable();
        $menu = $this->makeMenuWithServings(5);
        $reservation = $this->makeReservation($menu, now()->subMinute());

        $this->get(route('customer.menu', ['meja' => $table->short_code]))->assertOk();

        $this->assertStillActive($reservation);
    }

    public function test_two_releasers_release_each_expired_reservation_exactly_once(): void
    {
        $menu = $this->makeMenuWithServings(5);
        $first = $this->makeReservation($menu, now()->subMinute());
        $second = $this->makeReservation(
            Menu::create([
                'category_id' => $menu->category_id,
                'name' => 'Teh',
                'price' => 8000,
                'cost_price' => 3000,
                'status' => 'active',
            ]),
            now()->subMinute(),
        );

        // Two independent instances model two PHP processes. The second call
        // re-runs the same conditional UPDATE and matches zero rows because
        // the first call already set status/released_at on every candidate.
        $instanceA = new ExpiredReservationReleaser;
        $instanceB = new ExpiredReservationReleaser;

        $this->assertSame(2, $instanceA->releaseDue(200));
        $firstReleasedAt = $first->fresh()->released_at;

        $this->assertSame(0, $instanceB->releaseDue(200));

        $this->assertReleased($first);
        $this->assertReleased($second);
        $this->assertEquals($firstReleasedAt, $first->fresh()->released_at);
        $this->assertDatabaseCount('stock_reservations', 2);
        $this->assertSame(
            0,
            StockReservation::query()->where('status', ReservationStatus::Active->value)->count(),
        );
    }

    public function test_release_due_honours_the_batch_limit(): void
    {
        $menu = $this->makeMenuWithServings(5);
        $this->makeReservation($menu, now()->subMinute());
        $this->makeReservation($menu, now()->subMinute());
        $this->makeReservation($menu, now()->subMinute());

        $releaser = new ExpiredReservationReleaser;

        $this->assertSame(2, $releaser->releaseDue(2));
        $this->assertSame(1, $releaser->releaseDue(2));
        $this->assertSame(0, $releaser->releaseDue(2));
    }

    public function test_command_releases_all_batches_through_the_shared_unit_and_is_idempotent(): void
    {
        config(['stock.opportunistic_release.limit' => 1]);

        $menu = $this->makeMenuWithServings(5);
        $reservations = [
            $this->makeReservation($menu, now()->subMinute()),
            $this->makeReservation($menu, now()->subMinute()),
            $this->makeReservation($menu, now()->subMinute()),
        ];

        $this->artisan('stock:release-expired-reservations')
            ->expectsOutput('Released 3 expired stock reservation(s).')
            ->assertSuccessful();

        foreach ($reservations as $reservation) {
            $this->assertReleased($reservation);
        }

        $this->artisan('stock:release-expired-reservations')
            ->expectsOutput('Released 0 expired stock reservation(s).')
            ->assertSuccessful();
    }
}
