<?php

namespace Tests\Feature\Customer;

use App\Enums\OrderStatus;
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
                ->where('orders.data.0.receipt_url', url('/pesanan/'.$order->public_id))
                ->where('filters.status', 'all')
            );
    }

    public function test_status_filter_pending_includes_submitted_and_pending_across_pages(): void
    {
        config(['limits.customer_history_per_page' => 2]);

        $base = now();
        $make = fn (string $status, int $minutesAgo): Order => $this->makeOrder([
            'status' => $status,
            'created_at' => $base->copy()->subMinutes($minutesAgo),
            'updated_at' => $base->copy()->subMinutes($minutesAgo),
        ]);

        $submitted1 = $make(OrderStatus::Submitted->value, 0);
        $pending1 = $make(OrderStatus::Pending->value, 1);
        $make(OrderStatus::Processing->value, 2);
        $submitted2 = $make(OrderStatus::Submitted->value, 3);
        $pending2 = $make(OrderStatus::Pending->value, 4);
        $make(OrderStatus::Completed->value, 5);
        $make(OrderStatus::Draft->value, 6);

        $first = $this->withSession([CustomerSession::PHONE_KEY => self::PHONE])
            ->get(route('customer.history', ['status' => 'pending']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/History/Index')
                ->where('filters.status', 'pending')
                ->has('orders.data', 2)
                ->where('orders.current_page', 1)
                ->where('orders.last_page', 2)
                ->where('orders.total', 4)
                ->where('orders.data.0.id', $submitted1->id)
                ->where('orders.data.1.id', $pending1->id)
            );

        $paginator = $first->inertiaProps('orders');
        $query = [];
        parse_str((string) parse_url($paginator['next_page_url'], PHP_URL_QUERY), $query);

        $this->assertSame('pending', $query['status'] ?? null);
        $this->assertSame('2', $query['page'] ?? null);

        $this->withSession([CustomerSession::PHONE_KEY => self::PHONE])
            ->get(route('customer.history', ['status' => 'pending', 'page' => 2]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.status', 'pending')
                ->has('orders.data', 2)
                ->where('orders.current_page', 2)
                ->where('orders.total', 4)
                ->where('orders.data.0.id', $submitted2->id)
                ->where('orders.data.1.id', $pending2->id)
            );
    }

    public function test_status_filter_processing_completed_and_all(): void
    {
        $base = now();
        $make = fn (string $status, int $minutesAgo): Order => $this->makeOrder([
            'status' => $status,
            'created_at' => $base->copy()->subMinutes($minutesAgo),
            'updated_at' => $base->copy()->subMinutes($minutesAgo),
        ]);

        $processing = $make(OrderStatus::Processing->value, 0);
        $completed = $make(OrderStatus::Completed->value, 1);
        $submitted = $make(OrderStatus::Submitted->value, 2);
        $pending = $make(OrderStatus::Pending->value, 3);
        $make(OrderStatus::Draft->value, 4);

        $this->withSession([CustomerSession::PHONE_KEY => self::PHONE])
            ->get(route('customer.history', ['status' => 'processing']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.status', 'processing')
                ->where('orders.total', 1)
                ->where('orders.data.0.id', $processing->id)
            );

        $this->withSession([CustomerSession::PHONE_KEY => self::PHONE])
            ->get(route('customer.history', ['status' => 'completed']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.status', 'completed')
                ->where('orders.total', 1)
                ->where('orders.data.0.id', $completed->id)
            );

        $this->withSession([CustomerSession::PHONE_KEY => self::PHONE])
            ->get(route('customer.history', ['status' => 'all']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.status', 'all')
                ->where('orders.total', 4)
                ->where('orders.data.0.id', $processing->id)
                ->where('orders.data.1.id', $completed->id)
                ->where('orders.data.2.id', $submitted->id)
                ->where('orders.data.3.id', $pending->id)
            );

        $this->withSession([CustomerSession::PHONE_KEY => self::PHONE])
            ->get(route('customer.history'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.status', 'all')
                ->where('orders.total', 4)
            );
    }

    public function test_status_filter_rejects_an_unknown_status(): void
    {
        $this->withSession([CustomerSession::PHONE_KEY => self::PHONE])
            ->getJson(route('customer.history', ['status' => 'archived']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    }
}
