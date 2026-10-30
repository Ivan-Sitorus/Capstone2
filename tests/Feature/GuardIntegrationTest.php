<?php

namespace Tests\Feature;

use App\Models\CafeTable;
use App\Models\Category;
use App\Models\Menu;
use App\Models\Order;
use App\Support\CustomerSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Bukti integrasi LimitGuard/Feature/QueryGuard di call site nyata, bukan
 * hanya unit test helper.
 */
class GuardIntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function seedMenu(): Menu
    {
        $category = Category::create(['name' => 'Kopi']);

        return Menu::create([
            'category_id' => $category->id,
            'name' => 'Kopi Susu',
            'price' => 20000,
            'cost_price' => 12000,
            'status' => 'active',
        ]);
    }

    private function customerOrderPayload(Menu $menu): array
    {
        return [
            'customer_name' => 'Budi',
            'items' => [['menu_id' => $menu->id, 'quantity' => 1]],
        ];
    }

    private function withTableSession(): static
    {
        $table = CafeTable::create(['table_number' => random_int(1, 1000)]);

        return $this->withSession([CustomerSession::TABLE_KEY => $table->id]);
    }

    public function test_read_only_mode_blocks_customer_order_post_with_retry_after(): void
    {
        config(['limits.mode' => 'READ_ONLY']);

        $response = $this->withTableSession()
            ->postJson(route('customer.order.store'), $this->customerOrderPayload($this->seedMenu()));

        $response->assertStatus(503)
            ->assertHeader('Retry-After', '60');

        $this->assertSame(0, Order::count());
    }

    public function test_normal_mode_allows_customer_order_post(): void
    {
        config(['limits.mode' => 'NORMAL']);

        $this->withTableSession()
            ->postJson(route('customer.order.store'), $this->customerOrderPayload($this->seedMenu()))
            ->assertCreated();

        $this->assertSame(1, Order::count());
    }

    public function test_read_only_mode_does_not_block_read_only_get(): void
    {
        config(['limits.mode' => 'READ_ONLY']);

        $this->get(route('customer.menu'))->assertOk();
    }

    public function test_disabled_customer_web_feature_returns_404(): void
    {
        config(['features.customer_web' => false]);

        $this->get(route('customer.menu'))->assertNotFound();
    }

    public function test_customer_history_rejects_range_above_configured_limit_with_422(): void
    {
        config(['limits.customer_history_max_days' => 30]);

        $this->withSession([CustomerSession::PHONE_KEY => '081234567890'])
            ->getJson(route('customer.history', [
                'from' => '2026-01-01',
                'to' => '2026-03-01',
            ]))
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Rentang tanggal maksimal 30 hari. Permintaan ini mencakup 60 hari; perkecil rentang tanggal.']);
    }

    public function test_customer_history_accepts_range_at_configured_limit(): void
    {
        config(['limits.customer_history_max_days' => 30]);

        $this->withSession([CustomerSession::PHONE_KEY => '081234567890'])
            ->get(route('customer.history', [
                'from' => '2026-01-01',
                'to' => '2026-01-30',
            ]))
            ->assertOk();
    }
}
