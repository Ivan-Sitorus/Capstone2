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
import { readCustomerSession } from '@/features/customer/lib/customerSession';
import { reconcilePendingOrder } from '@/features/customer/lib/pendingOrder';
import { formatDate, formatTime } from '@/helpers';
import {
    Button,
    EmptyState,
    FilterChips,
    MoneyText,
    PageHeader,
    PageTitle,
    SectionLabel,
    Subtitle,
} from '@/Components/ui/ds';
import type { FilterChipItem } from '@/Components/ui/ds';
import Modal from '@/Components/ui/ds/Modal';
import Pagination from '@/Components/Common/Pagination';
import type { PaginatedResponse } from '@/types/api';
import type { CustomerHistoryPageProps, CustomerHistoryRow } from '@/types/pages';

const STATUS_FILTERS: readonly FilterChipItem[] = [
    { key: 'all', label: 'Semua' },
    { key: 'pending', label: 'Pending' },
    { key: 'processing', label: 'Diproses' },
    { key: 'completed', label: 'Selesai' },
];

const METHOD_LABEL: Record<string, string> = { cash: 'Tunai', qris: 'QRIS' };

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
    const [receiptOrder, setReceiptOrder] = useState<CustomerHistoryRow | null>(null);
    const { clearCart } = useCart();

    useEffect(() => {
        reconcilePendingOrder(orders, clearCart);
    }, [orders, clearCart]);

    const sessionName = readCustomerSession()?.name ?? null;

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
                                <HistoryCard key={order.id} order={order} onDetail={setReceiptOrder} />
                            ))}
                        </div>
                    ))
                )}

                <Pagination paginator={paginator} />
            </div>

            {receiptOrder && (
                <Modal
                    open
                    onClose={() => setReceiptOrder(null)}
                    title="Struk Pesanan"
                    presentation="sheet"
                    footer={
                        <Button block onClick={() => setReceiptOrder(null)}>
                            Tutup
                        </Button>
                    }
                >
                    <div className="receipt__head">
                        <PageTitle as="span" compact>
                            MinePOS
                        </PageTitle>
                    </div>

                    <div className="receipt__divider" />

                    <div className="about-meta">
                        {[
                            { label: 'No. Pesanan', value: receiptOrder.order_code },
                            {
                                label: 'Tanggal',
                                value: `${formatDate(receiptOrder.created_at)}, ${formatTime(receiptOrder.created_at)}`,
                            },
                            {
                                label: 'Pelanggan',
                                value: receiptOrder.customer_name ?? sessionName ?? '-',
                            },
                            {
                                label: 'Pembayaran',
                                value: receiptOrder.payment_method
                                    ? (METHOD_LABEL[receiptOrder.payment_method] ?? '-')
                                    : '-',
                            },
                        ].map((row) => (
                            <div className="receipt-row" key={row.label}>
                                <span className="receipt-row__label">{row.label}</span>
                                <span className="receipt-row__value">{row.value}</span>
                            </div>
                        ))}
                    </div>

                    <div className="receipt__divider" />

                    <div className="receipt__items">
                        <div className="receipt-row" aria-hidden="true">
                            <span className="receipt-row__label">ITEM</span>
                            <span className="receipt-row__label">QTY · HARGA</span>
                        </div>
                        {(receiptOrder.items ?? []).map((item, index) => (
                            <div className="receipt-item" key={`${item.name}-${index}`}>
                                <div className="receipt-item__line">
                                    <span className="receipt-item__name">{item.name}</span>
                                    <span className="receipt-item__subtotal">
                                        <MoneyText value={item.subtotal} />
                                    </span>
                                </div>
                                <div className="receipt-item__meta">{item.quantity}×</div>
                            </div>
                        ))}
                    </div>

                    <div className="receipt__divider" />

                    <div className="receipt-row" data-muted="true">
                        <span className="receipt-row__label">Subtotal</span>
                        <span className="receipt-row__value">
                            <MoneyText value={receiptOrder.total_amount} />
                        </span>
                    </div>

                    <div className="summary__total receipt-modal__total">
                        <span>Total</span>
                        <MoneyText value={receiptOrder.total_amount} />
                    </div>

                    <Subtitle className="receipt-modal__thanks">Terima kasih sudah memesan!</Subtitle>
                </Modal>
            )}
        </CustomerLayout>
    );
}
