<?php

namespace Tests\Feature\Order;

use App\Actions\ChooseCashAction;
use App\Actions\ChooseQrisAction;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\QrisStatus;
use App\Enums\ReservationStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Exports\ProfitExport;
use App\Exports\SalesExport;
use App\Filament\Resources\OrderResource;
use App\Filament\Widgets\PenjualanChartWidget;
use App\Models\CafeTable;
use App\Models\Category;
use App\Models\Ingredient;
use App\Models\IngredientBatch;
use App\Models\Menu;
use App\Models\MenuIngredient;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\StockReservation;
use App\Models\User;
use App\Services\DashboardService;
use App\Services\Orders\ActiveOrderQuery;
use App\Services\Orders\DraftOrderReaper;
use App\Services\Orders\OrderStateMachine;
use App\Services\Orders\OrderTransitionException;
use App\Services\Stock\MenuStockService;
use App\Support\BusinessTime;
use App\Support\CustomerSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use OpenSpout\Reader\XLSX\Reader;
use ReflectionMethod;
use Tests\TestCase;

class DraftOrderFlowTest extends TestCase
{
    use RefreshDatabase;

    private function makeTable(): CafeTable
    {
        return CafeTable::create(['table_number' => 1]);
    }

    private function makeMenu(int $servings = 5, string $name = 'Kopi Susu'): Menu
    {
        $menu = Menu::create([
            'category_id' => Category::create(['name' => 'Kopi'])->id,
            'name' => $name,
            'price' => 12000,
            'cost_price' => 7000,
            'status' => 'active',
        ]);

        $ingredient = Ingredient::factory()->create([
            'name' => $name.' Bahan',
            'unit' => 'gram',
            'batch_mode' => 'fefo',
        ]);

        IngredientBatch::factory()->create([
            'ingredient_id' => $ingredient->id,
            'quantity' => $servings,
            'expiry_date' => null,
            'payment_status' => 'unpaid',
        ]);

        MenuIngredient::create([
            'menu_id' => $menu->id,
            'ingredient_id' => $ingredient->id,
            'quantity_used' => 1,
            'unit' => 'gram',
        ]);

        return $menu;
    }

    private function payload(CafeTable $table, Menu $menu, int $quantity = 1): array
    {
        return [
            'customer_name' => 'Budi',
            'phone' => '081200000001',
            'table_code' => $table->short_code,
            'items' => [['menu_id' => $menu->id, 'quantity' => $quantity]],
        ];
    }

    private function draftOrder(array $overrides = []): Order
    {
        return Order::factory()->create(array_merge([
            'phone' => '081200000001',
            'status' => OrderStatus::Draft->value,
            'order_type' => 'qr',
            'payment_method' => null,
            'total_amount' => 24000,
            'cashier_id' => null,
        ], $overrides));
    }

    private function availability(Menu $menu): int|float|null
    {
        return app(MenuStockService::class)
            ->availableServingsForMenus([$menu->id])[$menu->id] ?? null;
    }

    // ── Commit point ────────────────────────────────────────────────────

    public function test_store_creates_a_draft_order_with_items_and_stock_reservation(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenu(5);

        $response = $this->postJson(route('customer.order.store'), $this->payload($table, $menu, 2));

        $response->assertCreated();

        $order = Order::query()->sole();
        $this->assertSame(OrderStatus::Draft, $order->status);
        $this->assertNull($order->payment_method);
        $this->assertSame(24000, $order->total_amount);
        $this->assertSame('Budi', $order->customer_name);
        $this->assertSame(1, $order->items()->count());

        $reservation = StockReservation::query()->where('order_id', $order->id)->sole();
        $this->assertSame(ReservationStatus::Active, $reservation->status);
        $this->assertSame(2, $reservation->quantity);
        $this->assertTrue($reservation->expires_at->between(now()->addMinutes(29), now()->addMinutes(31)));
        $this->assertSame(3, $this->availability($menu));
    }

    public function test_choose_cash_confirms_draft_to_submitted_and_assigns_code(): void
    {
        $order = $this->draftOrder();

        $response = $this->withSession([CustomerSession::ORDERS_KEY => [(string) $order->id]])
            ->postJson(route('customer.payment.cash', $order));

        $response->assertOk()->assertJsonPath('message', 'ok');

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Submitted, $fresh->status);
        $this->assertSame(PaymentMethod::Cash, $fresh->payment_method);
        $this->assertNotNull($fresh->order_code);
        $this->assertSame($fresh->order_code, $response->json('order_code'));
    }

    public function test_choose_qris_confirms_draft_to_submitted(): void
    {
        Cache::flush();
        $order = $this->draftOrder();

        $this->withSession([CustomerSession::ORDERS_KEY => [(string) $order->id]])
            ->postJson(route('customer.payment.qris-init', $order))
            ->assertOk();

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Submitted, $fresh->status);
        $this->assertSame(PaymentMethod::Qris, $fresh->payment_method);
        $this->assertNull($fresh->qris_status);
        $this->assertNull($fresh->payment_proof);
        $this->assertSame(0, $fresh->qris_resubmit_attempts);
    }

    public function test_draft_qris_skip_submits_without_proof_via_qris_init(): void
    {
        Cache::flush();
        $order = $this->draftOrder();
        $session = [CustomerSession::ORDERS_KEY => [(string) $order->id]];

        $this->withSession($session)
            ->postJson(route('customer.payment.qris-init', $order))
            ->assertOk();

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Submitted, $fresh->status);
        $this->assertSame(PaymentMethod::Qris, $fresh->payment_method);
        $this->assertNull($fresh->qris_status);
        $this->assertNull($fresh->payment_proof);
        $this->assertSame(0, $fresh->qris_resubmit_attempts);

        $this->withSession([CustomerSession::PHONE_KEY => '081200000001'])
            ->get(route('customer.history'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 1)
                ->where('orders.total', 1)
                ->where('orders.data.0.id', $order->id)
                ->where('orders.data.0.status', OrderStatus::Submitted->value)
            );
    }

    public function test_choose_actions_reject_non_draft_orders_with_409(): void
    {
        foreach ([
            ['chooseCash', OrderStatus::Submitted],
            ['chooseCash', OrderStatus::Pending],
            ['chooseCash', OrderStatus::Processing],
            ['chooseQris', OrderStatus::Submitted],
            ['chooseQris', OrderStatus::Pending],
            ['chooseQris', OrderStatus::Processing],
        ] as [$action, $status]) {
            $order = $this->draftOrder([
                'status' => $status->value,
                'payment_method' => null,
            ]);

            $response = $action === 'chooseCash'
                ? app(ChooseCashAction::class)->handle($order)
                : app(ChooseQrisAction::class)->handle($order);

            $this->assertSame(409, $response->getStatusCode());
            $this->assertSame('Status pesanan tidak valid.', $response->getData(true)['message']);
            $this->assertSame($status, $order->fresh()->status);
            $this->assertNull($order->fresh()->payment_method);
        }
    }

    public function test_two_concurrent_confirmations_only_one_wins(): void
    {
        $order = $this->draftOrder();
        $stale = Order::findOrFail($order->id);

        $first = app(ChooseCashAction::class)->handle($order);
        $this->assertSame(200, $first->getStatusCode());

        // `$stale` was read as Draft before the first confirmation wrote Submitted.
        $second = app(ChooseCashAction::class)->handle($stale);
        $this->assertSame(409, $second->getStatusCode());
        $this->assertSame('Status pesanan tidak valid.', $second->getData(true)['message']);

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Submitted, $fresh->status);
        $this->assertSame(PaymentMethod::Cash, $fresh->payment_method);
        $this->assertSame($first->getData(true)['order_code'], $fresh->order_code);
    }

    public function test_qris_concurrent_confirmation_rejects_stale_draft_instance(): void
    {
        $order = $this->draftOrder();
        $stale = Order::findOrFail($order->id);

        $this->assertSame(200, app(ChooseQrisAction::class)->handle($order)->getStatusCode());
        $this->assertSame(409, app(ChooseQrisAction::class)->handle($stale)->getStatusCode());
        $this->assertSame(PaymentMethod::Qris, $order->fresh()->payment_method);
    }

    // ── Visibility ───────────────────────────────────────────────────────

    public function test_customer_history_hides_drafts(): void
    {
        $draft = $this->draftOrder();
        $confirmed = $this->draftOrder([
            'status' => OrderStatus::Pending->value,
            'payment_method' => PaymentMethod::Cash->value,
        ]);

        $this->withSession([CustomerSession::PHONE_KEY => '081200000001'])
            ->get(route('customer.history'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/History/Index')
                ->has('orders.data', 1)
                ->where('orders.total', 1)
                ->where('orders.data.0.id', $confirmed->id)
            );

        $this->assertNotSame($draft->id, $confirmed->id);
    }

    public function test_draft_status_redirects_to_payment_choose_page(): void
    {
        $order = $this->draftOrder();

        $this->withSession([CustomerSession::ORDERS_KEY => [(string) $order->id]])
            ->get(route('order.show', ['order' => $order->public_id]))
            ->assertRedirect(route('customer.payment.choose', ['order' => $order->public_id]));

        $this->flushSession();

        $this->get(route('order.show', ['order' => $order->public_id]))
            ->assertNotFound();

        $this->withSession([CustomerSession::ORDERS_KEY => [(string) $order->id]])
            ->get(route('customer.payment.choose', $order))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Payment/Choose')
                ->where('order.public_id', $order->public_id)
                ->where('qrisProofEnabled', true)
            );
    }

    public function test_draft_qris_upload_page_renders_without_confirming_the_order(): void
    {
        $order = $this->draftOrder();

        $this->withSession([CustomerSession::ORDERS_KEY => [(string) $order->id]])
            ->get(route('customer.payment.qris', $order))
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
        $this->assertNull($fresh->payment_proof);

        $this->withSession([CustomerSession::PHONE_KEY => '081200000001'])
            ->get(route('customer.history'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 0)
                ->where('orders.total', 0)
            );

        $this->assertSame(0, Order::cashierPendingCount());
        $this->assertSame([], app(ActiveOrderQuery::class)->query()->pluck('id')->all());
    }

    public function test_cashier_visibility_and_active_queries_exclude_drafts(): void
    {
        $cashier = User::factory()->create(['role' => UserRole::Cashier->value, 'status' => UserStatus::Active->value]);

        $draft = $this->draftOrder([
            'cashier_id' => $cashier->id,
            'order_type' => 'qr',
            'payment_method' => PaymentMethod::Cash->value,
        ]);
        $submitted = Order::factory()->create([
            'order_type' => 'qr',
            'status' => OrderStatus::Submitted->value,
            'payment_method' => PaymentMethod::Cash->value,
        ]);
        $pending = Order::factory()->create([
            'cashier_id' => $cashier->id,
            'order_type' => 'qr',
            'status' => OrderStatus::Pending->value,
            'payment_method' => PaymentMethod::Cash->value,
        ]);

        $visibleIds = Order::query()->cashierVisible()->orderBy('id')->pluck('id')->all();
        $this->assertSame([$submitted->id, $pending->id], $visibleIds);
        $this->assertSame(2, Order::cashierPendingCount());
        $this->assertSame(
            [$submitted->id, $pending->id],
            app(ActiveOrderQuery::class)->query()->orderBy('id')->pluck('id')->all(),
        );
        $this->assertSame(2, app(DashboardService::class)->getActiveOrdersCount());
    }

    // ── Duplicate checkout ──────────────────────────────────────────────

    public function test_duplicate_checkout_replaces_previous_session_draft_and_releases_its_reservation(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenu(5);

        $this->withSession([CustomerSession::TABLE_KEY => $table->id])
            ->postJson(route('customer.order.store'), $this->payload($table, $menu, 2))
            ->assertCreated();

        $first = Order::query()->sole();
        $this->assertSame(3, $this->availability($menu));

        $this->withSession([CustomerSession::TABLE_KEY => $table->id])
            ->postJson(route('customer.order.store'), $this->payload($table, $menu, 1))
            ->assertCreated();

        $second = Order::query()->sole();

        $this->assertNotSame($first->id, $second->id);
        $this->assertNull(Order::find($first->id));
        $this->assertSame(OrderStatus::Draft, $second->status);
        $this->assertDatabaseCount('order_items', 1);
        $this->assertDatabaseMissing('stock_reservations', ['order_id' => $first->id]);
        $this->assertDatabaseHas('stock_reservations', [
            'order_id' => $second->id,
            'quantity' => 1,
            'status' => ReservationStatus::Active->value,
        ]);
        $this->assertSame(4, $this->availability($menu));

        $remembered = array_map('intval', (array) session(CustomerSession::ORDERS_KEY, []));
        $this->assertSame([$second->id], $remembered);
    }

    public function test_duplicate_checkout_leaves_confirmed_orders_untouched(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenu();

        $confirmed = $this->draftOrder([
            'status' => OrderStatus::Pending->value,
            'payment_method' => PaymentMethod::Cash->value,
        ]);
        $draft = $this->draftOrder();

        $this->withSession([
            CustomerSession::TABLE_KEY => $table->id,
            CustomerSession::ORDERS_KEY => [(string) $confirmed->id, (string) $draft->id],
        ])->postJson(route('customer.order.store'), $this->payload($table, $menu, 1))
            ->assertCreated();

        $this->assertNotNull(Order::find($confirmed->id));
        $this->assertNull(Order::find($draft->id));
        $this->assertSame(2, Order::query()->count());
    }

    public function test_failed_replacement_rolls_back_and_preserves_previous_draft(): void
    {
        $table = $this->makeTable();
        $menu = $this->makeMenu(5);

        $this->withSession([CustomerSession::TABLE_KEY => $table->id])
            ->postJson(route('customer.order.store'), $this->payload($table, $menu, 2))
            ->assertCreated();

        $original = Order::query()->sole();

        $this->postJson(route('customer.order.store'), $this->payload($table, $menu, 6))
            ->assertUnprocessable();

        $this->assertNotNull(Order::find($original->id));
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(3, $this->availability($menu));
        $this->assertDatabaseHas('stock_reservations', [
            'order_id' => $original->id,
            'status' => ReservationStatus::Active->value,
        ]);
    }

    // ── Expiry reaper ───────────────────────────────────────────────────

    public function test_reaper_deletes_only_stale_drafts_and_releases_their_reservations(): void
    {
        $menu = $this->makeMenu(5);
        $this->travel(DraftOrderReaper::MARGIN_MINUTES + 31)->minutes();

        $staleDraft = $this->draftOrder();
        $staleDraft->created_at = now()->subMinutes(DraftOrderReaper::MARGIN_MINUTES + 31);
        $staleDraft->saveQuietly();

        StockReservation::create([
            'order_id' => $staleDraft->id,
            'menu_id' => $menu->id,
            'quantity' => 2,
            'status' => ReservationStatus::Active->value,
            'expires_at' => now()->addMinutes(30),
        ]);

        $liveDraft = $this->draftOrder();
        $nonDraft = Order::factory()->create([
            'order_type' => 'cashier',
            'status' => OrderStatus::Pending->value,
            'payment_method' => PaymentMethod::Cash->value,
            'created_at' => now()->subDays(2),
        ]);

        $this->assertSame(3, $this->availability($menu));

        $deleted = app(DraftOrderReaper::class)->reapDue();

        $this->assertSame(1, $deleted);
        $this->assertNull(Order::find($staleDraft->id));
        $this->assertNotNull(Order::find($liveDraft->id));
        $this->assertNotNull(Order::find($nonDraft->id));
        $this->assertDatabaseMissing('stock_reservations', ['order_id' => $staleDraft->id]);
        $this->assertSame(5, $this->availability($menu));
    }

    public function test_reaper_opportunistic_hooks_and_scheduled_command_clean_stale_drafts(): void
    {
        $menu = $this->makeMenu(5);
        $table = $this->makeTable();

        $viaMenuRead = $this->draftOrder();
        $viaMenuRead->created_at = now()->subMinutes(DraftOrderReaper::MARGIN_MINUTES + 31);
        $viaMenuRead->saveQuietly();

        $this->get(route('customer.menu', ['meja' => $table->short_code]))->assertOk();
        $this->assertNull(Order::find($viaMenuRead->id));

        $viaCommand = $this->draftOrder();
        $viaCommand->created_at = now()->subMinutes(DraftOrderReaper::MARGIN_MINUTES + 31);
        $viaCommand->saveQuietly();
        StockReservation::create([
            'order_id' => $viaCommand->id,
            'menu_id' => $menu->id,
            'quantity' => 1,
            'status' => ReservationStatus::Active->value,
            'expires_at' => now()->addMinutes(30),
        ]);

        $this->artisan('stock:release-expired-reservations')->assertSuccessful();
        $this->assertNull(Order::find($viaCommand->id));
        $this->assertDatabaseMissing('stock_reservations', ['order_id' => $viaCommand->id]);
    }

    // ── Dashboards / exports ────────────────────────────────────────────

    public function test_dashboards_exclude_drafts_from_revenue_and_order_counts(): void
    {
        $menu = $this->makeMenu();
        $cashier = User::factory()->create(['role' => UserRole::Cashier->value]);

        $completed = Order::factory()->create([
            'cashier_id' => $cashier->id,
            'order_type' => 'cashier',
            'status' => OrderStatus::Completed->value,
            'payment_method' => PaymentMethod::Cash->value,
            'total_amount' => 18000,
            'created_at' => now(),
        ]);
        OrderItem::create([
            'order_id' => $completed->id,
            'menu_id' => $menu->id,
            'quantity' => 1,
            'unit_price' => 18000,
            'cost_price' => 7000,
            'subtotal' => 18000,
        ]);

        $draft = $this->draftOrder([
            'total_amount' => 99000,
            'created_at' => now(),
        ]);
        OrderItem::create([
            'order_id' => $draft->id,
            'menu_id' => $menu->id,
            'quantity' => 1,
            'unit_price' => 99000,
            'cost_price' => 1000,
            'subtotal' => 99000,
        ]);

        $stats = app(DashboardService::class)->getTodayStats();
        $this->assertSame(18000.0, (float) $stats->total_penjualan);
        $this->assertSame(1, (int) $stats->jumlah_transaksi);
        $this->assertSame(0, (int) $stats->cash_pending);
        $this->assertSame(0, (int) $stats->qris_pending);

        $recent = app(DashboardService::class)->getRecentTransactions();
        $this->assertSame([$completed->id], array_column($recent, 'id'));

        $widget = new PenjualanChartWidget;
        $today = BusinessTime::nowDisplay()->toDateString();
        $widget->from = $today;
        $widget->until = $today;
        $method = new ReflectionMethod($widget, 'getData');
        $method->setAccessible(true);
        $data = $method->invoke($widget);
        $this->assertSame([18000.0], array_map('floatval', $data['datasets'][0]['data']));
    }

    public function test_sales_and_profit_exports_exclude_draft_orders(): void
    {
        $menu = $this->makeMenu();

        $completed = Order::factory()->create([
            'order_code' => 'ORD-DRAFT-EXP-1',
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

        $draft = $this->draftOrder([
            'order_code' => 'ORD-DRAFT-EXP-2',
            'total_amount' => 99000,
        ]);
        $draft->created_at = Carbon::parse('2026-10-15 11:00:00');
        $draft->saveQuietly();
        OrderItem::create([
            'order_id' => $draft->id,
            'menu_id' => $menu->id,
            'quantity' => 1,
            'unit_price' => 99000,
            'cost_price' => 1000,
            'subtotal' => 99000,
        ]);

        $this->assertSame(2, (new SalesExport)->countRows('2026-10-01', '2026-10-31'));

        $salesPath = tempnam(sys_get_temp_dir(), 'draft_sales_').'.xlsx';
        $profitPath = tempnam(sys_get_temp_dir(), 'draft_profit_').'.xlsx';

        try {
            (new SalesExport)->export($salesPath, '2026-10-01', '2026-10-31');
            $salesSheets = $this->readSheets($salesPath);
            $codes = array_column(array_slice($salesSheets['Penjualan'], 1), 1);
            $this->assertSame(['ORD-DRAFT-EXP-1'], $codes);
            $this->assertSame(
                ['ORD-DRAFT-EXP-1'],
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

    // ── State machine / presentation ────────────────────────────────────

    public function test_state_machine_rejects_draft_to_processing_and_completed(): void
    {
        $order = $this->draftOrder();
        $machine = app(OrderStateMachine::class);

        $this->assertTrue($machine->canTransition(OrderStatus::Draft, OrderStatus::Submitted));
        $this->assertTrue($machine->canTransition(OrderStatus::Draft, OrderStatus::Cancelled));
        $this->assertFalse($machine->canTransition(OrderStatus::Draft, OrderStatus::Pending));
        $this->assertFalse($machine->canTransition(OrderStatus::Draft, OrderStatus::Processing));
        $this->assertFalse($machine->canTransition(OrderStatus::Draft, OrderStatus::Completed));

        try {
            $machine->startProcessing($order, PaymentMethod::Cash);
            $this->fail('Draft tidak boleh langsung diproses.');
        } catch (OrderTransitionException $e) {
            $this->assertSame('Status pesanan tidak valid.', $e->getMessage());
        }

        try {
            $machine->complete($order);
            $this->fail('Draft tidak boleh langsung selesai.');
        } catch (OrderTransitionException $e) {
            $this->assertSame('Transisi status tidak valid.', $e->getMessage());
        }

        $this->assertSame(OrderStatus::Draft, $order->fresh()->status);
    }

    public function test_draft_status_presentation_is_neutral_and_readable(): void
    {
        $this->assertSame('Belum Dikonfirmasi', OrderStatus::Draft->label());
        $this->assertSame('gray', OrderStatus::Draft->color());
        $this->assertSame('gray', OrderResource::getStatusColor(OrderStatus::Draft->value));
        $this->assertSame('Belum Dikonfirmasi', OrderResource::getStatusLabel(OrderStatus::Draft->value));
    }

    public function test_draft_upload_qris_proof_confirms_order_as_qris_and_attaches_proof(): void
    {
        Storage::fake('private');
        Storage::fake('public');
        Cache::flush();

        $order = $this->draftOrder();

        $response = $this->withSession([CustomerSession::ORDERS_KEY => [(string) $order->id]])
            ->post(route('customer.payment.qris-proof', $order), [
                'proof' => UploadedFile::fake()->image('proof.png'),
            ]);

        $response->assertOk()
            ->assertJsonPath('message', 'Bukti berhasil dikirim')
            ->assertJsonPath('order_code', $order->order_code);
        $this->assertNotNull($response->json('proof_url'));

        $fresh = $order->fresh();
        $this->assertSame(OrderStatus::Submitted, $fresh->status);
        $this->assertSame(PaymentMethod::Qris, $fresh->payment_method);
        $this->assertSame(QrisStatus::ProofSubmitted, $fresh->qris_status);
        $this->assertNotNull($fresh->payment_proof);
        $this->assertNull($fresh->rejection_note);
        $this->assertNull($fresh->qris_note);
        $this->assertSame(0, $fresh->qris_resubmit_attempts);
        Storage::disk('private')->assertExists($fresh->payment_proof);
        Storage::disk('public')->assertMissing($fresh->payment_proof);

        $this->withSession([CustomerSession::PHONE_KEY => '081200000001'])
            ->get(route('customer.history'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('orders.data', 1)
                ->where('orders.total', 1)
                ->where('orders.data.0.id', $order->id)
                ->where('orders.data.0.status', OrderStatus::Submitted->value)
            );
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
