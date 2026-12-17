<?php

namespace Tests\Feature\Order;

use App\Actions\UploadQrisProofAction;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\QrisStatus;
use App\Enums\ReservationStatus;
use App\Exports\ProfitExport;
use App\Exports\SalesExport;
use App\Filament\Resources\OrderResource;
use App\Models\CafeTable;
use App\Models\Category;
use App\Models\Menu;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\DashboardService;
use App\Services\Orders\OrderStateMachine;
use App\Services\Orders\OrderTransitionException;
use App\Services\Orders\SubmittedOrderReaper;
use App\Services\Stock\MenuStockService;
use App\Support\CustomerSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

/**
 * Customer confirmation creates `submitted` (menunggu kasir). The cashier
 * must explicitly accept it into `pending` before it can be processed, and an
 * unaccepted order expires after the customer acceptance TTL.
 */
class SubmittedOrderLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function menu(): Menu
    {
        return Menu::create([
            'category_id' => Category::create(['name' => 'Kopi'])->id,
            'name' => 'Kopi Susu',
            'price' => 12000,
            'cost_price' => 7000,
            'status' => 'active',
        ]);
    }

    private function submittedOrder(array $overrides = []): Order
    {
        return Order::factory()->create(array_merge([
            'phone' => '081200000001',
            'status' => OrderStatus::Submitted->value,
            'order_type' => 'qr',
            'payment_method' => PaymentMethod::Cash->value,
            'total_amount' => 24000,
            'cashier_id' => null,
        ], $overrides));
    }

    public function test_full_happy_path_moves_through_every_state(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $order = Order::factory()->create([
            'phone' => '081200000001',
            'status' => OrderStatus::Draft->value,
            'order_type' => 'qr',
            'payment_method' => null,
            'total_amount' => 24000,
            'cashier_id' => null,
        ]);

        $this->withSession([CustomerSession::ORDERS_KEY => [(string) $order->id]])
            ->postJson(route('customer.payment.cash', $order))
            ->assertOk();

        $this->assertSame(OrderStatus::Submitted, $order->fresh()->status);
        $this->assertNull($order->fresh()->cashier_id);

        $this->actingAs($cashier)
            ->patchJson(route('kasir.order.update-status', $order), ['status' => 'processing'])
            ->assertStatus(409);

        $this->assertSame(OrderStatus::Submitted, $order->fresh()->status);

        $this->actingAs($cashier)
            ->patchJson(route('kasir.order.update-status', $order), ['status' => 'pending'])
            ->assertOk();

        $accepted = $order->fresh();
        $this->assertSame(OrderStatus::Pending, $accepted->status);
        $this->assertSame($cashier->id, $accepted->cashier_id);
        $this->assertNull($accepted->processed_at);

        $this->actingAs($cashier)
            ->patchJson(route('kasir.order.update-status', $order), ['status' => 'processing'])
            ->assertOk();

        $processing = $order->fresh();
        $this->assertSame(OrderStatus::Processing, $processing->status);
        $this->assertNotNull($processing->processed_at);

        $this->actingAs($cashier)
            ->patchJson(route('kasir.order.update-status', $order), ['status' => 'completed'])
            ->assertOk();

        $completed = $order->fresh();
        $this->assertSame(OrderStatus::Completed, $completed->status);
        $this->assertNotNull($completed->completed_at);
    }

    public function test_customer_history_shows_submitted_and_still_hides_drafts(): void
    {
        $draft = Order::factory()->create([
            'phone' => '081200000001',
            'status' => OrderStatus::Draft->value,
            'order_type' => 'qr',
            'payment_method' => null,
            'cashier_id' => null,
        ]);
        $submitted = $this->submittedOrder();

        $this->withSession([CustomerSession::PHONE_KEY => '081200000001'])
            ->get(route('customer.history'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/History/Index')
                ->has('orders.data', 1)
                ->where('orders.total', 1)
                ->where('orders.data.0.id', $submitted->id)
                ->where('orders.data.0.status', OrderStatus::Submitted->value)
            );

        $this->assertNotSame($draft->id, $submitted->id);
    }

    public function test_customer_status_and_qris_pages_render_for_a_submitted_order(): void
    {
        $table = CafeTable::create(['table_number' => 4]);
        $menu = $this->menu();
        $submitted = $this->submittedOrder([
            'payment_method' => PaymentMethod::Qris->value,
            'table_id' => $table->id,
            'total_amount' => 12000,
        ]);
        OrderItem::create([
            'order_id' => $submitted->id,
            'menu_id' => $menu->id,
            'quantity' => 1,
            'unit_price' => 12000,
            'subtotal' => 12000,
        ]);
        $session = [
            CustomerSession::PHONE_KEY => '081200000001',
            CustomerSession::ORDERS_KEY => [(string) $submitted->id],
        ];

        $this->withSession($session)
            ->get(route('order.show', ['order' => $submitted->public_id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Receipt/Show')
                ->where('order.status', OrderStatus::Submitted->value)
                ->where('order.qris_status', null)
                ->where('order.rejection_note', null)
                ->where('order.table_number', 4)
                ->where('order.items.0.name', 'Kopi Susu')
                ->where('order.items.0.quantity', 1)
                ->where('order.items.0.subtotal', 12000)
                ->where('isOwner', true)
                ->where('qrisProofEnabled', true)
                ->where('whatsappShareEnabled', true)
                ->missing('order.phone')
            );

        $this->withSession($session)
            ->get(route('customer.payment.choose', $submitted))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Payment/Choose')
                ->where('order.public_id', $submitted->public_id)
                ->where('qrisProofEnabled', true)
            );

        $this->withSession($session)
            ->get(route('customer.payment.qris', $submitted))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Customer/Payment/QrisUpload'));
    }

    public function test_expired_submitted_cash_order_cannot_be_accepted_over_http(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $menu = $this->menu();
        $order = $this->submittedOrder();

        $reservation = StockReservation::create([
            'order_id' => $order->id,
            'menu_id' => $menu->id,
            'quantity' => 1,
            'status' => ReservationStatus::Active->value,
            'expires_at' => now()->addMinutes(30),
        ]);

        DB::table('orders')->where('id', $order->id)->update([
            'updated_at' => now()->subMinutes(SubmittedOrderReaper::ttlMinutes() + 1)->toDateTimeString(),
        ]);

        $this->actingAs($cashier)
            ->patchJson(route('kasir.order.update-status', $order), ['status' => 'pending'])
            ->assertStatus(409)
            ->assertJson(['message' => 'Pesanan sudah kedaluwarsa.']);

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Submitted, $fresh->status);
        $this->assertNull($fresh->cashier_id);
        $this->assertSame(ReservationStatus::Active, $reservation->fresh()->status);
    }

    public function test_expired_submitted_qris_order_cannot_be_accepted_over_http(): void
    {
        Storage::fake(UploadQrisProofAction::disk());
        Storage::disk(UploadQrisProofAction::disk())->put('qris-proofs/proof.png', 'proof');

        $cashier = User::factory()->create(['role' => 'cashier']);
        $menu = $this->menu();
        $order = $this->submittedOrder([
            'payment_method' => PaymentMethod::Qris->value,
            'qris_status' => QrisStatus::ProofSubmitted->value,
            'payment_proof' => 'qris-proofs/proof.png',
        ]);

        $reservation = StockReservation::create([
            'order_id' => $order->id,
            'menu_id' => $menu->id,
            'quantity' => 1,
            'status' => ReservationStatus::Active->value,
            'expires_at' => now()->addMinutes(30),
        ]);

        DB::table('orders')->where('id', $order->id)->update([
            'updated_at' => now()->subMinutes(SubmittedOrderReaper::ttlMinutes() + 1)->toDateTimeString(),
        ]);

        $this->actingAs($cashier)
            ->postJson(route('kasir.order.qris.accept', $order))
            ->assertStatus(409)
            ->assertJson(['message' => 'Pesanan sudah kedaluwarsa.']);

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Submitted, $fresh->status);
        $this->assertNull($fresh->cashier_id);
        $this->assertSame(QrisStatus::ProofSubmitted, $fresh->qris_status);
        $this->assertSame('qris-proofs/proof.png', $fresh->payment_proof);
        Storage::disk(UploadQrisProofAction::disk())->assertExists('qris-proofs/proof.png');
        $this->assertSame(ReservationStatus::Active, $reservation->fresh()->status);
    }

    public function test_cashier_reads_reap_stale_submitted_orders_without_a_scheduler(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $menu = $this->menu();

        $stale = $this->submittedOrder();
        $staleReservation = StockReservation::create([
            'order_id' => $stale->id,
            'menu_id' => $menu->id,
            'quantity' => 1,
            'status' => ReservationStatus::Active->value,
            'expires_at' => now()->addMinutes(30),
        ]);

        $fresh = $this->submittedOrder();
        $freshReservation = StockReservation::create([
            'order_id' => $fresh->id,
            'menu_id' => $menu->id,
            'quantity' => 1,
            'status' => ReservationStatus::Active->value,
            'expires_at' => now()->addMinutes(30),
        ]);

        DB::table('orders')->where('id', $stale->id)->update([
            'updated_at' => now()->subMinutes(SubmittedOrderReaper::ttlMinutes() + 1)->toDateTimeString(),
        ]);

        $this->actingAs($cashier)
            ->get(route('kasir.active-orders'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cashier/ActiveOrders')
                ->has('orders.data', 1)
                ->where('orders.data.0.id', $fresh->id)
                ->where('counts.all', 1)
                ->where('counts.pending', 1)
            );

        $cancelled = $stale->fresh();
        $this->assertSame(OrderStatus::Cancelled, $cancelled->status);
        $this->assertSame(SubmittedOrderReaper::REJECTION_NOTE, $cancelled->rejection_note);
        $this->assertNotNull($cancelled->cancelled_at);
        $this->assertSame(ReservationStatus::Released, $staleReservation->fresh()->status);
        $this->assertSame('expired', $staleReservation->fresh()->release_reason);

        $this->assertSame(OrderStatus::Submitted, $fresh->fresh()->status);
        $this->assertSame(ReservationStatus::Active, $freshReservation->fresh()->status);

        // Endpoint hitung badge juga menjalankan reaper yang sama.
        $staleViaCount = $this->submittedOrder();
        DB::table('orders')->where('id', $staleViaCount->id)->update([
            'updated_at' => now()->subMinutes(SubmittedOrderReaper::ttlMinutes() + 1)->toDateTimeString(),
        ]);

        $this->actingAs($cashier)
            ->getJson(route('kasir.pending-count'))
            ->assertOk()
            ->assertJson(['count' => 1]);

        $this->assertSame(OrderStatus::Cancelled, $staleViaCount->fresh()->status);
        $this->assertSame(OrderStatus::Submitted, $fresh->fresh()->status);
    }

    public function test_submitted_reaper_cancels_stale_orders_and_releases_reservations(): void
    {
        $menu = $this->menu();
        $stale = $this->submittedOrder();

        StockReservation::create([
            'order_id' => $stale->id,
            'menu_id' => $menu->id,
            'quantity' => 2,
            'status' => ReservationStatus::Active->value,
            'expires_at' => now()->addMinutes(30),
        ]);

        $this->travel(SubmittedOrderReaper::ttlMinutes() + 1)->minutes();

        $freshSubmitted = $this->submittedOrder();
        $oldPending = Order::factory()->create([
            'order_type' => 'qr',
            'status' => OrderStatus::Pending->value,
            'payment_method' => PaymentMethod::Cash->value,
            'created_at' => now()->subHour(),
            'updated_at' => now()->subHour(),
        ]);

        $this->assertSame(1, app(SubmittedOrderReaper::class)->reapDue());

        $cancelled = $stale->fresh();
        $this->assertSame(OrderStatus::Cancelled, $cancelled->status);
        $this->assertSame(SubmittedOrderReaper::REJECTION_NOTE, $cancelled->rejection_note);
        $this->assertNotNull($cancelled->cancelled_at);

        $this->assertDatabaseHas('stock_reservations', [
            'order_id' => $stale->id,
            'status' => ReservationStatus::Released->value,
            'release_reason' => 'expired',
        ]);
        $this->assertSame(OrderStatus::Submitted, $freshSubmitted->fresh()->status);
        $this->assertSame(OrderStatus::Pending, $oldPending->fresh()->status);
    }

    public function test_submitted_reaper_runs_from_opportunistic_hooks_and_command(): void
    {
        $viaMenuRead = $this->submittedOrder();
        $this->travel(SubmittedOrderReaper::ttlMinutes() + 1)->minutes();

        app(MenuStockService::class)->decorateCategoriesWithAvailability(collect());
        $this->assertSame(OrderStatus::Cancelled, $viaMenuRead->fresh()->status);

        $viaCommand = $this->submittedOrder();
        $this->travel(SubmittedOrderReaper::ttlMinutes() + 1)->minutes();

        $this->artisan('stock:release-expired-reservations')->assertSuccessful();
        $this->assertSame(OrderStatus::Cancelled, $viaCommand->fresh()->status);
    }

    public function test_cashier_request_reaps_at_most_once_per_request(): void
    {
        config(['stock.opportunistic_release.limit' => 1]);

        $cashier = User::factory()->create(['role' => 'cashier']);
        $first = $this->submittedOrder();
        $second = $this->submittedOrder();

        DB::table('orders')->whereIn('id', [$first->id, $second->id])->update([
            'updated_at' => now()->subMinutes(SubmittedOrderReaper::ttlMinutes() + 1)->toDateTimeString(),
        ]);

        $dueIds = Order::query()
            ->whereIn('id', [$first->id, $second->id])
            ->orderBy('id')
            ->pluck('id')
            ->all();

        // Satu request (termasuk render Inertia + shared pendingOrderCount)
        // hanya menjalankan reaper sekali (limit 1), jadi order kedua tetap
        // submitted sampai request berikutnya.
        $this->actingAs($cashier)
            ->get(route('kasir.active-orders'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cashier/ActiveOrders')
                ->has('orders.data', 1)
                ->where('orders.data.0.id', $dueIds[1])
            );

        $this->assertSame(OrderStatus::Cancelled, Order::findOrFail($dueIds[0])->status);
        $this->assertSame(OrderStatus::Submitted, Order::findOrFail($dueIds[1])->status);

        // Request berikutnya menjalankan reaper lagi dan memproses sisa antrean.
        $this->actingAs($cashier)
            ->getJson(route('kasir.pending-count'))
            ->assertOk()
            ->assertJson(['count' => 0]);

        $this->assertSame(OrderStatus::Cancelled, Order::findOrFail($dueIds[1])->status);
    }

    public function test_disabled_opportunistic_reaper_leaves_orders_for_a_later_request(): void
    {
        config([
            'stock.opportunistic_release.enabled' => false,
            'stock.opportunistic_release.limit' => 1,
        ]);

        $cashier = User::factory()->create(['role' => 'cashier']);
        $order = $this->submittedOrder();
        DB::table('orders')->where('id', $order->id)->update([
            'updated_at' => now()->subMinutes(SubmittedOrderReaper::ttlMinutes() + 1)->toDateTimeString(),
        ]);

        $this->actingAs($cashier)
            ->getJson(route('kasir.pending-count'))
            ->assertOk()
            ->assertJson(['count' => 1]);

        $this->assertSame(OrderStatus::Submitted, $order->fresh()->status);

        config(['stock.opportunistic_release.enabled' => true]);

        $this->actingAs($cashier)
            ->getJson(route('kasir.pending-count'))
            ->assertOk()
            ->assertJson(['count' => 0]);

        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
    }

    public function test_conditional_accept_loses_to_cancel_and_reaper_never_overwrites_accept(): void
    {
        $cashier = User::factory()->create(['role' => 'cashier']);
        $order = $this->submittedOrder();
        $stale = Order::findOrFail($order->id);

        // Reaper/kasir lain membatalkan lebih dulu setelah model ini dibaca.
        DB::table('orders')->where('id', $order->id)->update([
            'status' => OrderStatus::Cancelled->value,
            'rejection_note' => SubmittedOrderReaper::REJECTION_NOTE,
            'cancelled_at' => now(),
        ]);

        try {
            app(OrderStateMachine::class)->acceptSubmitted($stale, $cashier->id);
            $this->fail('Accept seharusnya kalah terhadap pembatalan yang lebih dulu.');
        } catch (OrderTransitionException $e) {
            $this->assertSame('Pesanan sudah diterima oleh kasir lain.', $e->getMessage());
        }

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Cancelled, $fresh->status);
        $this->assertSame(SubmittedOrderReaper::REJECTION_NOTE, $fresh->rejection_note);

        // Kebalikannya: accept menang lebih dulu; reaper tidak boleh
        // membatalkan order yang sudah pending meski timestamp-nya tua.
        $accepted = $this->submittedOrder();
        DB::table('orders')->where('id', $accepted->id)->update([
            'status' => OrderStatus::Pending->value,
            'cashier_id' => $cashier->id,
            'updated_at' => now()->subHours(2),
        ]);

        $this->assertSame(0, app(SubmittedOrderReaper::class)->reapDue());
        $this->assertSame(OrderStatus::Pending, $accepted->fresh()->status);
    }

    public function test_submitted_orders_are_excluded_from_sales_and_profit_exports(): void
    {
        $menu = $this->menu();

        $completed = Order::factory()->create([
            'order_code' => 'ORD-SUBMITTED-EXP-1',
            'status' => OrderStatus::Completed->value,
            'order_type' => 'cashier',
            'payment_method' => PaymentMethod::Cash->value,
            'total_amount' => 18000,
        ]);
        $completed->created_at = Carbon::parse('2026-10-15 10:30:00');
        $completed->saveQuietly();
        OrderItem::create([
            'order_id' => $completed->id,
            'menu_id' => $menu->id,
            'quantity' => 1,
            'unit_price' => 20000,
            'cost_price' => 8000,
            'subtotal' => 20000,
        ]);

        $submitted = Order::factory()->create([
            'order_code' => 'ORD-SUBMITTED-EXP-2',
            'status' => OrderStatus::Submitted->value,
            'order_type' => 'qr',
            'payment_method' => PaymentMethod::Cash->value,
            'total_amount' => 99000,
            'cashier_id' => null,
        ]);
        $submitted->created_at = Carbon::parse('2026-10-15 11:00:00');
        $submitted->saveQuietly();
        OrderItem::create([
            'order_id' => $submitted->id,
            'menu_id' => $menu->id,
            'quantity' => 1,
            'unit_price' => 99000,
            'cost_price' => 1000,
            'subtotal' => 99000,
        ]);

        $this->assertSame(2, (new SalesExport)->countRows('2026-10-01', '2026-10-31'));

        $salesPath = tempnam(sys_get_temp_dir(), 'submitted_sales_').'.xlsx';
        $profitPath = tempnam(sys_get_temp_dir(), 'submitted_profit_').'.xlsx';

        try {
            (new SalesExport)->export($salesPath, '2026-10-01', '2026-10-31');
            $salesSheets = $this->readSheets($salesPath);
            $codes = array_column(array_slice($salesSheets['Penjualan'], 1), 1);
            $this->assertSame(['ORD-SUBMITTED-EXP-1'], $codes);
            $this->assertSame(
                ['ORD-SUBMITTED-EXP-1'],
                array_values(array_unique(array_column(array_slice($salesSheets['Item Pesanan'], 1), 0))),
            );

            (new ProfitExport)->export($profitPath, '2026-10-01', '2026-10-31');
            $profitSheets = $this->readSheets($profitPath);
            $profitRows = array_slice($profitSheets['2026-10'], 1);
            $this->assertCount(1, $profitRows);
            $this->assertSame(1, (int) $profitRows[0][1]);
            $this->assertSame(20000, (int) $profitRows[0][2]);
        } finally {
            @unlink($salesPath);
            @unlink($profitPath);
        }
    }

    public function test_dashboard_counts_submitted_as_pending_but_not_as_revenue(): void
    {
        $completed = Order::factory()->create([
            'status' => OrderStatus::Completed->value,
            'payment_method' => PaymentMethod::Cash->value,
            'total_amount' => 18000,
            'created_at' => now(),
        ]);
        $this->assertNotNull($completed);

        $this->submittedOrder(['payment_method' => PaymentMethod::Cash->value, 'created_at' => now()]);
        $this->submittedOrder(['payment_method' => PaymentMethod::Qris->value, 'created_at' => now()]);

        $stats = app(DashboardService::class)->getTodayStats();

        $this->assertSame(18000.0, (float) $stats->total_penjualan);
        $this->assertSame(1, (int) $stats->jumlah_transaksi);
        $this->assertSame(1, (int) $stats->cash_pending);
        $this->assertSame(1, (int) $stats->qris_pending);
    }

    public function test_submitted_status_presentation_is_readable(): void
    {
        $this->assertSame('Menunggu Kasir', OrderStatus::Submitted->label());
        $this->assertSame('warning', OrderStatus::Submitted->color());
        $this->assertSame('warning', OrderResource::getStatusColor(OrderStatus::Submitted->value));
        $this->assertSame('Menunggu Kasir', OrderResource::getStatusLabel(OrderStatus::Submitted->value));
    }

    /**
     * @return array<string, list<list<mixed>>>
     */
    private function readSheets(string $path): array
    {
        $reader = new Reader;
        $reader->open($path);

        $sheets = [];

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $rows = [];

                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = array_map(fn ($cell) => $cell->getValue(), $row->getCells());
                }

                $sheets[$sheet->getName()] = $rows;
            }
        } finally {
            $reader->close();
        }

        return $sheets;
    }
}
