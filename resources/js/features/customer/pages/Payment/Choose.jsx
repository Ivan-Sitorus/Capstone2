/**
 * Halaman pilih metode pembayaran pelanggan (tunai atau QRIS).
 *
 * Data: props Inertia (order) + cart store.
 * Side effects: POST pilihan pembayaran, Inertia navigation.
 */
import { useState } from 'react';
import { router, Head } from '@inertiajs/react';
import axios from 'axios';
import useCart from '@/features/customer/hooks/useCart';
import { ChevronLeft, Banknote, QrCode, MapPin, Wallet } from 'lucide-react';
import CustomerLayout from '@/Layouts/CustomerLayout';
import { Button, Card, IconButton, MoneyText } from '@/Components/ui/ds';
import Modal from '@/Components/ui/ds/Modal';

const METHODS = [
    {
        key: 'cash',
        title: 'Bayar ke Kasir (Cash)',
        desc: 'Bayar langsung di kasir setelah pesanan dikonfirmasi',
        Icon: Banknote,
    },
    {
        key: 'qris',
        title: 'QRIS',
        desc: 'Scan QR code & upload bukti pembayaran',
        Icon: QrCode,
    },
];

export default function PaymentChoose({ order, items, table_number }) {
    const [selected, setSelected] = useState(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');
    const [showCashModal, setShowCashModal] = useState(false);
    const [cashOrderCode, setCashOrderCode] = useState('');
    const { clearCart } = useCart();

    async function handleSubmit() {
        if (!selected || loading) return;
        setLoading(true);
        setError('');
        try {
            if (selected === 'cash') {
                const res = await axios.post(route('customer.payment.cash', { order: order.id }));
                setCashOrderCode(res.data.order_code ?? '');
                clearCart();
                setShowCashModal(true);
            } else {
                await axios.post(route('customer.payment.qris-init', { order: order.id }));
                router.visit(route('customer.payment.qris', { order: order.id }));
            }
        } catch (err) {
            setError(err.response?.data?.message ?? 'Terjadi kesalahan. Coba lagi.');
        } finally {
            setLoading(false);
        }
    }

    function handleAcknowledge() {
        let tableCode = null;
        try {
            const saved = sessionStorage.getItem('minepos_customer');
            if (saved) tableCode = JSON.parse(saved)?.tableCode;
        } catch (_) {
            tableCode = null;
        }
        router.visit(tableCode ? route('customer.menu', { table: tableCode }) : route('customer.menu'));
    }

    return (
        <CustomerLayout activeTab="cart">
            <Head>
                <title>Pilih Pembayaran - MinePOS</title>
                <link rel="preconnect" href="https://fonts.googleapis.com" />
                <link rel="preconnect" href="https://fonts.gstatic.com" crossOrigin="anonymous" />
                <link
                    rel="stylesheet"
                    href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap"
                />
            </Head>

            <div className="payment-page">
                <header className="page-header">
                    <IconButton
                        label="Kembali ke keranjang"
                        size="sm"
                        onClick={() => router.visit(route('customer.cart'))}
                    >
                        <ChevronLeft size={20} strokeWidth={2} aria-hidden="true" />
                    </IconButton>

                    <div className="page-header__text">
                        <h1 className="page-header__title">Pilih Cara Bayar</h1>
                        <p className="page-header__subtitle">Pesanan #{order.order_code}</p>
                        {table_number && (
                            <p className="page-header__subtitle">
                                <MapPin size={12} strokeWidth={2} aria-hidden="true" /> Meja{' '}
                                {table_number}
                            </p>
                        )}
                    </div>
                </header>

                <div className="payment-page__body">
                    <section className="payment-section">
                        <h2 className="section-label">Ringkasan Pesanan</h2>

                        <Card className="payment-summary" padding="none">
                            {items.map((item, index) => (
                                <div className="payment-item" key={`${item.name}-${index}`}>
                                    <div className="payment-item__left">
                                        <span className="payment-item__qty">{item.qty}x</span>
                                        <span className="payment-item__name">{item.name}</span>
                                    </div>
                                    <span className="payment-item__price">
                                        <MoneyText value={item.subtotal} />
                                    </span>
                                </div>
                            ))}

                            <div className="payment-total">
                                <span>Total</span>
                                <span className="payment-total__value">
                                    <MoneyText value={order.total_amount} />
                                </span>
                            </div>
                        </Card>
                    </section>

                    <section className="payment-section">
                        <h2 className="section-label">Metode Pembayaran</h2>

                        <div className="method-list" role="radiogroup" aria-label="Metode pembayaran">
                            {METHODS.map(({ key, title, desc, Icon }) => {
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
                                            {key === 'qris' ? (
                                                <img src="/images/logo-qris.png" alt="QRIS" />
                                            ) : (
                                                <Icon
                                                    size={20}
                                                    strokeWidth={2}
                                                    aria-hidden="true"
                                                />
                                            )}
                                        </span>

                                        <span className="method__body">
                                            <span className="method__title">{title}</span>
                                            <span className="method__desc">{desc}</span>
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
                    <Button
                        size="lg"
                        block
                        onClick={handleSubmit}
                        disabled={!selected || loading}
                    >
                        {loading ? 'Memproses...' : 'Konfirmasi Pembayaran'}
                    </Button>
                </div>
            </div>

            {showCashModal && (
                <Modal
                    open
                    onClose={handleAcknowledge}
                    title="Bayar di Kasir"
                    footer={
                        <Button block onClick={handleAcknowledge}>
                            Mengerti
                        </Button>
                    }
                >
                    <div className="cash-modal">
                        <div className="cash-modal__icon" aria-hidden="true">
                            <Wallet size={30} strokeWidth={1.75} />
                        </div>

                        <p className="cash-modal__desc">
                            Silakan tunjukkan pesanan ini ke kasir dan lakukan pembayaran tunai.
                        </p>

                        <div className="cash-modal__order">
                            <span className="cash-modal__label">No. Pesanan</span>
                            <span className="cash-modal__code">#{cashOrderCode}</span>
                            <span className="cash-modal__label">Total Pembayaran</span>
                            <span className="cash-modal__amount">
                                <MoneyText value={order.total_amount} />
                            </span>
                        </div>

                        <div className="cash-modal__note">
                            Pantau status pesananmu di tab <strong>Riwayat</strong> untuk melihat
                            update dari kasir.
                        </div>
                    </div>
                </Modal>
            )}
        </CustomerLayout>
    );
}
