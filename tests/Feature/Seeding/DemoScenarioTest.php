<?php

namespace Tests\Feature\Seeding;

use App\Services\Orders\SubmittedOrderReaper;
use Carbon\Carbon;
use Database\Seeders\DemoCafeSeeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Phase 2 seeder scenario: the demo dataset is produced through the same
 * order/stock/receivable use cases as production, so every state it leaves
 * behind must be reachable and ledger-consistent.
 */
class DemoScenarioTest extends TestCase
{
    use InteractsWithTemporarySeedDatabase;

    protected function tearDown(): void
    {
        $this->cleanupTemporarySeedDatabase();

        parent::tearDown();
    }

    public function test_fresh_demo_seed_is_reachable_consistent_and_bounded(): void
    {
        $end = now()->startOfDay();
        $start = $end->copy()->subDays(29);

        $elapsed = 0.0;
        $orders = 0;

        $this->withSeedEnvironment($start->toDateString(), $end->toDateString(), '12', function () use (&$elapsed, &$orders): void {
            $this->useTemporarySeedDatabase();

            $startedAt = hrtime(true);
            $this->migrateFresh(['--seed' => true]);
            $elapsed = (hrtime(true) - $startedAt) / 1_000_000_000;
            $orders = DB::table('orders')->count();
        });

        fwrite(STDERR, sprintf(
            "\nDemoScenario seed: %d orders in %.2f s\n",
            $orders,
            $elapsed,
        ));

        $this->assertGreaterThan(100, $orders, 'Scenario seed harus menghasilkan dataset demo yang berarti.');
        $this->assertLessThan(
            180.0,
            $elapsed,
            sprintf('Seeding demo melewati batas 180 detik (aktual %.2f detik).', $elapsed),
        );

        $this->artisan('public_ids:verify')->assertExitCode(0);

        $assertNow = now()->addSeconds(5);

        $this->assertOrderStatesAreReachable();
        $this->assertStockLedgerIsConsistent();
        $this->assertReservationsAreConsistent();
        $this->assertTimestampsAreOrdered($assertNow);
        $this->assertPaymentsAreConsistent($assertNow);
        $this->assertAdjustmentsAreConsistent($assertNow);
        $this->assertScenarioMixIsCovered();
        $this->assertFreshQrOrdersSurviveReaperAndMenuRead();
    }

    public function test_demo_seeder_refuses_production_environment(): void
    {
        $this->useTemporarySeedDatabase();
        $this->migrateFresh();

        $previousEnvironment = app()->environment();

        try {
            $this->app->detectEnvironment(fn () => 'production');

            try {
                $this->artisan('db:seed', ['--class' => DemoCafeSeeder::class, '--force' => true]);
                $this->fail('DemoCafeSeeder seharusnya menolak dijalankan di production.');
            } catch (RuntimeException $exception) {
                $this->assertStringContainsString('only allowed in the local/testing', $exception->getMessage());
            }
        } finally {
            $this->app->detectEnvironment(fn () => $previousEnvironment);
        }

        $this->assertSame(0, DB::table('orders')->count());
        $this->assertSame(0, DB::table('menus')->count());
        $this->assertSame(0, DB::table('users')->count());
    }

    private function assertOrderStatesAreReachable(): void
    {
        $this->assertSame(0, DB::table('orders')->where('status', 'draft')->count(), 'Tidak boleh ada draft tersisa setelah seed.');

        $allowedStatuses = ['submitted', 'pending', 'processing', 'completed', 'cancelled', 'unpaid'];
        $this->assertSame(
            0,
            DB::table('orders')->whereNotIn('status', $allowedStatuses)->count(),
            'Status pesanan harus berasal dari state machine.',
        );

        $this->assertSame(
            0,
            DB::table('orders')
                ->where('order_type', 'qr')
                ->whereNotIn('payment_method', ['cash', 'qris'])
                ->count(),
            'QR tidak boleh memakai pay_later atau metode lain.',
        );
        $this->assertSame(
            0,
            DB::table('orders')->where('order_type', 'qr')->whereNull('table_id')->count(),
            'Pesanan QR wajib memiliki meja.',
        );
        $this->assertSame(
            0,
            DB::table('orders')->where('order_type', 'qr')->whereNull('customer_name')->count(),
            'Pesanan QR wajib memiliki nama pelanggan.',
        );
        $this->assertSame(
            0,
            DB::table('orders')
                ->where('order_type', 'qr')
                ->where('status', 'submitted')
                ->whereNotNull('cashier_id')
                ->count(),
            'QR submitted belum boleh memiliki kasir sebelum diterima.',
        );
        $this->assertSame(
            0,
            DB::table('orders')
                ->where('order_type', 'qr')
                ->whereIn('status', ['pending', 'processing', 'completed'])
                ->whereNull('cashier_id')
                ->count(),
            'QR pending/diproses/selesai harus sudah memiliki kasir (diterima).',
        );
        $this->assertSame(
            0,
            DB::table('orders')
                ->where('order_type', 'qr')
                ->where('payment_method', 'qris')
                ->where('status', 'pending')
                ->where('qris_status', '!=', 'accepted')
                ->count(),
            'QR pending QRIS harus berstatus accepted setelah diterima kasir.',
        );
        $this->assertSame(
            0,
            DB::table('orders')
                ->where('order_type', 'qr')
                ->where('payment_method', 'qris')
                ->whereIn('status', ['processing', 'completed'])
                ->where('qris_status', '!=', 'accepted')
                ->count(),
            'QRIS yang diproses/selesai harus berstatus accepted.',
        );

        $this->assertSame(
            0,
            DB::table('orders')->where('order_type', 'cashier')->whereNotNull('table_id')->count(),
            'Pesanan kasir tidak boleh membawa table_id.',
        );
        $this->assertSame(
            0,
            DB::table('orders')
                ->where('order_type', 'qr')
                ->where('status', 'unpaid')
                ->count(),
        );
        $this->assertSame(
            0,
            DB::table('orders')
                ->where('payment_method', 'pay_later')
                ->where('order_type', '!=', 'cashier')
                ->count(),
            'Piutang hanya dibuat oleh alur kasir.',
        );
        $this->assertSame(
            0,
            DB::table('orders')
                ->where('payment_method', 'pay_later')
                ->whereNotIn('status', ['unpaid', 'completed'])
                ->count(),
            'Status piutang hanya unpaid atau completed.',
        );
        $this->assertSame(
            0,
            DB::table('orders')
                ->where('payment_method', 'pay_later')
                ->where('status', 'unpaid')
                ->whereNotNull('processed_at')
                ->count(),
            'Pesanan bayar-nanti tidak pernah melalui transisi processing.',
        );
        $this->assertSame(
            0,
            DB::table('orders')
                ->where('payment_method', '!=', 'pay_later')
                ->where('status', 'unpaid')
                ->count(),
        );
        $this->assertSame(
            0,
            DB::table('orders')
                ->whereIn('payment_method', ['cash', 'qris'])
                ->whereNotIn('status', ['submitted', 'pending', 'processing', 'completed', 'cancelled'])
                ->count(),
        );
    }

    private function assertStockLedgerIsConsistent(): void
    {
        $this->assertSame(
            0,
            DB::table('ingredient_batches')->where('quantity', '<', 0)->count(),
            'Stok batch tidak boleh negatif.',
        );

        $stockMismatch = DB::selectOne(
            'select count(*) as c from ('
            .'select i.id, '
            .'coalesce((select sum(quantity_change) from stock_movements m where m.ingredient_id = i.id), 0) mv, '
            .'coalesce((select sum(quantity) from ingredient_batches b where b.ingredient_id = i.id), 0) st '
            .'from ingredients i) z where round(mv, 3) <> round(st, 3)'
        );
        $this->assertSame(0, (int) $stockMismatch->c, 'Jumlah movement harus sama dengan stok batch.');

        $this->assertSame(
            0,
            DB::table('stock_movements')
                ->whereRaw('round(quantity_before + quantity_change, 3) <> round(quantity_after, 3)')
                ->count(),
            'quantity_after harus sama dengan quantity_before + quantity_change.',
        );

        $this->assertSame(
            0,
            DB::table('stock_movements')->whereNull('source_type')->count(),
            'Semua stock movement wajib membawa source_type.',
        );
        $this->assertSame(
            0,
            DB::table('stock_movements')
                ->where('movement_type', 'sale')
                ->where(function ($query): void {
                    $query->whereNull('order_item_id')
                        ->orWhere('source_type', '!=', 'order_item')
                        ->orWhereRaw('cast(source_id as integer) <> order_item_id');
                })
                ->count(),
            'Movement penjualan wajib menunjuk order_item_id/source.',
        );
        $this->assertSame(
            0,
            DB::table('stock_movements as m')
                ->join('order_items as oi', 'oi.id', '=', 'm.order_item_id')
                ->whereColumn('oi.order_id', '!=', 'm.order_id')
                ->count(),
            'Movement penjualan tidak boleh menunjuk item pesanan lain.',
        );
        $this->assertSame(
            0,
            DB::table('stock_movements')
                ->where('movement_type', 'purchase')
                ->where(function ($query): void {
                    $query->where('source_type', '!=', 'batch_addition')->orWhereNull('ingredient_batch_id');
                })
                ->count(),
            'Movement pembelian wajib berasal dari penambahan batch.',
        );
        $this->assertSame(
            0,
            DB::table('stock_movements')
                ->whereIn('movement_type', ['adjustment_increase', 'adjustment_decrease'])
                ->where(function ($query): void {
                    $query->where('source_type', '!=', 'stock_adjustment')
                        ->orWhereNull('stock_adjustment_id')
                        ->orWhereRaw('cast(source_id as integer) <> stock_adjustment_id');
                })
                ->count(),
            'Movement penyesuaian wajib menunjuk stock_adjustment.',
        );
    }

    private function assertReservationsAreConsistent(): void
    {
        $this->assertSame(
            0,
            DB::table('orders as o')
                ->where('o.order_type', 'qr')
                ->whereNotExists(function ($query): void {
                    $query->select(DB::raw(1))
                        ->from('stock_reservations as r')
                        ->whereColumn('r.order_id', 'o.id');
                })
                ->count(),
            'Setiap pesanan QR harus memiliki riwayat reservasi.',
        );
        $this->assertSame(
            0,
            DB::table('orders as o')
                ->where('o.order_type', '!=', 'qr')
                ->whereExists(function ($query): void {
                    $query->select(DB::raw(1))
                        ->from('stock_reservations as r')
                        ->whereColumn('r.order_id', 'o.id');
                })
                ->count(),
            'Hanya pesanan QR yang membuat reservasi.',
        );
        $this->assertSame(
            0,
            DB::table('stock_reservations')
                ->where('status', 'consumed')
                ->whereNull('consumed_at')
                ->count(),
        );
        $this->assertSame(
            0,
            DB::table('stock_reservations')
                ->where('status', 'released')
                ->where(function ($query): void {
                    $query->whereNull('released_at')->orWhereNull('release_reason');
                })
                ->count(),
        );
        $this->assertSame(
            0,
            DB::table('stock_reservations')
                ->where('status', 'active')
                ->where(function ($query): void {
                    $query->whereNotNull('consumed_at')->orWhereNotNull('released_at');
                })
                ->count(),
        );
        $this->assertSame(
            0,
            DB::table('stock_reservations')
                ->where('status', 'active')
                ->where('expires_at', '<=', now()->toDateTimeString())
                ->count(),
            'Reservasi aktif yang sudah kedaluwarsa harus dilepas.',
        );

        $this->assertSame(
            0,
            DB::table('stock_reservations as r')
                ->join('orders as o', 'o.id', '=', 'r.order_id')
                ->whereIn('o.status', ['processing', 'completed'])
                ->where('r.status', '!=', 'consumed')
                ->count(),
            'Pesanan diproses/selesai harus mengonsumsi reservasinya.',
        );
        $this->assertSame(
            0,
            DB::table('stock_reservations as r')
                ->join('orders as o', 'o.id', '=', 'r.order_id')
                ->whereIn('o.status', ['submitted', 'pending'])
                ->where('r.status', 'consumed')
                ->count(),
            'Pesanan submitted/pending belum boleh mengonsumsi reservasinya.',
        );
        $this->assertSame(
            0,
            DB::table('stock_reservations as r')
                ->join('orders as o', 'o.id', '=', 'r.order_id')
                ->whereIn('o.status', ['submitted', 'pending'])
                ->whereNotIn('r.status', ['active', 'released'])
                ->count(),
            'Reservasi submitted/pending hanya boleh aktif atau dilepas karena kedaluwarsa.',
        );
        $this->assertSame(
            0,
            DB::table('stock_reservations as r')
                ->join('orders as o', 'o.id', '=', 'r.order_id')
                ->where('o.status', 'cancelled')
                ->where('r.status', 'active')
                ->count(),
            'Pesanan batal tidak boleh menyisakan reservasi aktif.',
        );
        $this->assertSame(
            0,
            DB::table('stock_reservations as r')
                ->join('orders as o', 'o.id', '=', 'r.order_id')
                ->where('o.status', 'cancelled')
                ->whereNull('o.processed_at')
                ->where('r.status', '!=', 'released')
                ->count(),
            'Pembatalan sebelum diproses harus melepas reservasi.',
        );
        $this->assertSame(
            0,
            DB::table('stock_reservations as r')
                ->join('orders as o', 'o.id', '=', 'r.order_id')
                ->where('o.status', 'cancelled')
                ->whereNotNull('o.processed_at')
                ->where('r.status', '!=', 'consumed')
                ->count(),
            'Pembatalan setelah diproses memakai reservasi yang sudah dikonsumsi.',
        );
    }

    private function assertTimestampsAreOrdered(Carbon $now): void
    {
        $nowString = $now->toDateTimeString();

        $this->assertSame(
            0,
            DB::table('orders')
                ->where(function ($query) use ($nowString): void {
                    $query->where('created_at', '>', $nowString)
                        ->orWhere('processed_at', '>', $nowString)
                        ->orWhere('completed_at', '>', $nowString)
                        ->orWhere('cancelled_at', '>', $nowString);
                })
                ->count(),
            'Timestamp pesanan tidak boleh berada di masa depan.',
        );

        $this->assertSame(
            0,
            DB::table('orders')
                ->where(function ($query): void {
                    $query->whereRaw('completed_at is not null and completed_at < created_at')
                        ->orWhereRaw('processed_at is not null and processed_at < created_at')
                        ->orWhereRaw('cancelled_at is not null and cancelled_at < created_at')
                        ->orWhereRaw('processed_at is not null and completed_at is not null and completed_at < processed_at')
                        ->orWhereRaw('cancelled_at is not null and processed_at is not null and cancelled_at < processed_at');
                })
                ->count(),
            'Urutan timestamp pesanan tidak konsisten.',
        );

        $this->assertSame(
            0,
            DB::table('orders')->where('status', 'completed')->whereNull('completed_at')->count(),
            'Pesanan selesai wajib memiliki completed_at.',
        );
        $this->assertSame(
            0,
            DB::table('orders')->where('status', '!=', 'completed')->whereNotNull('completed_at')->count(),
            'Hanya pesanan selesai yang memiliki completed_at.',
        );
        $this->assertSame(
            0,
            DB::table('orders')->where('status', 'cancelled')->whereNull('cancelled_at')->count(),
        );
        $this->assertSame(
            0,
            DB::table('orders')->where('status', '!=', 'cancelled')->whereNotNull('cancelled_at')->count(),
        );
        $this->assertSame(
            0,
            DB::table('orders')
                ->whereIn('status', ['submitted', 'pending', 'unpaid'])
                ->whereNotNull('processed_at')
                ->count(),
            'Pesanan submitted/pending/unpaid belum boleh memiliki processed_at.',
        );
        $this->assertSame(
            0,
            DB::table('orders')->where('status', 'processing')->whereNull('processed_at')->count(),
        );
        $this->assertSame(
            0,
            DB::table('orders')
                ->where('status', 'completed')
                ->where('payment_method', '!=', 'pay_later')
                ->whereNull('processed_at')
                ->count(),
            'Completed non-pay-later harus melalui processing terlebih dulu.',
        );
        $this->assertSame(
            0,
            DB::table('orders')
                ->where('payment_method', 'pay_later')
                ->whereNotNull('processed_at')
                ->count(),
        );
    }

    private function assertPaymentsAreConsistent(Carbon $now): void
    {
        $nowString = $now->toDateTimeString();

        $this->assertSame(
            0,
            DB::table('order_payments')
                ->where(function ($query) use ($nowString): void {
                    $query->where('payment_date', '>', $nowString)
                        ->orWhere('voided_at', '>', $nowString);
                })
                ->count(),
            'Pembayaran tidak boleh bertanggal masa depan.',
        );
        $this->assertSame(
            0,
            DB::table('order_payments as p')
                ->join('orders as o', 'o.id', '=', 'p.order_id')
                ->whereRaw('p.payment_date < o.created_at')
                ->count(),
            'Pembayaran tidak boleh mendahului pembuatan pesanan.',
        );
        $this->assertSame(
            0,
            DB::table('order_payments')
                ->whereNotNull('voided_at')
                ->whereColumn('voided_at', '<', 'payment_date')
                ->count(),
            'Void tidak boleh mendahului pembayaran.',
        );
        $this->assertSame(
            0,
            DB::table('order_payments')->where('amount', '<=', 0)->count(),
        );
        $this->assertSame(
            0,
            DB::table('order_payments')->whereNull('cashier_id')->count(),
            'Pembayaran piutang harus mencatat kasir/admin.',
        );
        $this->assertSame(
            0,
            DB::table('order_payments as p')
                ->join('orders as o', 'o.id', '=', 'p.order_id')
                ->where('o.payment_method', '!=', 'pay_later')
                ->count(),
            'Hanya piutang yang memiliki baris pembayaran.',
        );
        $this->assertSame(
            0,
            DB::table('orders as o')
                ->where('o.payment_method', 'pay_later')
                ->where(function ($query): void {
                    $query->whereRaw(
                        '(o.status = \'completed\' and (select coalesce(sum(amount), 0) from order_payments p where p.order_id = o.id and p.voided_at is null) < o.total_amount)'
                    )->orWhereRaw(
                        '(o.status = \'unpaid\' and (select coalesce(sum(amount), 0) from order_payments p where p.order_id = o.id and p.voided_at is null) >= o.total_amount)'
                    );
                })
                ->count(),
            'Status piutang harus sesuai total pembayaran aktif.',
        );
        $this->assertSame(
            0,
            DB::table('order_payments as p')
                ->join('orders as o', 'o.id', '=', 'p.order_id')
                ->where('p.voided_at', 'is not null')
                ->where('o.status', 'cancelled')
                ->count(),
        );
        $this->assertSame(
            0,
            DB::table('batch_payments')
                ->where(function ($query) use ($nowString): void {
                    $query->where('payment_date', '>', $nowString)->orWhere('amount', '<=', 0);
                })
                ->count(),
        );
        $this->assertSame(
            0,
            DB::table('batch_payments as p')
                ->join('ingredient_batches as b', 'b.id', '=', 'p.ingredient_batch_id')
                ->whereColumn('p.payment_date', '<', 'b.received_at')
                ->count(),
            'Pembayaran supplier tidak boleh mendahului penerimaan batch.',
        );
        $this->assertSame(
            0,
            DB::table('ingredient_batches as b')
                ->where(function ($query): void {
                    $query->whereRaw(
                        "(b.payment_status = 'paid' and (b.total_cost <= 0 or (select coalesce(sum(p.amount), 0) from batch_payments p where p.ingredient_batch_id = b.id) < b.total_cost))"
                    )->orWhereRaw(
                        "(b.payment_status = 'unpaid' and b.total_cost > 0 and (select coalesce(sum(p.amount), 0) from batch_payments p where p.ingredient_batch_id = b.id) >= b.total_cost)"
                    );
                })
                ->count(),
            'Status pembayaran batch harus sesuai ledger pembayaran supplier.',
        );
        $this->assertSame(
            0,
            DB::selectOne(
                'select count(*) c from (select ingredient_batch_id, sum(amount) s from batch_payments group by ingredient_batch_id) x '
                .'join ingredient_batches b on b.id = x.ingredient_batch_id where x.s > b.total_cost'
            )->c,
            'Pembayaran supplier tidak boleh melebihi biaya batch.',
        );
    }

    private function assertAdjustmentsAreConsistent(Carbon $now): void
    {
        $nowString = $now->toDateTimeString();

        $this->assertSame(
            0,
            DB::table('stock_adjustments')
                ->where(function ($query) use ($nowString): void {
                    $query->where('adjusted_at', '>', $nowString)
                        ->orWhereRaw('round(quantity_before + quantity, 3) <> round(quantity_after, 3)')
                        ->orWhereRaw("(adjustment_type = 'increase' and quantity <= 0)")
                        ->orWhereRaw("(adjustment_type = 'decrease' and quantity >= 0)");
                })
                ->count(),
            'Penyesuaian stok harus memakai tanda dan selisih yang benar.',
        );

        foreach (DB::table('stock_adjustments')->get(['code', 'adjusted_at']) as $adjustment) {
            $this->assertMatchesRegularExpression('/^ADJ-\d{6}-\d+$/', (string) $adjustment->code);
            $this->assertStringContainsString(
                Carbon::parse($adjustment->adjusted_at)->format('dmy'),
                (string) $adjustment->code,
            );
        }

        $this->assertSame(
            0,
            DB::table('stock_adjustments as a')
                ->whereNotExists(function ($query): void {
                    $query->select(DB::raw(1))
                        ->from('stock_movements as m')
                        ->whereColumn('m.stock_adjustment_id', 'a.id');
                })
                ->count(),
            'Setiap penyesuaian stok harus memiliki movement.',
        );
    }

    private function assertScenarioMixIsCovered(): void
    {
        $this->assertGreaterThan(0, DB::table('orders')->where('order_type', 'qr')->where('payment_method', 'cash')->where('status', 'submitted')->count(), 'Harus ada QR submitted tunai.');
        $this->assertGreaterThan(0, DB::table('orders')->where('order_type', 'qr')->where('payment_method', 'qris')->where('status', 'submitted')->count(), 'Harus ada QR submitted QRIS.');
        $this->assertGreaterThan(0, DB::table('orders')->where('order_type', 'qr')->where('payment_method', 'cash')->where('status', 'pending')->count(), 'Harus ada QR pending tunai.');
        $this->assertGreaterThan(0, DB::table('orders')->where('order_type', 'qr')->where('payment_method', 'qris')->where('status', 'pending')->count(), 'Harus ada QR pending QRIS.');
        $this->assertGreaterThan(
            0,
            DB::table('orders')
                ->where('order_type', 'qr')
                ->where('payment_method', 'qris')
                ->where('status', 'pending')
                ->where('qris_status', 'accepted')
                ->count(),
            'Harus ada QR pending QRIS yang sudah diterima kasir.',
        );
        $this->assertGreaterThan(0, DB::table('orders')->where('status', 'processing')->count(), 'Harus ada pesanan processing.');
        $this->assertGreaterThan(0, DB::table('orders')->where('status', 'completed')->count(), 'Harus ada pesanan completed.');
        $this->assertGreaterThan(0, DB::table('orders')->where('status', 'cancelled')->count(), 'Harus ada pesanan cancelled.');
        $this->assertGreaterThan(0, DB::table('orders')->where('status', 'unpaid')->count(), 'Harus ada piutang unpaid.');
        $this->assertGreaterThan(
            0,
            DB::table('orders as o')
                ->where('o.payment_method', 'pay_later')
                ->where('o.status', 'unpaid')
                ->whereRaw('(select coalesce(sum(p.amount), 0) from order_payments p where p.order_id = o.id and p.voided_at is null) > 0')
                ->count(),
            'Harus ada piutang dengan pembayaran sebagian.',
        );
        $this->assertGreaterThan(0, DB::table('order_payments')->whereNotNull('voided_at')->count(), 'Harus ada pembayaran yang di-void.');
        $this->assertGreaterThan(0, DB::table('stock_adjustments')->where('adjustment_type', 'increase')->count(), 'Harus ada penyesuaian stok increase.');
        $this->assertGreaterThan(0, DB::table('stock_adjustments')->where('adjustment_type', 'decrease')->count(), 'Harus ada penyesuaian stok decrease.');
        $this->assertGreaterThan(0, DB::table('stock_reservations')->count(), 'Harus ada riwayat reservasi QR.');
        $this->assertGreaterThan(0, DB::table('batch_payments')->count(), 'Harus ada pembayaran batch supplier.');
    }

    private function assertFreshQrOrdersSurviveReaperAndMenuRead(): void
    {
        $freshSubmittedIds = [];

        foreach (['cash', 'qris'] as $method) {
            $ids = DB::table('orders')
                ->where('order_type', 'qr')
                ->where('payment_method', $method)
                ->where('status', 'submitted')
                ->where('updated_at', '>', SubmittedOrderReaper::cutoff()->toDateTimeString())
                ->pluck('id')
                ->all();

            $this->assertNotEmpty(
                $ids,
                'Seed harus menyisakan QR submitted '.$method.' yang masih dalam TTL penerimaan.',
            );

            $this->assertGreaterThan(
                0,
                DB::table('stock_reservations')
                    ->whereIn('order_id', $ids)
                    ->where('status', 'active')
                    ->where('expires_at', '>', now()->toDateTimeString())
                    ->count(),
                'Reservasi QR submitted fresh '.$method.' harus aktif dan belum kedaluwarsa.',
            );

            $freshSubmittedIds[$method] = $ids;
        }

        app(SubmittedOrderReaper::class)->reapDue();

        // Request pelanggan nyata memicu jalur reaper oportunistik yang sama.
        $this->get(route('customer.menu'))->assertOk();

        foreach (['cash', 'qris'] as $method) {
            $this->assertGreaterThan(
                0,
                DB::table('orders')
                    ->where('order_type', 'qr')
                    ->where('payment_method', $method)
                    ->where('status', 'submitted')
                    ->where('updated_at', '>', SubmittedOrderReaper::cutoff()->toDateTimeString())
                    ->count(),
                'QR submitted '.$method.' harus tetap ada setelah reaper dan GET menu pelanggan.',
            );

            $this->assertSame(
                count($freshSubmittedIds[$method]),
                DB::table('orders')
                    ->whereIn('id', $freshSubmittedIds[$method])
                    ->where('status', 'submitted')
                    ->count(),
                'QR submitted fresh '.$method.' tidak boleh dibatalkan reaper.',
            );

            $this->assertGreaterThan(
                0,
                DB::table('stock_reservations')
                    ->whereIn('order_id', $freshSubmittedIds[$method])
                    ->where('status', 'active')
                    ->where('expires_at', '>', now()->toDateTimeString())
                    ->count(),
                'Reservasi QR submitted fresh '.$method.' harus tetap valid setelah reaper.',
            );
        }

        $freshPendingIds = DB::table('orders')
            ->where('order_type', 'qr')
            ->whereIn('payment_method', ['cash', 'qris'])
            ->where('status', 'pending')
            ->where('updated_at', '>', SubmittedOrderReaper::cutoff()->toDateTimeString())
            ->pluck('id')
            ->all();

        $this->assertNotEmpty($freshPendingIds, 'Seed harus memiliki QR pending fresh.');

        $this->assertGreaterThan(
            0,
            DB::table('stock_reservations')
                ->whereIn('order_id', $freshPendingIds)
                ->where('status', 'active')
                ->where('expires_at', '>', now()->toDateTimeString())
                ->count(),
            'Reservasi QR pending fresh harus tetap aktif dan belum kedaluwarsa.',
        );
    }

    private function withSeedEnvironment(string $start, string $end, string $ordersPerDay, callable $callback): void
    {
        $values = [
            'SEED_START_DATE' => $start,
            'SEED_END_DATE' => $end,
            'SEED_ORDERS_PER_DAY' => $ordersPerDay,
        ];
        $previous = [];

        foreach ($values as $key => $value) {
            $previous[$key] = [
                'server' => $_SERVER[$key] ?? null,
                'env' => $_ENV[$key] ?? null,
                'getenv' => getenv($key),
            ];
            $_SERVER[$key] = $value;
            $_ENV[$key] = $value;
            putenv($key.'='.$value);
        }

        try {
            $callback();
        } finally {
            foreach ($previous as $key => $state) {
                if ($state['server'] === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $state['server'];
                }
                if ($state['env'] === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $state['env'];
                }
                if ($state['getenv'] === false) {
                    putenv($key);
                } else {
                    putenv($key.'='.$state['getenv']);
                }
            }
        }
    }
}
