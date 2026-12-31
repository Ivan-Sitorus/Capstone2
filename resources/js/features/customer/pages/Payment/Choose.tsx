/**
 * Halaman pilih metode pembayaran pelanggan (tunai atau QRIS).
 *
 * Data: props Inertia (order, qrisProofEnabled) + cart store.
 * Side effects: POST pembayaran tunai, atau POST qris-init hanya saat bukti
 * QRIS nonaktif; saat bukti QRIS aktif langsung Inertia navigation ke halaman
 * upload tanpa mengubah status draft. Navigasi akhir ke struk atau halaman
 * upload QRIS.
 */
import { useState } from 'react';
import { router, Head } from '@inertiajs/react';
import axios from 'axios';
import { ChevronLeft, Banknote, QrCode } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import CustomerLayout from '@/Layouts/CustomerLayout';
import { extractApiErrorMessage } from '@/features/customer/lib/validationErrors';
import { Button, Card, CardTitle, IconButton, MoneyText, PageHeader, SectionLabel, Subtitle } from '@/Components/ui/ds';
import type { CustomerPaymentChoosePageProps } from '@/types/pages';

type PaymentChoice = 'cash' | 'qris';

interface PaymentMethodOption {
    key: PaymentChoice;
    title: string;
    desc: string;
    Icon: LucideIcon;
}

const METHODS: readonly PaymentMethodOption[] = [
    {
        key: 'cash',
        title: 'Bayar ke Kasir (Cash)',
        desc: 'Bayar langsung di kasir setelah pesanan dikonfirmasi',
        Icon: Banknote,
    },
    {
        key: 'qris',
        title: 'QRIS',
        desc: 'Scan QR code & upload bukti pembayaran (opsional)',
        Icon: QrCode,
    },
];

const QRIS_WITHOUT_PROOF_DESC = 'Scan QR code untuk membayar';

export default function PaymentChoose({
    order,
    items,
    table_number,
    qrisProofEnabled,
}: CustomerPaymentChoosePageProps) {
    const [selected, setSelected] = useState<PaymentChoice | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');

    const methods = qrisProofEnabled
        ? METHODS
        : METHODS.map((method) => (method.key === 'qris' ? { ...method, desc: QRIS_WITHOUT_PROOF_DESC } : method));

    async function handleSubmit(): Promise<void> {
        if (!selected || loading) return;
        setLoading(true);
        setError('');
        try {
            if (selected === 'cash') {
                await axios.post(route('customer.payment.cash', { order: order.public_id }));
                router.visit(route('order.show', { order: order.public_id }));
                return;
            }
            if (qrisProofEnabled) {
                // Pesanan tetap draft sampai bukti diunggah atau upload dilewati
                // di halaman QRIS; jangan panggil qris-init di sini.
                router.visit(route('customer.payment.qris', { order: order.public_id }));
                return;
            }
            await axios.post(route('customer.payment.qris-init', { order: order.public_id }));
            router.visit(route('order.show', { order: order.public_id }));
        } catch (err) {
            setError(extractApiErrorMessage(err, 'Terjadi kesalahan. Coba lagi.'));
            // Loading hanya di-reset saat gagal; selama navigasi Inertia
            // berjalan tombol tetap nonaktif agar POST tidak terkirim ganda.
            setLoading(false);
        }
    }

    return (
        <CustomerLayout activeTab="cart">
            <Head>
                <title>Pilih Pembayaran - MinePOS</title>
            </Head>

            <div className="payment-page">
                <PageHeader
                    title="Pilih Cara Bayar"
                    subtitle={table_number ? `Meja ${table_number}` : undefined}
                    leading={
                        <IconButton
                            label="Kembali ke keranjang"
                            size="sm"
                            onClick={() => router.visit(route('customer.cart'))}
                        >
                            <ChevronLeft size={20} strokeWidth={2} aria-hidden="true" />
                        </IconButton>
                    }
                />

                <div className="payment-page__body">
                    <section className="payment-section">
                        <SectionLabel className="section-label">Ringkasan Pesanan</SectionLabel>

                        <Card className="payment-summary" padding="none">
                            {items.map((item, index) => (
                                <div className="payment-item" key={`${item.name}-${index}`}>
                                    <div className="payment-item__left">
                                        <span className="payment-item__qty">{item.qty}x</span>
                                        <span className="payment-item__name">{item.name}</span>
                                    </div>
                                    <span className="type-price payment-item__price">
                                        <MoneyText value={item.subtotal} />
                                    </span>
                                </div>
                            ))}

                            <div className="type-price type-price--lg type-price--strong payment-total">
                                <span>Total</span>
                                <span className="type-price--lg payment-total__value">
                                    <MoneyText className="type-price--strong" value={order.total_amount} />
                                </span>
                            </div>
                        </Card>
                    </section>

                    <section className="payment-section">
                        <SectionLabel className="section-label">Metode Pembayaran</SectionLabel>

                        <div className="method-list" role="radiogroup" aria-label="Metode pembayaran">
                            {methods.map(({ key, title, desc, Icon }) => {
                                const active = selected === key;
                                return (
                                    <button
                                        key={key}
                                        type="button"
                                        role="radio"
                                        aria-checked={active}
                                        className="method"
                                        onClick={() => setSelected(key)}
                                    >
                                        <span className="method__icon">
                                            <Icon size={20} strokeWidth={2} aria-hidden="true" />
                                        </span>

                                        <span className="method__body">
                                            <CardTitle as="span" className="method__title">
                                                {title}
                                            </CardTitle>
                                            <Subtitle as="span" className="method__desc">
                                                {desc}
                                            </Subtitle>
                                        </span>

                                        <span className="method__radio" aria-hidden="true" />
                                    </button>
                                );
                            })}
                        </div>
                    </section>
                </div>

                <div className="payment-footer">
                    {error && (
                        <div className="notice" data-tone="danger" role="alert">
                            {error}
                        </div>
                    )}
                    <Button size="lg" block onClick={handleSubmit} disabled={!selected || loading}>
                        {loading ? 'Memproses...' : 'Konfirmasi Pembayaran'}
                    </Button>
                    <Subtitle as="p" style={{ marginTop: 'var(--space-2)', marginBottom: 0, textAlign: 'center' }}>
                        Pesanan dikirim ke kasir setelah Anda menyelesaikan langkah pembayaran.
                    </Subtitle>
                </div>
            </div>
        </CustomerLayout>
    );
}
