/**
 * Status pesanan pelanggan dengan polling sampai selesai atau dibatalkan.
 *
 * Data: props Inertia (order) + poll 30 detik.
 * Side effects: Inertia polling (reload props order).
 */
import { useEffect } from 'react';
import { router, usePoll } from '@inertiajs/react';
import CustomerLayout from '@/Layouts/CustomerLayout';
import useCart from '@/features/customer/hooks/useCart';
import { reconcilePendingOrder } from '@/features/customer/lib/pendingOrder';
import { formatDate, formatTime } from '@/helpers';
import { Button, Card, CardTitle, MoneyText, PageTitle, Subtitle } from '@/Components/ui/ds';

const STATUS_CONFIG = {
    pending: { icon: '⏳', label: 'Menunggu Pembayaran', tone: 'warning' },
    confirmed: { icon: '✓', label: 'Pesanan Dikonfirmasi', tone: 'success' },
    preparing: { icon: '👨‍🍳', label: 'Sedang Diproses', tone: 'info' },
    processing: { icon: '👨‍🍳', label: 'Sedang Diproses', tone: 'info' },
    ready: { icon: '🛎', label: 'Siap Diambil', tone: 'success' },
    completed: { icon: '✅', label: 'Selesai', tone: 'success' },
    cancelled: { icon: '✕', label: 'Dibatalkan', tone: 'danger' },
};

export default function OrderStatus({ order }) {
    const config = STATUS_CONFIG[order.status] ?? STATUS_CONFIG.pending;
    const { clearCart } = useCart();

    useEffect(() => {
        reconcilePendingOrder([order], clearCart);
    }, [order, clearCart]);

    const shouldPoll = !['completed', 'cancelled'].includes(order.status);
    const { start, stop } = usePoll(
        30_000,
        { only: ['order'] },
        { autoStart: false, keepAlive: false },
    );

    useEffect(() => {
        if (shouldPoll) start();
        else stop();
    }, [shouldPoll, start, stop]);

    return (
        <CustomerLayout activeTab="riwayat">
            <div className="order-status">
                <Card className="order-status__card" padding="none" data-tone={config.tone}>
                    <div className="order-status__icon" aria-hidden="true">
                        {config.icon}
                    </div>
                    <PageTitle as="div" inheritColor className="order-status__label">
                        {config.label}
                    </PageTitle>
                    <Subtitle className="order-status__code">{order.order_code}</Subtitle>
                </Card>

                <Card className="order-status__detail" padding="none">
                    <CardTitle as="span" className="order-status__detail-title">
                        Detail Pesanan
                    </CardTitle>

                    {[
                        [
                            'Tanggal',
                            `${formatTime(order.created_at)} - ${formatDate(order.created_at)}`,
                        ],
                        ['Item', order.itemsSummary],
                        [
                            'Metode',
                            order.payment_method ? order.payment_method.toUpperCase() : '-',
                        ],
                        ['Total', <MoneyText key="total" value={order.total_amount} />],
                    ].map(([label, value]) => (
                        <div className="order-status__row" key={label}>
                            <span className="order-status__row-label">{label}</span>
                            <span className="order-status__row-value">{value}</span>
                        </div>
                    ))}
                </Card>

                <Button block onClick={() => router.visit(route('customer.menu'))}>
                    Pesan Lagi
                </Button>
            </div>
        </CustomerLayout>
    );
}
