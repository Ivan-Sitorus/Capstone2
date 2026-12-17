/**
 * Riwayat pesanan pelanggan dengan filter status server dan polling.
 *
 * Data: props Inertia (orders, filters) + poll 30 detik + sessionStorage.
 * Side effects: Inertia GET filter status (server-side), Inertia polling.
 */
import { useEffect, useMemo } from 'react';
import { Head, router, usePoll } from '@inertiajs/react';
import { ClipboardList } from 'lucide-react';
import CustomerLayout from '@/Layouts/CustomerLayout';
import HistoryCard from '@/features/customer/components/HistoryCard';
import useCart from '@/features/customer/hooks/useCart';
import { reconcilePendingOrder } from '@/features/customer/lib/pendingOrder';
import { formatDate } from '@/helpers';
import { EmptyState, FilterChips, PageHeader, SectionLabel } from '@/Components/ui/ds';
import type { FilterChipItem } from '@/Components/ui/ds';
import Pagination from '@/Components/Common/Pagination';
import type { PaginatedResponse } from '@/types/api';
import type { CustomerHistoryPageProps, CustomerHistoryRow } from '@/types/pages';

const STATUS_FILTERS: readonly FilterChipItem[] = [
    { key: 'all', label: 'Semua' },
    { key: 'pending', label: 'Pending' },
    { key: 'processing', label: 'Diproses' },
    { key: 'completed', label: 'Selesai' },
];

type CustomerHistoryProps = Omit<CustomerHistoryPageProps, 'orders' | 'filters'> & {
    orders?: PaginatedResponse<CustomerHistoryRow> | null;
    filters?: CustomerHistoryPageProps['filters'];
};

function groupByDate(
    orders: CustomerHistoryRow[],
    fmtDate: (value: string) => string,
): Map<string, CustomerHistoryRow[]> {
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    const yesterday = new Date(today);
    yesterday.setDate(yesterday.getDate() - 1);
    const groups = new Map<string, CustomerHistoryRow[]>();

    orders.forEach((order) => {
        const date = new Date(order.created_at);
        date.setHours(0, 0, 0, 0);
        const time = date.getTime();
        const key =
            time === today.getTime()
                ? 'HARI INI'
                : time === yesterday.getTime()
                  ? 'KEMARIN'
                  : fmtDate(order.created_at).toUpperCase();
        const group = groups.get(key);
        if (group) group.push(order);
        else groups.set(key, [order]);
    });

    return groups;
}

export default function CustomerRiwayat({ orders: paginator = null, filters }: CustomerHistoryProps) {
    const paginatorData = paginator?.data;
    const orders = useMemo(() => paginatorData ?? [], [paginatorData]);
    const totalOrders = paginator?.total ?? 0;
    const activeFilter = filters?.status ?? 'all';
    const { clearCart } = useCart();

    useEffect(() => {
        reconcilePendingOrder(orders, clearCart);
    }, [orders, clearCart]);

    const shouldPoll = orders.some((order) => order.status !== 'completed');
    const { start, stop } = usePoll(30_000, { only: ['orders'] }, { autoStart: false, keepAlive: false });

    useEffect(() => {
        if (shouldPoll) start();
        else stop();
    }, [shouldPoll, start, stop]);

    function handleFilterChange(key: string): void {
        router.get(
            route('customer.history'),
            { status: key === 'all' ? undefined : key },
            { preserveState: true, preserveScroll: true, replace: true, only: ['orders', 'filters'] },
        );
    }

    const grouped = groupByDate(orders, formatDate);

    return (
        <CustomerLayout activeTab="riwayat">
            <Head>
                <title>Riwayat Pesanan - MinePOS</title>
            </Head>

            <div className="history-page">
                <PageHeader
                    center
                    flush
                    titleVariant="eyebrow"
                    title="Riwayat"
                    subtitle={`Total Pesanan: ${totalOrders}`}
                />

                <FilterChips
                    items={STATUS_FILTERS}
                    value={activeFilter}
                    onChange={handleFilterChange}
                    layout="equal"
                    className="history-tabs"
                    label="Filter status pesanan"
                />

                {orders.length === 0 ? (
                    <EmptyState
                        icon={<ClipboardList size={30} strokeWidth={1.5} />}
                        title="Belum ada pesanan"
                        description="Pesanan kamu akan muncul di sini"
                    />
                ) : (
                    Array.from(grouped.entries()).map(([dateLabel, groupOrders]) => (
                        <div key={dateLabel} className="history-group">
                            <SectionLabel as="span" className="history-group__label">
                                {dateLabel}
                            </SectionLabel>

                            {groupOrders.map((order) => (
                                <HistoryCard key={order.id} order={order} />
                            ))}
                        </div>
                    ))
                )}

                <Pagination paginator={paginator} />
            </div>
        </CustomerLayout>
    );
}
