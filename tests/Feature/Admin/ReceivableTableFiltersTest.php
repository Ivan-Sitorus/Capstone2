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

    public function test_receivable_table_exposes_order_date_filter_only(): void
    {
        $component = Livewire::test(ListReceivables::class)
            ->assertTableFilterExists('created_at');

        $this->assertNull($component->instance()->getTable()->getFilter('payment_date'));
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
}
