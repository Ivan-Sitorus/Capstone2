<?php

namespace Tests\Feature\Admin;

use App\Enums\OrderStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Filament\Resources\CashierHistoryResource\Pages\ViewCashierHistory;
use App\Filament\Resources\MenuResource\Pages\ListMenus;
use App\Filament\Resources\OrderResource\Pages\ListOrders;
use App\Filament\Resources\ReceivableResource\Pages\ListReceivables;
use App\Filament\Resources\ReceivableResource\Pages\RiwayatBayar;
use App\Models\CashierHistory;
use App\Models\Order;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class OrderPresentationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    private function admin(): User
    {
        return User::factory()->create([
            'role' => UserRole::Admin,
            'status' => UserStatus::Active,
        ]);
    }

    public function test_receivable_table_matches_u22_columns_and_placeholder(): void
    {
        $this->actingAs($this->admin(), 'admin');

        $table = Livewire::test(ListReceivables::class)->instance()->getTable();

        $this->assertSame('Cari ID pesanan', $table->getSearchPlaceholder());
        $this->assertSame([
            'order_code',
            'customer_name',
            'total_amount',
            'paid_amount',
            'remaining_amount',
            'status',
            'cashier.name',
        ], array_keys($table->getColumns()));

        $this->assertSame('ID Pesanan', $table->getColumn('order_code')->getLabel());
        $this->assertSame('Pelanggan', $table->getColumn('customer_name')->getLabel());
        $this->assertSame('Total', $table->getColumn('total_amount')->getLabel());
        $this->assertSame('Dibayar', $table->getColumn('paid_amount')->getLabel());
        $this->assertSame('Sisa', $table->getColumn('remaining_amount')->getLabel());
        $this->assertSame('Status', $table->getColumn('status')->getLabel());
        $this->assertSame('Kasir', $table->getColumn('cashier.name')->getLabel());
    }

    public function test_order_status_is_plain_colored_text_not_a_badge(): void
    {
        $this->actingAs($this->admin(), 'admin');

        foreach ([ListOrders::class, ListReceivables::class] as $page) {
            $status = Livewire::test($page)->instance()->getTable()->getColumn('status');

            $this->assertFalse($status->isBadge(), $page.' status must be plain text.');
            $this->assertSame('warning', $status->getColor(OrderStatus::Unpaid));
            $this->assertSame('success', $status->getColor(OrderStatus::Completed));
        }
    }

    public function test_cashier_history_order_status_is_plain_colored_text(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin, 'admin');

        $history = CashierHistory::create([
            'user_id' => $admin->id,
            'session_id' => 'session-1',
            'started_at' => now()->subHour(),
            'ended_at' => now(),
            'last_activity_at' => now(),
            'is_active' => false,
        ]);

        $status = Livewire::test(ViewCashierHistory::class, ['record' => $history])
            ->instance()
            ->getTable()
            ->getColumn('status');

        $this->assertFalse($status->isBadge());
        $this->assertSame('warning', $status->getColor(OrderStatus::Pending));
    }

    public function test_menu_availability_is_plain_text_without_icon_or_badge(): void
    {
        $this->actingAs($this->admin(), 'admin');

        $column = Livewire::test(ListMenus::class)->instance()->getTable()->getColumn('stock_status');

        $this->assertFalse($column->isBadge());
        $this->assertFalse($column->hasIcon());
        $this->assertStringContainsString('Ketersediaan', (string) $column->getLabel());
        $this->assertSame('danger', $column->getColor('Habis'));
        $this->assertSame('warning', $column->getColor('Stok menipis'));
        $this->assertSame('success', $column->getColor('Tersedia'));
    }

    public function test_void_wording_uses_indonesian_action_and_state_labels(): void
    {
        $this->actingAs($this->admin(), 'admin');

        $order = Order::factory()->payLater()->create([
            'status' => OrderStatus::Unpaid->value,
            'total_amount' => 50000,
        ]);

        $table = Livewire::test(RiwayatBayar::class, ['record' => $order->id])
            ->instance()
            ->getTable();

        $this->assertSame('Dibatalkan', $table->getColumn('voided_at')->getLabel());
        $this->assertSame('Batalkan', $table->getAction('void_payment')->getLabel());
    }

    public function test_receipt_print_preview_has_no_hash_prefixed_order_code(): void
    {
        $html = view('filament.partials.receipt-print', ['data' => []])->render();

        $this->assertStringNotContainsString('#ORD', $html);
        $this->assertStringContainsString('ORD-048', $html);
    }
}
