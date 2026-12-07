/**
 * Riwayat pesanan kasir dengan pencarian, filter tanggal, dan pagination.
 *
 * Data: props Inertia (orders, filters).
 * Side effects: query string Inertia (router.get), reload props.
 */
import { useState, useRef, useEffect } from 'react';
import type { ChangeEvent } from 'react';
import { router, Link, Head } from '@inertiajs/react';
import { Calendar, CreditCard, ChevronDown } from 'lucide-react';
import OrderStatusText from '@/features/cashier/components/OrderStatusText';
import Money from '@/Components/Common/Money';
import SearchBox from '@/Components/Common/SearchBox';
import { formatDate, formatTime } from '@/helpers';
import type { PaymentMethod } from '@/types/models';
import type { CashierOrderHistoryPageProps, OrderHistoryRow } from '@/types/pages';

const METHOD_LABELS: Partial<Record<PaymentMethod, string>> = {
    cash: 'Tunai',
    qris: 'QRIS',
    pay_later: 'Bayar Nanti',
};

const TODAY = new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Jakarta' });

const COLUMNS = ['ID Pesanan', 'Tanggal', 'Waktu', 'Total', 'Pembayaran', 'Kasir', 'Status', 'Aksi'];

type SearchOverride = Partial<Record<'search' | 'date' | 'method', string>>;

export default function OrderHistory({ orders, filters }: CashierOrderHistoryPageProps) {
    // orders adalah objek paginator Laravel: { data: [], links: {}, meta: {} }
    const rows = orders.data ?? [];
    const prevUrl = orders.prev_page_url ?? null;
    const nextUrl = orders.next_page_url ?? null;
    const currPage = orders.current_page ?? 1;
    const lastPage = orders.last_page ?? 1;

    const [search, setSearch] = useState(filters.search ?? '');
    const [date, setDate] = useState(filters.date ?? TODAY);
    const [method, setMethod] = useState(filters.method ?? '');
    const searchTimer = useRef<ReturnType<typeof setTimeout> | null>(null);

    // Ambil data fresh saat halaman dibuka: hindari snapshot stale dari cache prefetch
    useEffect(() => {
        router.reload({ only: ['orders'] });
    }, []);

    function apply(overrides: SearchOverride = {}) {
        const params: Record<string, string> = { search, date, method, ...overrides };
        Object.keys(params).forEach((key) => {
            const value = params[key];
            if (value === '') delete params[key];
        });
        router.get(route('kasir.order-history'), params, { preserveState: true, replace: true });
    }

    function handleSearch(value: string) {
        setSearch(value);
        if (searchTimer.current !== null) clearTimeout(searchTimer.current);
        searchTimer.current = setTimeout(() => apply({ search: value }), 400);
    }

    function handleDate(event: ChangeEvent<HTMLInputElement>) {
        const value = event.target.value;
        setDate(value);
        apply({ date: value });
    }

    function handleMethod(event: ChangeEvent<HTMLSelectElement>) {
        const value = event.target.value;
        setMethod(value);
        apply({ method: value });
    }

    return (
        <>
            <Head title="Riwayat Pesanan | MinePOS" />
            <div className="cashier-page">
                <div className="cashier-page__card">
                    {/* ── Kepala ── */}
                    <div className="cashier-page__header">
                        <h1 className="cashier-page__title">Riwayat Pesanan</h1>
                        <p className="cashier-page__subtitle">Lihat semua transaksi yang telah selesai</p>
                    </div>

                    {/* ── Bilah alat ── */}
                    <div className="history__toolbar">
                        {/* Pencarian */}
                        <SearchBox
                            className="history__search"
                            value={search}
                            onChange={handleSearch}
                            placeholder="Cari transaksi..."
                            label="Cari transaksi"
                        />

                        {/* Tanggal */}
                        <div className="history__field">
                            <span className="history__icon" aria-hidden="true">
                                <Calendar size={16} />
                            </span>
                            <input
                                type="date"
                                value={date}
                                onChange={handleDate}
                                aria-label="Tanggal transaksi"
                                className="cashier-input"
                            />
                        </div>

                        {/* Metode pembayaran */}
                        <div className="history__field">
                            <span className="history__icon" aria-hidden="true">
                                <CreditCard size={16} />
                            </span>
                            <select
                                value={method}
                                onChange={handleMethod}
                                aria-label="Metode pembayaran"
                                className="cashier-select"
                            >
                                <option value="">Semua Metode</option>
                                <option value="cash">Tunai</option>
                                <option value="qris">QRIS</option>
                            </select>
                            <span className="history__chevron" aria-hidden="true">
                                <ChevronDown size={14} />
                            </span>
                        </div>
                    </div>

                    {/* ── Kartu tabel ── */}
                    <div className="cashier-table-wrap">
                        <table className="history-table">
                            <thead>
                                <tr>
                                    {COLUMNS.map((label) => (
                                        <th key={label}>{label}</th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {rows.length === 0 ? (
                                    <tr>
                                        <td colSpan={COLUMNS.length} className="history__empty">
                                            Tidak ada data riwayat pesanan
                                        </td>
                                    </tr>
                                ) : (
                                    rows.map((order) => <OrderRow key={order.id} order={order} />)
                                )}
                            </tbody>
                        </table>
                    </div>

                    {/* Paginasi */}
                    {lastPage > 1 && (
                        <div className="cashier-pagination">
                            <span className="cashier-pagination__info">
                                Halaman {currPage} dari {lastPage}
                            </span>
                            <div className="cashier-pagination__actions">
                                {prevUrl && (
                                    <Link href={prevUrl} className="cashier-pagination__link">
                                        ← Sebelumnya
                                    </Link>
                                )}
                                {nextUrl && (
                                    <Link href={nextUrl} className="cashier-pagination__link" data-primary="true">
                                        Berikutnya →
                                    </Link>
                                )}
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </>
    );
}

function OrderRow({ order }: { order: OrderHistoryRow }) {
    const methodLabel =
        (order.payment_method ? METHOD_LABELS[order.payment_method] : undefined) ?? order.payment_method ?? '-';

    return (
        <tr>
            <td className="history-table__code">{order.order_code}</td>
            <td>{formatDate(order.created_at)}</td>
            <td>{formatTime(order.created_at)}</td>
            <td className="history-table__strong">
                <Money value={order.total_amount} />
            </td>
            <td>{methodLabel}</td>
            <td>
                <span className="history-table__cashier">{order.cashier_name ?? '-'}</span>
            </td>
            <td>
                <OrderStatusText status={order.status} />
            </td>
            <td>
                <Link href={route('kasir.order.show', { order: order.public_id })} className="cashier-link">
                    Detail
                </Link>
            </td>
        </tr>
    );
}
