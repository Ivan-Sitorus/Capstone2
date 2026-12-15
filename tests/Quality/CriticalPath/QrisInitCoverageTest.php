<?php

declare(strict_types=1);

namespace Tests\Quality\CriticalPath;

use App\Models\Order;
use App\Models\Setting;
use App\Support\CustomerSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Closes the A4/P11-04 gap: `customer.payment.qris-init` and
 * App\Actions\ChooseQrisAction had zero behaviour tests.
 */
final class QrisInitCoverageTest extends TestCase
{
    use RefreshDatabase;

    public function test_draft_customer_order_selects_qris_and_receives_cached_settings(): void
    {
        Cache::flush();
        Setting::set('qris_image', 'qris/test.png');
        Setting::set('qris_name', 'QRIS MinePOS');

        $order = Order::factory()->create([
            'phone' => '081200000001',
            'status' => 'draft',
            'payment_method' => null,
            'total_amount' => 42000,
            'cashier_id' => null,
        ]);

        $response = $this->withSession([CustomerSession::PHONE_KEY => '081200000001'])
            ->postJson(route('customer.payment.qris-init', $order));

        $response->assertOk()
            ->assertJsonPath('qris_name', 'QRIS MinePOS')
            ->assertJsonPath('total_amount', 42000)
            ->assertJsonPath('qris_image', asset('storage/qris/test.png'));

        $fresh = $order->fresh();
        self::assertSame('qris', $fresh->payment_method->value);
        self::assertSame('submitted', $fresh->status->value);
        self::assertNull($fresh->cashier_id);
        self::assertTrue(Cache::has('qris_settings'));
    }

    public function test_non_draft_order_is_rejected_without_changing_payment_method(): void
    {
        $order = Order::factory()->create([
            'phone' => '081200000001',
            'status' => 'processing',
            'payment_method' => 'cash',
            'cashier_id' => null,
        ]);

        $this->withSession([CustomerSession::PHONE_KEY => '081200000001'])
            ->postJson(route('customer.payment.qris-init', $order))
            ->assertStatus(409)
            ->assertJsonPath('message', 'Status pesanan tidak valid.');

        self::assertSame('cash', $order->fresh()->payment_method->value);
        self::assertSame('processing', $order->fresh()->status->value);
    }
}
