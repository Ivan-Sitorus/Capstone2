<?php

namespace Tests\Feature\Payment;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\QrisStatus;
use App\Models\CafeTable;
use App\Models\Category;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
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

    private function getChoosePage(Order $order)
    {
        return $this->withSession([
            CustomerSession::ORDERS_KEY => [(string) $order->id],
        ])->get(route('customer.payment.choose', $order));
    }

    public function test_draft_qris_order_renders_the_upload_page_with_draft_status(): void
    {
        $order = $this->makeOrder([
            'status' => OrderStatus::Draft->value,
            'payment_method' => null,
        ]);

        $this->getQrisPage($order)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Payment/QrisUpload')
                ->where('order.id', $order->id)
                ->where('order.public_id', $order->public_id)
                ->where('order.status', OrderStatus::Draft->value)
            );

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Draft, $fresh->status);
        $this->assertNull($fresh->payment_method);
        $this->assertNull($fresh->qris_status);
    }

    public function test_choose_page_renders_for_draft_and_redirects_non_drafts_to_order_page(): void
    {
        $draft = $this->makeOrder([
            'status' => OrderStatus::Draft->value,
            'payment_method' => null,
        ]);

        $this->getChoosePage($draft)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Payment/Choose')
                ->where('order.id', $draft->id)
                ->where('order.public_id', $draft->public_id)
                ->where('qrisProofEnabled', true)
            );

        foreach ([
            OrderStatus::Submitted,
            OrderStatus::Pending,
            OrderStatus::Processing,
            OrderStatus::Completed,
            OrderStatus::Cancelled,
            OrderStatus::Unpaid,
        ] as $status) {
            $order = $this->makeOrder(['status' => $status->value]);

            $this->getChoosePage($order)
                ->assertRedirect(route('order.show', ['order' => $order->public_id]));
        }
    }

    public function test_accepted_pending_qris_order_redirects_to_the_status_page(): void
    {
        $order = $this->makeOrder([
            'status' => OrderStatus::Pending->value,
            'qris_status' => QrisStatus::Accepted->value,
        ]);

        $this->getQrisPage($order)
            ->assertRedirect(route('order.show', ['order' => $order->public_id]));
    }

    public function test_processing_and_completed_qris_orders_redirect_to_the_order_page(): void
    {
        foreach ([OrderStatus::Processing, OrderStatus::Completed] as $status) {
            $order = $this->makeOrder([
                'status' => $status->value,
                'qris_status' => QrisStatus::Accepted->value,
            ]);

            $this->getQrisPage($order)
                ->assertRedirect(route('order.show', ['order' => $order->public_id]));
        }
    }

    public function test_cancelled_expired_submitted_qris_order_redirects_to_status_with_rejection_note(): void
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
            ->assertRedirect(route('order.show', ['order' => $order->public_id]));

        $this->withSession([
            CustomerSession::ORDERS_KEY => [(string) $order->id],
        ])->get(route('order.show', ['order' => $order->public_id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Receipt/Show')
                ->where('order.status', OrderStatus::Cancelled->value)
                ->where('order.rejection_note', SubmittedOrderReaper::REJECTION_NOTE)
                ->where('isOwner', true)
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
                ->where('order.status', OrderStatus::Pending->value)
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
                ->where('order.status', OrderStatus::Submitted->value)
                ->where('rejectedMessage', 'Bukti kurang jelas.')
            );
    }

    public function test_status_page_payload_exposes_items_table_and_payment_state(): void
    {
        $table = CafeTable::create(['table_number' => 5]);
        $menu = Menu::create([
            'category_id' => Category::create(['name' => 'Kopi'])->id,
            'name' => 'Kopi Susu',
            'price' => 18000,
            'status' => 'active',
        ]);
        $order = $this->makeOrder([
            'status' => OrderStatus::Pending->value,
            'qris_status' => QrisStatus::Accepted->value,
            'table_id' => $table->id,
            'total_amount' => 36000,
        ]);

        OrderItem::create([
            'order_id' => $order->id,
            'menu_id' => $menu->id,
            'quantity' => 2,
            'unit_price' => 18000,
            'subtotal' => 36000,
        ]);

        $this->withSession([
            CustomerSession::ORDERS_KEY => [(string) $order->id],
        ])->get(route('order.show', ['order' => $order->public_id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Receipt/Show')
                ->where('order.id', $order->id)
                ->where('order.public_id', $order->public_id)
                ->where('order.status', OrderStatus::Pending->value)
                ->where('order.payment_method', 'qris')
                ->where('order.qris_status', QrisStatus::Accepted->value)
                ->where('order.rejection_note', null)
                ->where('order.table_number', 5)
                ->where('order.total_amount', 36000)
                ->where('order.items.0.name', 'Kopi Susu')
                ->where('order.items.0.quantity', 2)
                ->where('order.items.0.subtotal', 36000)
                ->where('isOwner', true)
                ->where('qrisProofEnabled', true)
                ->missing('order.phone')
            );
    }

    public function test_qris_proof_kill_switch_hides_proof_route_but_qris_payment_still_works(): void
    {
        config(['features.qris_proof' => false]);

        $order = $this->makeOrder([
            'status' => OrderStatus::Draft->value,
            'payment_method' => null,
        ]);

        $session = [CustomerSession::ORDERS_KEY => [(string) $order->id]];

        $this->withSession($session)
            ->get(route('customer.payment.choose', $order))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Payment/Choose')
                ->where('order.public_id', $order->public_id)
                ->where('qrisProofEnabled', false));

        $this->withSession($session)
            ->get(route('customer.payment.qris', $order))
            ->assertNotFound();

        $this->withSession($session)
            ->postJson(route('customer.payment.qris-init', $order))
            ->assertOk();

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Submitted, $fresh->status);
        $this->assertSame(PaymentMethod::Qris, $fresh->payment_method);

        $this->withSession($session)
            ->get(route('order.show', ['order' => $order->public_id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Receipt/Show')
                ->where('order.public_id', $order->public_id)
                ->where('qrisProofEnabled', false));
    }
}
