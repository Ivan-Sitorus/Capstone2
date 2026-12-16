/**
 * Riwayat pesanan pelanggan dengan polling status.
 *
 * Data: props Inertia + poll 30 detik + sessionStorage.
 */
import { useState, useEffect, useMemo } from 'react';
import { Head, usePoll } from '@inertiajs/react';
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

type CustomerHistoryProps = Omit<CustomerHistoryPageProps, 'orders'> & {
    orders?: PaginatedResponse<CustomerHistoryRow> | null;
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

export default function CustomerRiwayat({ orders: paginator = null }: CustomerHistoryProps) {
    const paginatorData = paginator?.data;
    const orders = useMemo(() => paginatorData ?? [], [paginatorData]);
    const totalOrders = paginator?.total ?? 0;
    const [activeTab, setActiveTab] = useState('all');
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

    // Filter status bersifat page-local: hanya menyaring baris pada halaman
    // paginator saat ini. `Total Pesanan` dan pagination tetap global.
    const filteredOrders = orders.filter((order) => {
        if (activeTab === 'all') return true;
        // Tab Pending mencakup pesanan yang belum diterima kasir (submitted)
        // maupun yang sudah diterima dan menunggu diproses (pending).
        if (activeTab === 'pending') return order.status === 'submitted' || order.status === 'pending';
        return order.status === activeTab;
    });

    const grouped = groupByDate(filteredOrders, formatDate);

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
                    value={activeTab}
                    onChange={setActiveTab}
                    layout="equal"
                    className="history-tabs"
                    label="Filter status pesanan"
                />

                {filteredOrders.length === 0 ? (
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
