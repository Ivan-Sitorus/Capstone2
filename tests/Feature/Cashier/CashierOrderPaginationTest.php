<?php

namespace Tests\Feature\Cashier;

use App\Enums\UserRole;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CashierOrderPaginationTest extends TestCase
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

    public function test_active_orders_first_page_is_25_with_sql_aggregate_counts(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->makeOrder(['status' => 'pending']);
        }

        for ($i = 0; $i < 10; $i++) {
            $this->makeOrder(['status' => 'processing']);
        }

        for ($i = 0; $i < 8; $i++) {
            $this->makeOrder(['status' => 'unpaid', 'payment_method' => 'pay_later']);
        }

        // Pesanan selesai/batal tidak boleh masuk daftar maupun hitungan.
        $this->makeOrder(['status' => 'completed']);
        $this->makeOrder(['status' => 'cancelled']);

        $this->actingAs($this->cashier)
            ->get(route('kasir.active-orders'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cashier/ActiveOrders')
                ->has('orders.data', 25)
                ->where('orders.per_page', 25)
                ->where('counts.all', 30)
                ->where('counts.pending', 12)
                ->where('counts.processing', 10)
                ->where('counts.unpaid', 8)
                ->where('counts.belum_bayar', 8)
            );
    }

    public function test_active_orders_cursor_returns_disjoint_page_two_in_stable_order(): void
    {
        $base = now();
        $ids = [];

        for ($i = 0; $i < 30; $i++) {
            $ids[] = $this->makeOrder([
                'created_at' => $base->copy()->subMinutes($i),
                'updated_at' => $base->copy()->subMinutes($i),
            ])->id;
        }

        $first = $this->actingAs($this->cashier)->get(route('kasir.active-orders'));
        $first->assertOk();

        $firstPage = $first->inertiaProps('orders');
        $this->assertCount(25, $firstPage['data']);
        $this->assertNotNull($firstPage['next_page_url']);

        $newestFirst = array_reverse($ids);

        $firstIds = array_column($firstPage['data'], 'id');
        $this->assertSame(array_slice($newestFirst, 0, 25), $firstIds);

        $second = $this->get(route('kasir.active-orders', ['cursor' => $firstPage['next_cursor']]));
        $second->assertOk();

        $secondPage = $second->inertiaProps('orders');
        $this->assertCount(5, $secondPage['data']);
        $this->assertSame(array_slice($newestFirst, 25), array_column($secondPage['data'], 'id'));
        $this->assertSame([], array_intersect($firstIds, array_column($secondPage['data'], 'id')));
    }

    public function test_active_orders_query_count_does_not_grow_with_active_row_count(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->makeOrder();
        }

        // Pemanasan: request pertama juga menyiapkan state middleware/auth.
        $this->countQueriesForActiveOrders();
        $small = $this->countQueriesForActiveOrders();

        for ($i = 0; $i < 35; $i++) {
            $this->makeOrder();
        }

        $large = $this->countQueriesForActiveOrders();

        $this->assertLessThanOrEqual(12, $large, 'Daftar aktif harus memakai query terbatas.');
        $this->assertSame($small, $large, 'Jumlah query tidak boleh tumbuh mengikuti jumlah baris.');
    }

    public function test_receivable_page_size_defaults_to_25(): void
    {
        for ($i = 0; $i < 27; $i++) {
            $this->makeOrder(['status' => 'unpaid', 'payment_method' => 'pay_later']);
        }

        $this->actingAs($this->cashier)
            ->get(route('kasir.receivables.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 25)
                ->where('orders.per_page', 25)
                ->where('orders.current_page', 1)
            );

        $this->actingAs($this->cashier)
            ->get(route('kasir.receivables.index', ['page' => 2]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 2)
                ->where('orders.current_page', 2)
            );
    }

    public function test_cashier_history_page_size_defaults_to_25(): void
    {
        for ($i = 0; $i < 27; $i++) {
            $this->makeOrder(['status' => 'completed']);
        }

        $this->actingAs($this->cashier)
            ->get(route('kasir.order-history'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 25)
                ->where('orders.per_page', 25)
            );

        $this->actingAs($this->cashier)
            ->get(route('kasir.order-history', ['page' => 2]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('orders.data', 2));
    }

    public function test_pagination_indexes_exist(): void
    {
        $this->assertTrue(Schema::hasIndex('orders', 'orders_status_order_type_created_at_index'));
        $this->assertTrue(Schema::hasIndex('orders', 'orders_payment_method_status_created_at_index'));
    }

    private function countQueriesForActiveOrders(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $this->actingAs($this->cashier)
            ->get(route('kasir.active-orders'))
            ->assertOk();

        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
