/**
 * Halaman struk/status pesanan terpadu untuk pemilik pesanan maupun tautan
 * publik (`/pesanan/{order}`).
 *
 * Data: props Inertia (order, cafe, receiptUrl, isOwner) sesuai
 * `ReceiptPageProps`.
 * Side effects: polling 15 detik untuk pemilik pada status aktif, rekonsiliasi
 * keranjang untuk pemilik, navigasi aksi bawah untuk pemilik.
 */
import { useEffect } from 'react';
import type { ReactNode } from 'react';
import { Head, router, usePoll } from '@inertiajs/react';
import { MapPin, MessageCircle, Phone } from 'lucide-react';
import CafeLogo from '@/Components/Common/CafeLogo';
import useCart from '@/features/customer/hooks/useCart';
import { reconcilePendingOrder } from '@/features/customer/lib/pendingOrder';
import { formatDate, formatRupiah, formatTime } from '@/helpers';
import { BodyText, Button, Card, CardTitle, MoneyText, PageTitle, SectionLabel, Subtitle } from '@/Components/ui/ds';
import type { OrderStatus } from '@/types/models';
import type { ReceiptOrder, ReceiptPageProps } from '@/types/pages';

type StatusTone = 'warning' | 'info' | 'success' | 'danger' | 'neutral';

/**
 * `confirmed` bukan anggota `OrderStatus` saat ini, tetapi masih disimpan di
 * sini agar struk pesanan lama tetap memakai tone yang sama.
 */
type ReceiptStatus = OrderStatus | 'confirmed';

const STATUS_TONE: Partial<Record<ReceiptStatus, StatusTone>> = {
    submitted: 'warning',
    pending: 'warning',
    processing: 'info',
    confirmed: 'info',
    completed: 'success',
    cancelled: 'danger',
    unpaid: 'danger',
};

interface RowProps {
    label: string;
    value: ReactNode;
    strong?: boolean;
    muted?: boolean;
    tone?: StatusTone;
}

function Row({ label, value, strong = false, muted = false, tone }: RowProps) {
    return (
        <div className="receipt-row" data-strong={strong ? 'true' : undefined} data-muted={muted ? 'true' : undefined}>
            <span className="receipt-row__label">{label}</span>
            <span className="receipt-row__value" data-tone={tone}>
                {value}
            </span>
        </div>
    );
}

interface StatusPresentation {
    label: string;
    description: string;
    tone: StatusTone;
}

/**
 * Banner status hanya relevan untuk status aktif atau bukti yang ditolak.
 * completed/cancelled mengembalikan null karena baris Status pada struk sudah
 * mewakili keadaan akhir; cancelled tetap dapat menampilkan alasan terpisah.
 */
function resolveStatusPresentation(
    order: ReceiptOrder,
    isRejected: boolean,
    isAwaitingConfirmation: boolean,
    qrisProofEnabled: boolean,
): StatusPresentation | null {
    if (isRejected) {
        return {
            label: 'Bukti Pembayaran Ditolak',
            description: qrisProofEnabled
                ? 'Silakan upload ulang bukti pembayaran yang valid.'
                : 'Hubungi kasir untuk bantuan lebih lanjut.',
            tone: 'danger',
        };
    }

    switch (order.status) {
        case 'submitted':
            return order.payment_method === 'cash'
                ? {
                      label: 'Menunggu Konfirmasi Kasir',
                      description:
                          'Silakan tunjukkan pesanan ini ke kasir dan lakukan pembayaran tunai. Mohon tunggu konfirmasi kasir.',
                      tone: 'warning',
                  }
                : {
                      label: 'Menunggu Konfirmasi Kasir',
                      description: 'Pesanan Anda sedang menunggu konfirmasi kasir. Mohon tunggu beberapa saat.',
                      tone: 'warning',
                  };
        case 'pending':
            return isAwaitingConfirmation
                ? {
                      label: 'Menunggu Konfirmasi Kasir',
                      description: 'Pesanan Anda sedang menunggu konfirmasi kasir. Mohon tunggu beberapa saat.',
                      tone: 'warning',
                  }
                : {
                      label: 'Menunggu Diproses',
                      description:
                          'Pesanan Anda telah diterima kasir dan akan segera diproses. Mohon tunggu beberapa saat.',
                      tone: 'info',
                  };
        case 'processing':
            return {
                label: 'Pembayaran Dikonfirmasi!',
                description: 'Pesanan Anda sedang diproses.',
                tone: 'info',
            };
        case 'unpaid':
            return {
                label: 'Menunggu Pembayaran',
                description: 'Pesanan ini menunggu pembayaran.',
                tone: 'warning',
            };
        case 'completed':
        case 'cancelled':
            return null;
        default:
            return {
                label: 'Menunggu Pembayaran',
                description: 'Status pesanan Anda akan segera diperbarui.',
                tone: 'warning',
            };
    }
}

export default function ReceiptShow({
    order,
    cafe,
    receiptUrl,
    isOwner,
    qrisProofEnabled,
    whatsappShareEnabled,
}: ReceiptPageProps) {
    const { clearCart } = useCart();

    const statusTone: StatusTone = order.status ? (STATUS_TONE[order.status] ?? 'neutral') : 'neutral';
    const hasPayments = Array.isArray(order.payments) && order.payments.length > 0;

    const isAwaitingAcceptance = order.status === 'submitted' || order.status === 'pending';
    const isAccepted = order.qris_status === 'accepted';
    const isRejected =
        isAwaitingAcceptance && !isAccepted && (order.qris_status === 'rejected' || Boolean(order.rejection_note));
    const isQrisUnaccepted = order.payment_method === 'qris' && isAwaitingAcceptance && !isAccepted && !isRejected;
    const isAwaitingConfirmation = order.status === 'submitted' || (order.status === 'pending' && isQrisUnaccepted);
    const proofSubmitted = isQrisUnaccepted && order.qris_status === 'proof_submitted';
    const isTerminal = order.status === 'completed' || order.status === 'cancelled';
    const shouldPoll = isOwner && !isTerminal && !isRejected;

    const statusPresentation = resolveStatusPresentation(order, isRejected, isAwaitingConfirmation, qrisProofEnabled);
    const showReasonNotice = Boolean(order.rejection_note) && (isRejected || order.status === 'cancelled');

    useEffect(() => {
        if (!isOwner) return;
        reconcilePendingOrder([order], clearCart);
    }, [isOwner, order, clearCart]);

    const { start, stop } = usePoll(15_000, { only: ['order'] }, { autoStart: false, keepAlive: false });

    useEffect(() => {
        if (shouldPoll) start();
        else stop();
    }, [shouldPoll, start, stop]);

    const whatsappText = `Struk Pesanan ${order.order_code}\n${cafe.name || 'MinePOS'}\nTotal: ${formatRupiah(order.total_amount)}\n${receiptUrl}`;
    const whatsappHref =
        whatsappShareEnabled && cafe.whatsapp_number
            ? `https://wa.me/${cafe.whatsapp_number}?text=${encodeURIComponent(whatsappText)}`
            : null;

    return (
        <>
            <Head title={`Struk ${order.order_code} | ${cafe.receipt_title}`} />

            <div className="app-shell receipt-page">
                <div className="app-shell__backdrop" aria-hidden="true" />

                <div className="receipt-page__inner">
                    {statusPresentation && (
                        <section className="receipt-status" data-tone={statusPresentation.tone}>
                            <CardTitle as="h2" inheritColor className="receipt-status__title">
                                {statusPresentation.label}
                            </CardTitle>
                            <BodyText inheritColor className="receipt-status__desc">
                                {statusPresentation.description}
                            </BodyText>
                            {isOwner && shouldPoll && (
                                <Subtitle inheritColor className="receipt-status__hint">
                                    Halaman ini otomatis update setiap 15 detik
                                </Subtitle>
                            )}
                        </section>
                    )}

                    {showReasonNotice && order.rejection_note && (
                        <div className="notice receipt-page__notice" data-tone="danger" role="alert">
                            <p className="notice__title">Alasan:</p>
                            <p>{order.rejection_note}</p>
                        </div>
                    )}

                    <Card className="receipt" padding="none">
                        {/* ── Cafe identity ── */}
                        <div className="receipt__head">
                            <div className="receipt__logo">
                                <CafeLogo src={cafe.logo_url} alt={cafe.name} size={56} />
                            </div>

                            <PageTitle as="h1" compact className="receipt__title">
                                {cafe.receipt_title || cafe.name}
                            </PageTitle>

                            {cafe.receipt_header && (
                                <BodyText className="receipt__header-text">{cafe.receipt_header}</BodyText>
                            )}

                            {cafe.address && (
                                <p className="receipt__contact">
                                    <MapPin size={12} aria-hidden="true" /> {cafe.address}
                                </p>
                            )}

                            {cafe.phone && (
                                <p className="receipt__contact">
                                    <Phone size={12} aria-hidden="true" /> {cafe.phone}
                                </p>
                            )}
                        </div>

                        {/* ── Order meta ── */}
                        <div className="receipt__section">
                            <Row label="No. Pesanan" value={order.order_code} />
                            <Row
                                label="Waktu"
                                value={
                                    order.created_at
                                        ? `${formatDate(order.created_at)}, ${formatTime(order.created_at)}`
                                        : '-'
                                }
                            />
                            {order.customer_name && <Row label="Pelanggan" value={order.customer_name} />}
                            {order.table_number && <Row label="Meja" value={`Meja ${order.table_number}`} />}
                            {order.cashier_name && <Row label="Kasir" value={order.cashier_name} />}
                            <Row label="Status" value={order.status_label || order.status || '-'} tone={statusTone} />
                        </div>

                        {/* ── Items ── */}
                        <div className="receipt__section">
                            <div className="receipt__items">
                                {order.items.map((item, index) => (
                                    <div className="receipt-item" key={`${item.name}-${index}`}>
                                        <div className="receipt-item__line">
                                            <CardTitle as="span" size="sm" className="receipt-item__name">
                                                {item.name}
                                            </CardTitle>
                                            <span className="type-price type-price--sm receipt-item__subtotal">
                                                <MoneyText value={item.subtotal} />
                                            </span>
                                        </div>
                                        <div className="receipt-item__meta">
                                            {item.quantity} x <MoneyText value={item.unit_price} />
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>

                        {/* ── Totals ── */}
                        <div className="receipt__section receipt__section--dashed">
                            <Row label="Subtotal" value={<MoneyText value={order.subtotal} />} muted />
                            {order.discount > 0 && (
                                <Row
                                    label="Diskon"
                                    value={
                                        <>
                                            - <MoneyText value={order.discount} />
                                        </>
                                    }
                                    muted
                                />
                            )}
                            <div className="receipt__divider" />
                            <Row label="Total" value={<MoneyText value={order.total_amount} />} strong />
                        </div>

                        {/* ── Payment breakdown ── */}
                        <div className="receipt__section receipt__section--dashed">
                            <Row label="Metode Pembayaran" value={order.payment_label || order.payment_method || '-'} />
                            <Row label="Dibayar" value={<MoneyText value={order.paid_amount} />} />
                            {order.remaining_amount > 0 && (
                                <Row label="Sisa" value={<MoneyText value={order.remaining_amount} />} />
                            )}

                            {hasPayments && (
                                <div className="receipt__payments">
                                    <SectionLabel as="div" className="receipt__payments-title">
                                        Riwayat Pembayaran
                                    </SectionLabel>
                                    {order.payments.map((payment, index) => (
                                        <div className="receipt-payment" key={`${payment.payment_date}-${index}`}>
                                            <span className="receipt-payment__label">
                                                {payment.payment_label || 'Pembayaran'} ·{' '}
                                                {formatDate(payment.payment_date)}
                                            </span>
                                            <span className="receipt-payment__amount">
                                                <MoneyText value={payment.amount} />
                                            </span>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>

                        {/* ── WhatsApp ── */}
                        {whatsappHref && (
                            <div className="receipt__section">
                                <Button
                                    as="a"
                                    variant="whatsapp"
                                    block
                                    href={whatsappHref}
                                    target="_blank"
                                    rel="noopener noreferrer"
                                >
                                    <MessageCircle size={17} aria-hidden="true" />
                                    Bagikan Struk via WhatsApp
                                </Button>
                            </div>
                        )}
                    </Card>

                    {isOwner && (
                        <div className="receipt-page__actions">
                            {isRejected ? (
                                qrisProofEnabled ? (
                                    <>
                                        <Button
                                            size="lg"
                                            block
                                            onClick={() =>
                                                router.visit(route('customer.payment.qris', { order: order.public_id }))
                                            }
                                        >
                                            Upload Ulang Bukti
                                        </Button>
                                        <Button
                                            variant="secondary"
                                            size="lg"
                                            block
                                            onClick={() => router.visit(route('customer.history'))}
                                        >
                                            Kembali ke Riwayat
                                        </Button>
                                    </>
                                ) : (
                                    <Button size="lg" block onClick={() => router.visit(route('customer.history'))}>
                                        Kembali ke Riwayat
                                    </Button>
                                )
                            ) : isAwaitingConfirmation ? (
                                <>
                                    <Button size="lg" block onClick={() => router.visit(route('customer.history'))}>
                                        Kembali ke Riwayat
                                    </Button>
                                    {qrisProofEnabled && isQrisUnaccepted && !proofSubmitted && (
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
                                        <Subtitle as="p" className="receipt-page__proof-note" role="status">
                                            Bukti pembayaran sudah dikirim. Menunggu verifikasi kasir.
                                        </Subtitle>
                                    )}
                                </>
                            ) : order.status === 'completed' ? (
                                <>
                                    <Button size="lg" block onClick={() => router.visit(route('customer.menu'))}>
                                        Pesan Lagi
                                    </Button>
                                    <Button
                                        variant="secondary"
                                        size="lg"
                                        block
                                        onClick={() => router.visit(route('customer.history'))}
                                    >
                                        Kembali ke Riwayat
                                    </Button>
                                </>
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
                    )}

                    <Subtitle className="receipt-page__note">
                        Struk digital ini dapat dibuka kapan saja melalui tautan yang sama.
                    </Subtitle>
                </div>
            </div>
        </>
    );
}
