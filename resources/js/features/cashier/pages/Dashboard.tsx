/**
 * Dashboard kasir: ringkasan penjualan hari ini, pesanan aktif, dan transaksi terakhir.
 *
 * Data: props Inertia.
 * Side effects: navigasi Inertia (router.visit).
 */
import { router, Link, Head } from '@inertiajs/react';
import { Plus, ClipboardList, Clock } from 'lucide-react';
import LiveClock from '@/features/cashier/components/LiveClock';
import StatBar from '@/features/cashier/components/StatBar';
import OrderStatusText from '@/features/cashier/components/OrderStatusText';
import Money from '@/Components/Common/Money';
import type { CashierDashboardPageProps } from '@/types/pages';

export default function Dashboard({
    totalSales,
    transactionCount,
    activeOrders,
    recentTransactions,
}: CashierDashboardPageProps) {
    return (
        <>
            <Head title="Dashboard | MinePOS" />
            <div className="cashier-page">
                <div className="cashier-page__card">
                    {/* ── A. Header ── */}
                    <div className="cashier-dash__header">
                        <div className="cashier-dash__intro">
                            <h1 className="cashier-page__title">Dashboard</h1>
                            <p className="cashier-page__subtitle">Selamat datang, Kasir! Berikut ringkasan hari ini.</p>
                        </div>

                        {/* Date chip */}
                        <LiveClock />
                    </div>

                    {/* ── B. Stat Bar ── */}
                    <StatBar totalSales={totalSales} transactionCount={transactionCount} activeOrders={activeOrders} />

                    {/* ── C. Quick Actions ── */}
                    <div className="cashier-dash__actions">
                        <button
                            type="button"
                            onClick={() => router.visit(route('kasir.order.create'))}
                            className="cashier-btn"
                        >
                            <Plus size={16} aria-hidden="true" />
                            Pesanan Baru
                        </button>

                        <button
                            type="button"
                            onClick={() => router.visit(route('kasir.active-orders'))}
                            className="cashier-btn"
                            data-variant="secondary"
                        >
                            <ClipboardList size={16} aria-hidden="true" />
                            Lihat Pesanan
                        </button>

                        <button
                            type="button"
                            onClick={() => router.visit(route('kasir.order-history'))}
                            className="cashier-btn"
                            data-variant="secondary"
                        >
                            <Clock size={16} aria-hidden="true" />
                            Riwayat
                        </button>
                    </div>

                    {/* ── D. Transaksi Terbaru ── */}
                    <div>
                        {/* Section header */}
                        <div className="cashier-section-head">
                            <h2 className="cashier-section-title">Transaksi Terbaru</h2>
                            <Link href={route('kasir.order-history')} className="cashier-link">
                                Lihat Semua →
                            </Link>
                        </div>

                        {/* Table card */}
                        {/* The wrapper scrolls horizontally on narrow viewports, so it
                            must be keyboard-reachable; role/name expose it as a region. */}
                        <div
                            className="cashier-table-wrap"
                            role="region"
                            aria-label="Transaksi Terbaru"
                            tabIndex={0}
                        >
                            <table className="cashier-table">
                                <thead>
                                    <tr>
                                        {['ID Pesanan', 'Item', 'Total', 'Pembayaran', 'Status'].map(
                                            (heading, index) => (
                                                <th key={index}>{heading}</th>
                                            ),
                                        )}
                                    </tr>
                                </thead>
                                <tbody>
                                    {recentTransactions.length === 0 ? (
                                        <tr>
                                            <td colSpan={5} className="cashier-table__empty">
                                                Belum ada transaksi hari ini
                                            </td>
                                        </tr>
                                    ) : (
                                        recentTransactions.map((trx) => (
                                            <tr key={trx.id}>
                                                <td className="cashier-table__code">{trx.order_code}</td>
                                                <td>
                                                    <span className="cashier-table__truncate">
                                                        {trx.itemsSummary || '-'}
                                                    </span>
                                                </td>
                                                <td className="cashier-table__strong">
                                                    <Money value={trx.total_amount} />
                                                </td>
                                                <td className="cashier-table__capitalize">
                                                    {trx.payment_method || '-'}
                                                </td>
                                                <td>
                                                    <OrderStatusText status={trx.status} />
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </>
    );
}
