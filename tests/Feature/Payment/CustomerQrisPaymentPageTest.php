<?php

namespace Tests\Feature\Payment;

use App\Enums\OrderStatus;
use App\Enums\QrisStatus;
use App\Models\Order;
use App\Services\Orders\SubmittedOrderReaper;
use App\Support\CustomerSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CustomerQrisPaymentPageTest extends TestCase
{
    use RefreshDatabase;

    private function makeOrder(array $overrides = []): Order
    {
        return Order::factory()->create(array_merge([
            'phone' => null,
            'order_type' => 'qr',
            'payment_method' => 'qris',
            'payment_proof' => null,
            'rejection_note' => null,
            'qris_status' => null,
            'cashier_id' => null,
        ], $overrides));
    }

    private function getQrisPage(Order $order)
    {
        return $this->withSession([
            CustomerSession::ORDERS_KEY => [(string) $order->id],
        ])->get(route('customer.payment.qris', $order));
    }

    public function test_accepted_pending_qris_order_renders_the_status_page(): void
    {
        $order = $this->makeOrder([
            'status' => OrderStatus::Pending->value,
            'qris_status' => QrisStatus::Accepted->value,
        ]);

        $this->getQrisPage($order)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Payment/QrisStatus')
                ->where('order.id', $order->id)
                ->where('order.status', OrderStatus::Pending->value)
            );
    }

    public function test_processing_and_completed_qris_orders_render_the_status_page(): void
    {
        foreach ([OrderStatus::Processing, OrderStatus::Completed] as $status) {
            $order = $this->makeOrder([
                'status' => $status->value,
                'qris_status' => QrisStatus::Accepted->value,
            ]);

            $this->getQrisPage($order)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('Customer/Payment/QrisStatus')
                    ->where('order.status', $status->value)
                );
        }
    }

    public function test_cancelled_expired_submitted_qris_order_renders_status_with_rejection_note(): void
    {
        $order = $this->makeOrder([
            'status' => OrderStatus::Submitted->value,
        ]);

        DB::table('orders')->where('id', $order->id)->update([
            'updated_at' => now()->subMinutes(SubmittedOrderReaper::ttlMinutes() + 1)->toDateTimeString(),
        ]);

        $this->assertSame(1, app(SubmittedOrderReaper::class)->reapDue());
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);

        $this->getQrisPage($order)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Payment/QrisStatus')
                ->where('order.status', OrderStatus::Cancelled->value)
                ->where('order.rejection_note', SubmittedOrderReaper::REJECTION_NOTE)
            );
    }

    public function test_pending_unaccepted_qris_order_still_renders_the_upload_page(): void
    {
        $order = $this->makeOrder([
            'status' => OrderStatus::Pending->value,
            'qris_status' => null,
        ]);

        $this->getQrisPage($order)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Payment/QrisUpload')
                ->where('order.id', $order->id)
            );
    }

    public function test_rejected_submitted_qris_order_still_renders_upload_with_rejection_message(): void
    {
        $order = $this->makeOrder([
            'status' => OrderStatus::Submitted->value,
            'qris_status' => QrisStatus::Rejected->value,
            'rejection_note' => 'Bukti kurang jelas.',
        ]);

        $this->getQrisPage($order)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Payment/QrisUpload')
                ->where('rejectedMessage', 'Bukti kurang jelas.')
            );
    }
}
