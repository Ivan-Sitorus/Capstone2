/**
 * Riwayat pesanan pelanggan dengan filter status server dan polling.
 *
 * Data: props Inertia (orders, filters, shared customer) + poll 30 detik +
 * sessionStorage.
 * Side effects: sinkronisasi cache identitas ke sesi server lalu reload
 * riwayat, Inertia GET filter status (server-side), Inertia polling.
 */
import { useEffect, useMemo, useRef } from 'react';
import { Head, router, usePage, usePoll } from '@inertiajs/react';
import { ClipboardList } from 'lucide-react';
import CustomerLayout from '@/Layouts/CustomerLayout';
import HistoryCard from '@/features/customer/components/HistoryCard';
import useCart from '@/features/customer/hooks/useCart';
import {
    clearCustomerSession,
    hasCachedTableMismatch,
    hasServerCustomerIdentity,
    hasValidCustomerIdentity,
    hydrateFromServerCustomer,
    readCustomerSession,
    syncIdentityToServer,
} from '@/features/customer/lib/customerSession';
import { reconcilePendingOrder } from '@/features/customer/lib/pendingOrder';
import { formatDate } from '@/helpers';
import { EmptyState, FilterChips, PageHeader, SectionLabel } from '@/Components/ui/ds';
import type { FilterChipItem } from '@/Components/ui/ds';
import Pagination from '@/Components/Common/Pagination';
import type { PaginatedResponse } from '@/types/api';
import type { CustomerHistoryPageProps, CustomerHistoryRow } from '@/types/pages';
import type { SharedProps } from '@/types/shared';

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

function normalizeTableCode(tableCode: string | null | undefined): string | null {
    const trimmed = typeof tableCode === 'string' ? tableCode.trim() : '';

    return trimmed === '' ? null : trimmed;
}

export default function CustomerRiwayat({ orders: paginator = null, filters }: CustomerHistoryProps) {
    const paginatorData = paginator?.data;
    const orders = useMemo(() => paginatorData ?? [], [paginatorData]);
    const totalOrders = paginator?.total ?? 0;
    const activeFilter = filters?.status ?? 'all';
    const { clearCart } = useCart();
    const page = usePage() as unknown as { props?: Partial<SharedProps> } | undefined;
    const serverCustomer = page?.props?.customer ?? null;
    const syncAttemptedRef = useRef(false);
    const redirectAttemptedRef = useRef(false);

    useEffect(() => {
        reconcilePendingOrder(orders, clearCart);
    }, [orders, clearCart]);

    useEffect(() => {
        const cached = readCustomerSession();

        if (hasServerCustomerIdentity(serverCustomer)) {
            hydrateFromServerCustomer(serverCustomer, cached);
            return;
        }

        if (redirectAttemptedRef.current) return;
        if (!hasValidCustomerIdentity(cached)) return;

        if (hasCachedTableMismatch(serverCustomer, cached)) {
            redirectAttemptedRef.current = true;
            clearCustomerSession();
            clearCart();

            const serverTableCode = normalizeTableCode(serverCustomer?.table_code);
            router.visit(route('customer.entry', serverTableCode ? { meja: serverTableCode } : undefined), {
                replace: true,
            });
            return;
        }

        if (syncAttemptedRef.current) return;

        syncAttemptedRef.current = true;

        void (async () => {
            try {
                await syncIdentityToServer(cached);
                router.reload({ only: ['orders', 'filters', 'customer'] });
            } catch (_) {
                // Riwayat tetap kosong; jangan reload agar tidak terjadi loop.
            }
        })();
    }, [serverCustomer, clearCart]);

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
