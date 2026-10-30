/**
 * Halaman keranjang pelanggan: ubah jumlah, cek diskon sesi, dan kirim pesanan.
 *
 * Data: store keranjang (Zustand) + sessionStorage.
 * Side effects: POST pesanan, update store keranjang.
 */
import { useState, useEffect } from 'react';
import { router, Head } from '@inertiajs/react';
import axios from 'axios';
import { Coffee } from 'lucide-react';
import CustomerLayout from '@/Layouts/CustomerLayout';
import useCart from '@/features/customer/hooks/useCart';
import { formatRupiah } from '@/helpers';
import { Button, Card, EmptyState, MoneyText, QuantityStepper } from '@/Components/ui/ds';

export default function CustomerCart() {
    const { items, tableCode, updateQty, total, count } = useCart();
    const [loading, setLoading] = useState(false);
    const [errorMsg, setErrorMsg] = useState('');
    const [hasDiscountAccess, setHasDiscountAccess] = useState(false);

    const isEmpty = items.length === 0;

    useEffect(() => {
        try {
            const saved = sessionStorage.getItem('minepos_customer');
            if (saved) setHasDiscountAccess(JSON.parse(saved).hasDiscountAccess === true);
        } catch (_) {
            /* data sesi tidak valid: anggap tanpa diskon */
        }
    }, []);

    const unitPriceOf = (item) => {
        const discounted = item.discountedPrice;
        return hasDiscountAccess && discounted != null && discounted > 0 && discounted < item.price
            ? discounted
            : item.price;
    };
    const discountTotal = items.reduce(
        (sum, item) => sum + (item.price - unitPriceOf(item)) * item.quantity,
        0,
    );
    const grandTotal = total - discountTotal;

    const handleIncrement = (menuId) => {
        const item = items.find((entry) => entry.menuId === menuId);
        if (item) updateQty(menuId, item.quantity + 1);
    };
    const handleDecrement = (menuId) => {
        const item = items.find((entry) => entry.menuId === menuId);
        if (item) updateQty(menuId, item.quantity - 1);
    };

    async function handleCheckout() {
        if (isEmpty) return;
        setErrorMsg('');
        let customer = null;
        try {
            customer = JSON.parse(sessionStorage.getItem('minepos_customer') || 'null');
        } catch (_) {
            customer = null;
        }
        if (!customer?.name) {
            router.visit(route('customer.menu', tableCode ? { table: tableCode } : {}));
            return;
        }
        setLoading(true);
        try {
            const res = await axios.post(route('customer.order.store'), {
                customer_name: customer.name,
                customer_phone: customer.phone || null,
                table_code: customer.tableCode,
                has_discount_access: hasDiscountAccess,
                items: items.map((item) => ({ menu_id: item.menuId, quantity: item.quantity })),
            });
            router.visit(route('customer.payment.choose', { order: res.data.order_id }));
        } catch (err) {
            const msg =
                err.response?.data?.message ??
                err.response?.data?.errors ??
                'Terjadi kesalahan. Coba lagi.';
            setErrorMsg(typeof msg === 'object' ? Object.values(msg).flat().join(' ') : msg);
        } finally {
            setLoading(false);
        }
    }

    return (
        <CustomerLayout activeTab="cart">
            <Head>
                <title>Keranjang - MinePOS</title>
                <link rel="preconnect" href="https://fonts.googleapis.com" />
                <link rel="preconnect" href="https://fonts.gstatic.com" crossOrigin="anonymous" />
                <link
                    rel="stylesheet"
                    href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap"
                />
            </Head>

            <div className="cart-page">
                <header className="cart-page__header">
                    <h1 className="cart-page__title">Keranjang</h1>
                    <p className="cart-page__subtitle">
                        {isEmpty ? 'Belum ada item' : `${count} item tersimpan`}
                    </p>
                </header>

                {isEmpty ? (
                    <EmptyState
                        icon={<Coffee size={30} strokeWidth={1.5} />}
                        title="Keranjang Kosong"
                        description="Tambahkan menu favoritmu dari halaman menu"
                        action={
                            <Button
                                onClick={() =>
                                    router.visit(
                                        route(
                                            'customer.menu',
                                            tableCode ? { table: tableCode } : {},
                                        ),
                                    )
                                }
                            >
                                Kembali ke Menu
                            </Button>
                        }
                    />
                ) : (
                    <>
                        <div className="cart-list">
                            {items.map((item) => {
                                const effectivePrice = unitPriceOf(item);
                                const subtotal = effectivePrice * item.quantity;

                                return (
                                    <Card key={item.menuId} className="cart-item" padding="none">
                                        <div className="cart-item__thumb">
                                            {item.image ? (
                                                <img src={item.image} alt={item.name} />
                                            ) : (
                                                <Coffee size={24} strokeWidth={1.5} aria-hidden="true" />
                                            )}
                                        </div>

                                        <div className="cart-item__info">
                                            <h3 className="cart-item__name">{item.name}</h3>
                                            <p className="cart-item__meta">
                                                <MoneyText value={effectivePrice} /> ×{' '}
                                                {item.quantity}
                                            </p>
                                            <p className="cart-item__subtotal">
                                                <MoneyText value={subtotal} />
                                            </p>
                                        </div>

                                        <div className="cart-item__stepper">
                                            <QuantityStepper
                                                value={item.quantity}
                                                min={0}
                                                onIncrement={() => handleIncrement(item.menuId)}
                                                onDecrement={() => handleDecrement(item.menuId)}
                                                label={item.name}
                                                size="sm"
                                            />
                                        </div>
                                    </Card>
                                );
                            })}
                        </div>

                        <Card className="summary" padding="none">
                            <p className="summary__title">Ringkasan Pesanan</p>

                            <div className="summary__rows">
                                <div className="summary__row">
                                    <span>Subtotal</span>
                                    <span>
                                        <MoneyText value={total} />
                                    </span>
                                </div>
                                {hasDiscountAccess && discountTotal > 0 && (
                                    <div className="summary__row summary__row--discount">
                                        <span>Diskon</span>
                                        <span>
                                            − <MoneyText value={discountTotal} />
                                        </span>
                                    </div>
                                )}
                                <div className="summary__row">
                                    <span>Biaya Layanan</span>
                                    <span>Gratis</span>
                                </div>
                            </div>

                            <div className="summary__total">
                                <span>Total</span>
                                <MoneyText value={grandTotal} />
                            </div>
                        </Card>

                        {errorMsg && (
                            <div className="notice" data-tone="danger" role="alert">
                                {errorMsg}
                            </div>
                        )}

                        <div className="page-cta">
                            <Button
                                size="lg"
                                block
                                onClick={handleCheckout}
                                disabled={loading}
                            >
                                {loading
                                    ? 'Memproses...'
                                    : `Lanjut Pembayaran  ${formatRupiah(grandTotal)}`}
                            </Button>
                        </div>
                    </>
                )}
            </div>
        </CustomerLayout>
    );
}
