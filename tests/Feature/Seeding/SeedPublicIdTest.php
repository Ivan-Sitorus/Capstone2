<?php

namespace Tests\Feature\Seeding;

use App\Models\Order;
use App\Models\User;
use App\Support\PublicId;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * P2-06b: `migrate:fresh --seed` and a repeated `db:seed` must leave every
 * seeded business row with a UUID `public_id`, including rows inserted through
 * the query builder in DemoCafeSeeder. Seeded orders must also resolve through
 * the `public_id` route binding.
 */
class SeedPublicIdTest extends TestCase
{
    use InteractsWithTemporarySeedDatabase;

    /**
     * Tables whose demo rows are created by DatabaseSeeder. `datamining_runs`
     * and `report_exports` have no seeded rows but are still checked for the
     * NULL/duplicate invariant.
     *
     * @var list<string>
     */
    private const SEEDED_TABLES = [
        'users',
        'menu_categories',
        'menus',
        'ingredients',
        'ingredient_batches',
        'orders',
        'order_items',
        'order_payments',
        'batch_payments',
        'stock_adjustments',
        'stock_movements',
        'cashier_histories',
    ];

    protected function tearDown(): void
    {
        $this->cleanupTemporarySeedDatabase();

        parent::tearDown();
    }

    public function test_fresh_seed_fills_public_id_on_all_business_tables_and_order_route_binding_works(): void
    {
        $this->useTemporarySeedDatabase();
        $this->migrateFresh(['--seed' => true]);

        $this->assertAllSeededTablesHavePublicIds();

        foreach (self::SEEDED_TABLES as $table) {
            $this->assertGreaterThan(
                0,
                DB::table($table)->count(),
                "Seeder demo harus mengisi tabel {$table}.",
            );
        }

        $order = Order::query()
            ->whereNotNull('cashier_id')
            ->orderBy('id')
            ->firstOrFail();

        $this->assertTrue(
            PublicId::isValid($order->public_id),
            'Order hasil seed harus memiliki public_id UUID.',
        );
        $this->assertSame(
            PublicId::LENGTH,
            strlen((string) $order->public_id),
            'Order hasil seed harus memiliki public_id UUID 36 karakter.',
        );

        $cashier = User::query()->findOrFail($order->cashier_id);

        $this->actingAs($cashier, 'web')
            ->get(route('kasir.order.show', ['order' => $order->public_id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Cashier/Order/Show')
                ->where('order.id', $order->id)
                ->where('order.public_id', $order->public_id));

        // The numeric primary key must not resolve the public route.
        $this->get(route('kasir.order.show', ['order' => $order->id]))
            ->assertNotFound();
    }

    public function test_reseeding_keeps_public_ids_non_null_and_unique_without_overwriting_existing_users(): void
    {
        $this->useTemporarySeedDatabase();
        $this->migrateFresh(['--seed' => true]);

        $adminPublicId = DB::table('users')
            ->where('email', 'admin@minepos.com')
            ->value('public_id');

        $this->assertTrue(
            PublicId::isValid(is_string($adminPublicId) ? $adminPublicId : null),
            'User hasil seed pertama harus memiliki public_id UUID.',
        );

        $this->artisan('db:seed', ['--force' => true])->assertExitCode(0);

        $this->assertSame(
            $adminPublicId,
            DB::table('users')->where('email', 'admin@minepos.com')->value('public_id'),
            'Re-seed idempoten tidak boleh mengganti public_id user yang sudah ada.',
        );

        $this->assertAllSeededTablesHavePublicIds();
    }

    /**
     * Assert the 14-table public_id invariant: no NULLs, no duplicates, and
     * every non-NULL value is a canonical 36-character UUID.
     */
    private function assertAllSeededTablesHavePublicIds(): void
    {
        foreach (PublicId::TABLES as $table) {
            $total = DB::table($table)->count();
            $null = DB::table($table)->whereNull(PublicId::COLUMN)->count();

            $this->assertSame(0, $null, "{$table} masih memiliki public_id NULL setelah seed.");

            $this->assertSame(
                $total,
                DB::table($table)->distinct()->count(PublicId::COLUMN),
                "{$table} memiliki public_id duplikat setelah seed.",
            );

            $invalid = DB::table($table)
                ->pluck(PublicId::COLUMN)
                ->reject(static fn (mixed $value): bool => PublicId::isValid(is_string($value) ? $value : null));

            $this->assertSame(
                [],
                $invalid->values()->all(),
                "{$table} memiliki public_id yang bukan UUID 36 karakter.",
            );
        }
    }
}
