/**
 * Halaman struk publik untuk pesanan pelanggan.
 *
 * Data: props Inertia (order, cafe, receiptUrl).
 * Side effects: none (render-only).
 */
import { Head } from '@inertiajs/react';
import { MessageCircle, MapPin, Phone, Store } from 'lucide-react';
import { formatDate, formatRupiah, formatTime } from '@/helpers';
import {
    BodyText,
    Button,
    Card,
    CardTitle,
    MoneyText,
    PageTitle,
    SectionLabel,
    Subtitle,
} from '@/Components/ui/ds';

const STATUS_TONE = {
    pending: 'warning',
    processing: 'info',
    confirmed: 'info',
    completed: 'success',
    cancelled: 'danger',
    unpaid: 'danger',
};

function Row({ label, value, strong = false, muted = false, tone }) {
    return (
        <div className="receipt-row" data-strong={strong ? 'true' : undefined} data-muted={muted ? 'true' : undefined}>
            <span className="receipt-row__label">{label}</span>
            <span className="receipt-row__value" data-tone={tone}>
                {value}
            </span>
        </div>
    );
}

export default function ReceiptShow({ order, cafe, receiptUrl }) {
    const statusTone = STATUS_TONE[order.status] || 'neutral';
    const hasPayments = Array.isArray(order.payments) && order.payments.length > 0;

    const whatsappText = `Struk Pesanan ${order.order_code}\n${cafe.name || 'MinePOS'}\nTotal: ${formatRupiah(order.total_amount)}\n${receiptUrl}`;
    const whatsappHref = cafe.whatsapp_number
        ? `https://wa.me/${cafe.whatsapp_number}?text=${encodeURIComponent(whatsappText)}`
        : null;

    return (
        <>
            <Head title={`Struk ${order.order_code} | ${cafe.receipt_title}`} />

            <div className="app-shell receipt-page">
                <div className="app-shell__backdrop" aria-hidden="true" />

                <div className="receipt-page__inner">
                    <Card className="receipt" padding="none">
                        {/* ── Cafe identity ── */}
                        <div className="receipt__head">
                            <div className="receipt__logo">
                                {cafe.logo_url ? (
                                    <img src={cafe.logo_url} alt={cafe.name} />
                                ) : (
                                    <Store size={24} aria-hidden="true" />
                                )}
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
                            <Row label="No. Pesanan" value={order.order_code} strong />
                            <Row
                                label="Waktu"
                                value={`${formatDate(order.created_at)}, ${formatTime(order.created_at)}`}
                            />
                            {order.customer_name && (
                                <Row label="Pelanggan" value={order.customer_name} />
                            )}
                            {order.table_number && (
                                <Row label="Meja" value={`Meja ${order.table_number}`} />
                            )}
                            {order.cashier_name && (
                                <Row label="Kasir" value={order.cashier_name} />
                            )}
                            <Row
                                label="Status"
                                value={order.status_label || order.status || '-'}
                                tone={statusTone}
                            />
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
                            <Row
                                label="Total"
                                value={<MoneyText value={order.total_amount} />}
                                strong
                            />
                        </div>

                        {/* ── Payment breakdown ── */}
                        <div className="receipt__section receipt__section--dashed">
                            <Row
                                label="Metode Pembayaran"
                                value={order.payment_label || order.payment_method || '-'}
                            />
                            <Row label="Dibayar" value={<MoneyText value={order.paid_amount} />} />
                            {order.remaining_amount > 0 && (
                                <Row
                                    label="Sisa"
                                    value={<MoneyText value={order.remaining_amount} />}
                                />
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
                        <div className="receipt__section">
                            {whatsappHref ? (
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
                            ) : (
                                <Subtitle className="receipt-page__note">
                                    Nomor WhatsApp cafe belum diatur. Hubungi kasir untuk
                                    mendapatkan salinan struk.
                                </Subtitle>
                            )}
                        </div>

                        <div className="receipt__foot">
                            {cafe.receipt_footer && (
                                <BodyText className="receipt__footer-text">{cafe.receipt_footer}</BodyText>
                            )}
                            <p className="receipt__code">
                                {cafe.name || 'MinePOS'} · {order.order_code}
                            </p>
                        </div>
                    </Card>

                    <Subtitle className="receipt-page__note">
                        Struk digital ini dapat dibuka kapan saja melalui tautan yang sama.
                    </Subtitle>
                </div>
            </div>
        </>
    );
}
