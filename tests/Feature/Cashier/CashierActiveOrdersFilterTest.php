<?php

namespace Tests\Feature\Cashier;

use App\Enums\UserRole;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CashierActiveOrdersFilterTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cashier = User::factory()->create([
            'role' => UserRole::Cashier->value,
            'status' => 'active',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeOrder(array $attributes = []): Order
    {
        return Order::factory()->create(array_merge([
            'cashier_id' => $this->cashier->id,
            'order_type' => 'cashier',
            'status' => 'pending',
            'payment_method' => 'cash',
        ], $attributes));
    }

    public function test_search_filters_orders_and_tab_counts_together(): void
    {
        $this->makeOrder(['order_code' => 'ORD-CARI-0001', 'status' => 'pending']);
        $this->makeOrder(['order_code' => 'ORD-CARI-0002', 'status' => 'processing']);
        $this->makeOrder(['order_code' => 'ORD-LAIN-0003', 'status' => 'pending']);

        $this->actingAs($this->cashier)
            ->get(route('kasir.active-orders', ['search' => 'CARI']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cashier/ActiveOrders')
                ->has('orders.data', 2)
                ->where('filters.search', 'CARI')
                ->where('counts.all', 2)
                ->where('counts.pending', 1)
                ->where('counts.processing', 1)
                ->where('counts.unpaid', 0)
            );
    }

    public function test_date_filter_matches_order_date_and_limits_counts(): void
    {
        $today = now()->toDateString();
        $noon = $today.' 12:00:00';
        $yesterday = now()->subDay()->toDateString().' 12:00:00';

        $this->makeOrder(['created_at' => $noon, 'updated_at' => $noon]);
        $this->makeOrder(['status' => 'processing', 'created_at' => $noon, 'updated_at' => $noon]);
        $this->makeOrder(['created_at' => $yesterday, 'updated_at' => $yesterday]);

        $this->actingAs($this->cashier)
            ->get(route('kasir.active-orders', ['date' => $today]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 2)
                ->where('filters.date', $today)
                ->where('counts.all', 2)
                ->where('counts.pending', 1)
                ->where('counts.processing', 1)
            );
    }

    public function test_payment_method_filter_limits_list_and_counts(): void
    {
        $this->makeOrder(['payment_method' => 'cash']);
        $this->makeOrder(['payment_method' => 'qris']);
        $this->makeOrder(['status' => 'unpaid', 'payment_method' => 'pay_later']);
        $this->makeOrder(['status' => 'unpaid', 'payment_method' => 'pay_later']);

        $this->actingAs($this->cashier)
            ->get(route('kasir.active-orders', ['method' => 'pay_later']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 2)
                ->where('filters.method', 'pay_later')
                ->where('counts.all', 2)
                ->where('counts.unpaid', 2)
                ->where('counts.pending', 0)
            );
    }

    public function test_status_tab_filters_the_list_but_keeps_every_tab_count(): void
    {
        $this->makeOrder(['status' => 'pending']);
        $this->makeOrder(['status' => 'pending']);
        $this->makeOrder(['status' => 'processing']);

        $this->actingAs($this->cashier)
            ->get(route('kasir.active-orders', ['status' => 'pending']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 2)
                ->where('filters.status', 'pending')
                ->where('counts.all', 3)
                ->where('counts.pending', 2)
                ->where('counts.processing', 1)
            );
    }

    public function test_cursor_page_two_preserves_search_and_filters(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->makeOrder(['order_code' => sprintf('ORD-KURSOR-%04d', $i)]);
        }

        $this->makeOrder(['order_code' => 'ORD-LAIN-9999']);

        $first = $this->actingAs($this->cashier)
            ->get(route('kasir.active-orders', ['search' => 'KURSOR', 'method' => 'cash']));

        $first->assertOk();

        $firstPage = $first->inertiaProps('orders');
        $this->assertCount(25, $firstPage['data']);
        $this->assertNotNull($firstPage['next_page_url']);

        parse_str((string) parse_url($firstPage['next_page_url'], PHP_URL_QUERY), $nextQuery);
        $this->assertSame('KURSOR', $nextQuery['search'] ?? null);
        $this->assertSame('cash', $nextQuery['method'] ?? null);

        $second = $this->get($firstPage['next_page_url']);
        $second->assertOk();

        $secondPage = $second->inertiaProps('orders');
        $this->assertCount(5, $secondPage['data']);
        $this->assertSame([], array_intersect(
            array_column($firstPage['data'], 'id'),
            array_column($secondPage['data'], 'id'),
        ));

        foreach ($secondPage['data'] as $row) {
            $this->assertStringContainsString('KURSOR', $row['order_code']);
            $this->assertSame('cash', $row['payment_method']);
        }
    }

    public function test_filtered_query_count_does_not_grow_with_matching_rows(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->makeOrder(['order_code' => sprintf('ORD-HIT-%04d', $i)]);
        }

        $this->countFilteredQueries();
        $small = $this->countFilteredQueries();

        for ($i = 0; $i < 35; $i++) {
            $this->makeOrder(['order_code' => sprintf('ORD-HIT-%04d', $i + 5)]);
        }

        $large = $this->countFilteredQueries();

        $this->assertLessThanOrEqual(12, $large, 'Filter aktif harus memakai query terbatas.');
        $this->assertSame($small, $large, 'Jumlah query tidak boleh tumbuh mengikuti jumlah baris.');
    }

    public function test_invalid_filter_values_are_rejected_before_querying(): void
    {
        $this->actingAs($this->cashier)
            ->from(route('kasir.active-orders'))
            ->get(route('kasir.active-orders', ['date' => 'not-a-date']))
            ->assertRedirect(route('kasir.active-orders'))
            ->assertSessionHasErrors('date');

        $this->actingAs($this->cashier)
            ->from(route('kasir.active-orders'))
            ->get(route('kasir.active-orders', ['method' => 'bitcoin']))
            ->assertRedirect(route('kasir.active-orders'))
            ->assertSessionHasErrors('method');

        $this->actingAs($this->cashier)
            ->from(route('kasir.active-orders'))
            ->get(route('kasir.active-orders', ['status' => 'archived']))
            ->assertRedirect(route('kasir.active-orders'))
            ->assertSessionHasErrors('status');
    }

    private function countFilteredQueries(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($this->cashier)
            ->get(route('kasir.active-orders', ['search' => 'HIT']))
            ->assertOk();

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
