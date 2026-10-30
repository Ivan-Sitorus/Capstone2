<?php

namespace Tests\Feature\Customer;

use App\Models\CafeTable;
use App\Support\CustomerSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CustomerEntryTest extends TestCase
{
    use RefreshDatabase;

    public function test_canonical_entry_binds_the_table_from_meja(): void
    {
        $table = CafeTable::create(['table_number' => 7]);

        $this->get(route('customer.entry', ['meja' => $table->short_code]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Identity')
                ->where('table.short_code', $table->short_code)
                ->where('table.table_number', $table->table_number)
            );

        $this->assertSame($table->id, session(CustomerSession::TABLE_KEY));
    }

    public function test_canonical_entry_without_meja_renders_the_scan_state(): void
    {
        $this->get(route('customer.entry'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Customer/Identity')
                ->where('table', null)
            );
    }

    public function test_canonical_entry_rejects_an_invalid_meja(): void
    {
        $this->get(route('customer.entry', ['meja' => 'abc']))->assertNotFound();
        $this->get(route('customer.entry', ['meja' => ['x']]))->assertNotFound();
    }

    public function test_legacy_identity_get_redirects_to_the_canonical_entry_preserving_code(): void
    {
        $table = CafeTable::create(['table_number' => 9]);

        $this->get(route('customer.identity', ['table' => $table->short_code]))
            ->assertRedirect(route('customer.entry', ['meja' => $table->short_code]));

        $this->assertSame($table->id, session(CustomerSession::TABLE_KEY));
    }

    public function test_legacy_identity_get_without_table_redirects_to_the_canonical_entry(): void
    {
        $this->get(route('customer.identity'))
            ->assertRedirect(route('customer.entry'));
    }

    public function test_legacy_identity_get_rejects_an_invalid_table(): void
    {
        $this->get(route('customer.identity', ['table' => 'abc']))->assertNotFound();
        $this->get(route('customer.identity', ['table' => ['x']]))->assertNotFound();
    }
}
