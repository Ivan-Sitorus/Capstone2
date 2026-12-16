/**
 * Status pesanan pelanggan kanonik untuk alur tunai maupun QRIS.
 *
 * Data: props Inertia (order) + poll 15 detik.
 * Side effects: Inertia polling (reload props order), rekonsiliasi keranjang.
 */
import { useEffect } from 'react';
import type { ReactNode } from 'react';
import { router, usePoll } from '@inertiajs/react';
import CustomerLayout from '@/Layouts/CustomerLayout';
import useCart from '@/features/customer/hooks/useCart';
import { reconcilePendingOrder } from '@/features/customer/lib/pendingOrder';
import { formatDate, formatTime } from '@/helpers';
import { BodyText, Button, Card, CardTitle, MoneyText, PageTitle, Subtitle } from '@/Components/ui/ds';
import type { CustomerOrderStatusOrder, CustomerOrderStatusPageProps } from '@/types/pages';

type StatusTone = 'warning' | 'info' | 'success' | 'danger';

interface StatusPresentation {
    icon: string;
    label: string;
    description: string;
    tone: StatusTone;
}

const PAYMENT_METHOD_LABEL: Record<string, string> = {
    cash: 'Tunai',
    qris: 'QRIS',
    transfer: 'Transfer',
    pay_later: 'Bayar Nanti',
};

function resolvePresentation(
    order: CustomerOrderStatusOrder,
    isRejected: boolean,
    isAwaitingConfirmation: boolean,
): StatusPresentation {
    if (isRejected) {
        return {
            icon: '✕',
            label: 'Bukti Pembayaran Ditolak',
            description: 'Silakan upload ulang bukti pembayaran yang valid.',
            tone: 'danger',
        };
    }

    switch (order.status) {
        case 'submitted':
            return order.payment_method === 'cash'
                ? {
                      icon: '⏳',
                      label: 'Menunggu Konfirmasi Kasir',
                      description:
                          'Silakan tunjukkan pesanan ini ke kasir dan lakukan pembayaran tunai. Mohon tunggu konfirmasi kasir.',
                      tone: 'warning',
                  }
                : {
                      icon: '⏳',
                      label: 'Menunggu Konfirmasi Kasir',
                      description: 'Pesanan Anda sedang menunggu konfirmasi kasir. Mohon tunggu beberapa saat.',
                      tone: 'warning',
                  };
        case 'pending':
            return isAwaitingConfirmation
                ? {
                      icon: '⏳',
                      label: 'Menunggu Konfirmasi Kasir',
                      description: 'Pesanan Anda sedang menunggu konfirmasi kasir. Mohon tunggu beberapa saat.',
                      tone: 'warning',
                  }
                : {
                      icon: '✓',
                      label: 'Menunggu Diproses',
                      description: 'Pesanan Anda telah diterima kasir dan akan segera diproses. Mohon tunggu beberapa saat.',
                      tone: 'info',
                  };
        case 'processing':
            return {
                icon: '✅',
                label: 'Pembayaran Dikonfirmasi!',
                description: 'Pesanan Anda sedang diproses.',
                tone: 'info',
            };
        case 'completed':
            return {
                icon: '🎉',
                label: 'Pesanan Selesai!',
                description: 'Silakan ambil pesanan Anda di kasir.',
                tone: 'success',
            };
        case 'cancelled':
            return {
                icon: '✕',
                label: 'Pesanan Dibatalkan',
                description: 'Pesanan ini telah dibatalkan. Silakan buat pesanan baru atau periksa riwayat pesanan Anda.',
                tone: 'danger',
            };
        case 'unpaid':
            return {
                icon: '⏳',
                label: 'Menunggu Pembayaran',
                description: 'Pesanan ini menunggu pembayaran.',
                tone: 'warning',
            };
        default:
            return {
                icon: '⏳',
                label: 'Menunggu Pembayaran',
                description: 'Status pesanan Anda akan segera diperbarui.',
                tone: 'warning',
            };
    }
}

export default function OrderStatus({ order }: CustomerOrderStatusPageProps) {
    const { clearCart } = useCart();

    useEffect(() => {
        reconcilePendingOrder([order], clearCart);
    }, [order, clearCart]);

    const isAwaitingAcceptance = order.status === 'submitted' || order.status === 'pending';
    const isAccepted = order.qris_status === 'accepted';
    const isRejected =
        isAwaitingAcceptance && !isAccepted && (order.qris_status === 'rejected' || Boolean(order.rejection_note));
    const isQrisUnaccepted =
        order.payment_method === 'qris' && isAwaitingAcceptance && !isAccepted && !isRejected;
    const isAwaitingConfirmation =
        order.status === 'submitted' || (order.status === 'pending' && isQrisUnaccepted);
    const proofSubmitted = isQrisUnaccepted && order.qris_status === 'proof_submitted';

    const isTerminal = order.status === 'completed' || order.status === 'cancelled';
    const shouldPoll = !isTerminal && !isRejected;
    const { start, stop } = usePoll(15_000, { only: ['order'] }, { autoStart: false, keepAlive: false });

    useEffect(() => {
        if (shouldPoll) start();
        else stop();
    }, [shouldPoll, start, stop]);

    const presentation = resolvePresentation(order, isRejected, isAwaitingConfirmation);
    const paymentLabel = order.payment_method ? (PAYMENT_METHOD_LABEL[order.payment_method] ?? '-') : '-';
    const note = order.rejection_note && (isRejected || order.status === 'cancelled') ? order.rejection_note : null;

    const rows: Array<[string, ReactNode]> = [
        ['Tanggal', `${formatTime(order.created_at)} - ${formatDate(order.created_at)}`],
    ];
    if (order.table_number) {
        rows.push(['Meja', order.table_number]);
    }
    rows.push(['Metode', paymentLabel]);
    rows.push(['Total', <MoneyText key="total" value={order.total_amount} />]);

    return (
        <CustomerLayout activeTab="riwayat">
            <div className="order-status">
                <Card className="order-status__card" padding="none" data-tone={presentation.tone}>
                    <div className="order-status__icon" aria-hidden="true">
                        {presentation.icon}
                    </div>
                    <PageTitle as="h1" inheritColor className="order-status__label">
                        {presentation.label}
                    </PageTitle>
                    <Subtitle className="order-status__code">{order.order_code}</Subtitle>
                    <BodyText className="order-status__desc">{presentation.description}</BodyText>
                    {shouldPoll && (
                        <Subtitle className="order-status__hint">Halaman ini otomatis update setiap 15 detik</Subtitle>
                    )}
                </Card>

                {note && (
                    <div className="notice order-status__notice" data-tone="danger" role="alert">
                        <p className="notice__title">Alasan:</p>
                        <p>{note}</p>
                    </div>
                )}

                <Card className="order-status__detail" padding="none">
                    <CardTitle as="span" className="order-status__detail-title">
                        Detail Pesanan
                    </CardTitle>

                    <div className="order-status__rows">
                        {rows.map(([label, value]) => (
                            <div className="order-status__row" key={label}>
                                <span className="order-status__row-label">{label}</span>
                                <span className="order-status__row-value">{value}</span>
                            </div>
                        ))}
                    </div>

                    <div className="order-status__items">
                        <span className="order-status__row-label">Item</span>
                        {order.items.length > 0 ? (
                            <ul className="order-status__item-list">
                                {order.items.map((item, index) => (
                                    <li className="order-status__item" key={`${item.name}-${index}`}>
                                        <span className="order-status__item-name">
                                            <strong>{item.quantity}×</strong> {item.name}
                                        </span>
                                        <span className="order-status__item-subtotal">
                                            <MoneyText value={item.subtotal} />
                                        </span>
                                    </li>
                                ))}
                            </ul>
                        ) : (
                            <span className="order-status__row-value">-</span>
                        )}
                    </div>
                </Card>

                <div className="order-status__actions">
                    {isRejected ? (
                        <Button
                            size="lg"
                            block
                            onClick={() => router.visit(route('customer.payment.qris', { order: order.public_id }))}
                        >
                            Upload Ulang Bukti
                        </Button>
                    ) : isAwaitingConfirmation ? (
                        <>
                            <Button size="lg" block onClick={() => router.visit(route('customer.history'))}>
                                Oke
                            </Button>
                            {isQrisUnaccepted && !proofSubmitted && (
                                <Button
                                    variant="secondary"
                                    size="lg"
                                    block
                                    onClick={() =>
                                        router.visit(route('customer.payment.qris', { order: order.public_id }))
                                    }
                                >
                                    Upload Bukti Pembayaran (opsional)
                                </Button>
                            )}
                            {proofSubmitted && (
                                <Subtitle as="p" className="order-status__note" role="status">
                                    Bukti pembayaran sudah dikirim. Menunggu verifikasi kasir.
                                </Subtitle>
                            )}
                        </>
                    ) : order.status === 'completed' ? (
                        <Button size="lg" block onClick={() => router.visit(route('customer.menu'))}>
                            Pesan Lagi
                        </Button>
                    ) : order.status === 'cancelled' ? (
                        <Button size="lg" block onClick={() => router.visit(route('customer.history'))}>
                            Kembali ke Riwayat
                        </Button>
                    ) : (
                        <Button size="lg" block onClick={() => router.visit(route('customer.history'))}>
                            Lihat Riwayat
                        </Button>
                    )}
                </div>
            </div>
        </CustomerLayout>
    );
}
