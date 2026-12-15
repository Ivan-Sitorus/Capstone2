/**
 * Status pesanan pelanggan dengan polling sampai selesai atau dibatalkan.
 *
 * Data: props Inertia (order) + poll 30 detik.
 * Side effects: Inertia polling (reload props order).
 *
 * Catatan kontrak: `CustomerOrderController::status()` hanya mengirim id,
 * kode, status, total, metode bayar, dan waktu dibuat. Payload tidak memuat
 * ringkasan item, jadi baris Item memakai fallback '-' yang sama dengan baris
 * metode bayar bila nilainya kosong.
 */
import { useEffect } from 'react';
import type { ReactNode } from 'react';
import { router, usePoll } from '@inertiajs/react';
import CustomerLayout from '@/Layouts/CustomerLayout';
import useCart from '@/features/customer/hooks/useCart';
import { reconcilePendingOrder } from '@/features/customer/lib/pendingOrder';
import { formatDate, formatTime } from '@/helpers';
import { Button, Card, CardTitle, MoneyText, PageTitle, Subtitle } from '@/Components/ui/ds';
import type { CustomerOrderStatusPageProps } from '@/types/pages';

interface StatusPresentation {
    icon: string;
    label: string;
    tone: string;
}

const STATUS_CONFIG: Record<string, StatusPresentation> = {
    submitted: { icon: '⏳', label: 'Menunggu Konfirmasi Kasir', tone: 'warning' },
    pending: { icon: '✓', label: 'Pesanan Diterima Kasir', tone: 'info' },
    confirmed: { icon: '✓', label: 'Pesanan Dikonfirmasi', tone: 'success' },
    preparing: { icon: '👨‍🍳', label: 'Sedang Diproses', tone: 'info' },
    processing: { icon: '👨‍🍳', label: 'Sedang Diproses', tone: 'info' },
    ready: { icon: '🛎', label: 'Siap Diambil', tone: 'success' },
    completed: { icon: '✅', label: 'Selesai', tone: 'success' },
    cancelled: { icon: '✕', label: 'Dibatalkan', tone: 'danger' },
};

const DEFAULT_STATUS: StatusPresentation = {
    icon: '⏳',
    label: 'Menunggu Pembayaran',
    tone: 'warning',
};

export default function OrderStatus({ order }: CustomerOrderStatusPageProps) {
    const config = STATUS_CONFIG[order.status] ?? DEFAULT_STATUS;
    const { clearCart } = useCart();

    useEffect(() => {
        reconcilePendingOrder([order], clearCart);
    }, [order, clearCart]);

    const shouldPoll = !['completed', 'cancelled'].includes(order.status);
    const { start, stop } = usePoll(30_000, { only: ['order'] }, { autoStart: false, keepAlive: false });

    useEffect(() => {
        if (shouldPoll) start();
        else stop();
    }, [shouldPoll, start, stop]);

    const rows: Array<[string, ReactNode]> = [
        ['Tanggal', `${formatTime(order.created_at)} - ${formatDate(order.created_at)}`],
        ['Item', '-'],
        ['Metode', order.payment_method ? order.payment_method.toUpperCase() : '-'],
        ['Total', <MoneyText key="total" value={order.total_amount} />],
    ];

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

                    {rows.map(([label, value]) => (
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
