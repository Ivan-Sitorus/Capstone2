<?php

namespace Tests\Feature\Order;

use App\Models\Order;
use App\Services\DashboardService;
use App\Services\Orders\ActiveOrderQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ActiveOrderQueryTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_query_uses_the_same_cashier_visibility_as_the_dashboard_count(): void
    {
        $cashier = Order::factory()->create([
            'order_type' => 'cashier',
            'payment_method' => 'pay_later',
            'status' => 'unpaid',
            'total_amount' => 50000,
        ]);

        $qrCash = Order::factory()->create([
            'order_type' => 'qr',
            'payment_method' => 'cash',
            'status' => 'pending',
        ]);

        $qrQris = Order::factory()->create([
            'order_type' => 'qr',
            'payment_method' => 'qris',
            'status' => 'processing',
        ]);

        $qrPayLater = Order::factory()->create([
            'order_type' => 'qr',
            'payment_method' => 'pay_later',
            'status' => 'pending',
        ]);

        $completed = Order::factory()->create([
            'order_type' => 'cashier',
            'status' => 'completed',
        ]);

        $cancelled = Order::factory()->create([
            'order_type' => 'qr',
            'payment_method' => 'cash',
            'status' => 'cancelled',
        ]);

        $query = app(ActiveOrderQuery::class);
        $ids = $query->query()->pluck('id')->all();

        $this->assertContains($cashier->id, $ids);
        $this->assertContains($qrCash->id, $ids);
        $this->assertContains($qrQris->id, $ids);
        $this->assertNotContains($qrPayLater->id, $ids);
        $this->assertNotContains($completed->id, $ids);
        $this->assertNotContains($cancelled->id, $ids);

        $this->assertSame(
            ['all' => 3, 'pending' => 1, 'processing' => 1, 'unpaid' => 1, 'belum_bayar' => 1],
            $query->aggregateCounts(),
        );

        $this->assertSame(3, app(DashboardService::class)->getActiveOrdersCount());
    }
}
