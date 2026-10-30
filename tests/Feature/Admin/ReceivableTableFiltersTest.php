<?php

namespace Tests\Feature\Admin;

use App\Enums\UserRole;
use App\Filament\Resources\ReceivableResource\Pages\ListReceivables;
use App\Models\Order;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class ReceivableTableFiltersTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create([
            'role' => UserRole::Admin->value,
            'status' => 'active',
        ]);

        $this->actingAs($this->admin, 'admin');
        Filament::setCurrentPanel('admin');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function receivable(array $attributes = []): Order
    {
        return Order::factory()->payLater()->create(array_merge([
            'status' => 'unpaid',
            'total_amount' => 50000,
        ], $attributes));
    }

    public function test_receivable_table_exposes_order_and_payment_date_filters(): void
    {
        Livewire::test(ListReceivables::class)
            ->assertTableFilterExists('created_at')
            ->assertTableFilterExists('payment_date');
    }

    public function test_order_date_filter_narrows_the_receivable_table(): void
    {
        $inRange = $this->receivable(['created_at' => now()->subDays(5)]);
        $outsideRange = $this->receivable(['created_at' => now()->subDays(30)]);

        Livewire::test(ListReceivables::class)
            ->filterTable('created_at', [
                'created_from' => now()->subDays(10)->toDateString(),
                'created_until' => now()->subDays(1)->toDateString(),
            ])
            ->assertCanSeeTableRecords([$inRange])
            ->assertCanNotSeeTableRecords([$outsideRange]);
    }

    public function test_payment_date_filter_matches_active_payments_in_range(): void
    {
        $inRange = $this->receivable();
        $inRange->orderPayments()->create([
            'amount' => 10000,
            'payment_date' => '2026-02-10',
            'payment_method' => 'cash',
            'cashier_id' => $this->admin->id,
        ]);

        $outsideRange = $this->receivable();
        $outsideRange->orderPayments()->create([
            'amount' => 10000,
            'payment_date' => '2026-01-10',
            'payment_method' => 'cash',
            'cashier_id' => $this->admin->id,
        ]);

        $voided = $this->receivable();
        $voided->orderPayments()->create([
            'amount' => 10000,
            'payment_date' => '2026-02-11',
            'payment_method' => 'cash',
            'cashier_id' => $this->admin->id,
            'voided_at' => now(),
        ]);

        Livewire::test(ListReceivables::class)
            ->filterTable('payment_date', [
                'payment_from' => '2026-02-01',
                'payment_to' => '2026-02-28',
            ])
            ->assertCanSeeTableRecords([$inRange])
            ->assertCanNotSeeTableRecords([$outsideRange, $voided]);
    }
}
