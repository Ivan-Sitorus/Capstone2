<?php

namespace Tests\Feature\Customer;

use App\Models\Order;
use App\Support\CustomerSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CustomerHistoryPaginationTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '081200000123';

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeOrder(array $attributes = []): Order
    {
        return Order::factory()->create(array_merge([
            'phone' => self::PHONE,
            'status' => 'pending',
            'payment_method' => 'cash',
        ], $attributes));
    }

    /**
     * @return list<int>
     */
    private function makeNewestFirstOrders(int $count): array
    {
        $base = now();
        $ids = [];

        for ($i = 0; $i < $count; $i++) {
            $ids[] = $this->makeOrder([
                'created_at' => $base->copy()->subMinutes($i),
                'updated_at' => $base->copy()->subMinutes($i),
            ])->id;
        }

        return $ids;
    }

    public function test_customer_history_returns_the_first_page_of_newest_orders_with_total(): void
    {
        $ids = $this->makeNewestFirstOrders(30);

        $this->withSession([CustomerSession::PHONE_KEY => self::PHONE])
            ->get(route('customer.history'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/History/Index')
                ->has('orders.data', 10)
                ->where('orders.current_page', 1)
                ->where('orders.last_page', 3)
                ->where('orders.per_page', 10)
                ->where('orders.total', 30)
                ->where('orders.data.0.id', $ids[0])
                ->where('orders.data.9.id', $ids[9])
            );
    }

    public function test_customer_history_second_page_returns_the_next_orders(): void
    {
        $ids = $this->makeNewestFirstOrders(30);

        $this->withSession([CustomerSession::PHONE_KEY => self::PHONE])
            ->get(route('customer.history', ['page' => 2]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/History/Index')
                ->has('orders.data', 10)
                ->where('orders.current_page', 2)
                ->where('orders.last_page', 3)
                ->where('orders.total', 30)
                ->where('orders.data.0.id', $ids[10])
                ->where('orders.data.9.id', $ids[19])
            );
    }

    public function test_customer_history_honours_configured_page_size(): void
    {
        config(['limits.customer_history_per_page' => 4]);

        $this->makeNewestFirstOrders(6);

        $this->withSession([CustomerSession::PHONE_KEY => self::PHONE])
            ->get(route('customer.history'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 4)
                ->where('orders.per_page', 4)
                ->where('orders.total', 6)
            );

        $this->withSession([CustomerSession::PHONE_KEY => self::PHONE])
            ->get(route('customer.history', ['page' => 2]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 2)
                ->where('orders.current_page', 2)
            );
    }

    public function test_customer_history_page_links_preserve_date_filters(): void
    {
        $this->makeNewestFirstOrders(14);

        $response = $this->withSession([CustomerSession::PHONE_KEY => self::PHONE])
            ->get(route('customer.history', ['from' => now()->toDateString()]));

        $response->assertOk();

        $paginator = $response->inertiaProps('orders');
        $query = [];
        parse_str((string) parse_url($paginator['next_page_url'], PHP_URL_QUERY), $query);

        $this->assertSame(now()->toDateString(), $query['from'] ?? null);
        $this->assertSame('2', $query['page'] ?? null);
    }

    public function test_customer_history_rows_expose_receipt_url(): void
    {
        $order = $this->makeOrder();

        $this->withSession([CustomerSession::PHONE_KEY => self::PHONE])
            ->get(route('customer.history'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/History/Index')
                ->where('orders.data.0.id', $order->id)
                ->where('orders.data.0.receipt_url', $order->receipt_url)
            );
    }
}
