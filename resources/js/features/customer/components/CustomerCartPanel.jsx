/**
 * Panel keranjang pelanggan yang dipakai halaman mobile dan aside desktop.
 *
 * Isi: baris item, stepper kuantitas, ringkasan, CTA checkout, dan notice galat.
 * Logika checkout/kuantitas tidak diduplikasi di halaman.
 */
import { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';
import axios from 'axios';
import { formatRupiah } from '@/helpers';
import CartEmpty from '@/features/customer/components/CartEmpty';
import CartItemRow from '@/features/customer/components/CartItemRow';
import CartSummary from '@/features/customer/components/CartSummary';
import useCart from '@/features/customer/hooks/useCart';
import {
    effectiveUnitPrice,
    hasQuantityBlockers,
    maxQuantityForItem,
} from '@/features/customer/lib/cartRules';
import { rememberPendingOrder } from '@/features/customer/lib/pendingOrder';
import { resolveCartError } from '@/features/customer/lib/validationErrors';
import { Button, CardTitle } from '@/Components/ui/ds';

function readCustomerSession() {
    try {
        const raw = window.sessionStorage.getItem('minepos_customer');
        return raw ? JSON.parse(raw) : null;
    } catch (_) {
        return null;
    }
}

function menuHref(tableCode) {
    return tableCode
        ? route('customer.menu', { meja: tableCode })
        : route('customer.menu');
}

const NO_MENUS = [];

export default function CustomerCartPanel({
    variant = 'page',
    menus = NO_MENUS,
    maxItemQuantity,
    hasDiscountAccess,
    className,
}) {
    const { items, tableCode, updateQty, refreshItems, total, count } = useCart();
    const [customer] = useState(readCustomerSession);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');

    useEffect(() => {
        if (menus.length === 0) return;
        refreshItems(menus);
    }, [menus, refreshItems]);

    const discountAccess = hasDiscountAccess ?? customer?.hasDiscountAccess === true;
    const activeTableCode = customer?.tableCode ?? tableCode ?? null;
    const blockingItems = hasQuantityBlockers(items, maxItemQuantity);

    const discountTotal = discountAccess
        ? items.reduce(
              (sum, item) =>
                  sum +
                  Math.max(0, item.price - effectiveUnitPrice(item, true)) * item.quantity,
              0,
          )
        : 0;
    const grandTotal = Math.max(0, total - discountTotal);

    function handleIncrement(item) {
        if (loading) return;

        const max = maxQuantityForItem(item, maxItemQuantity);

        if (item.quantity >= max) return;

        updateQty(item.menuId, item.quantity + 1);
    }

    function handleDecrement(item) {
        if (loading) return;
        updateQty(item.menuId, item.quantity - 1);
    }

    async function handleCheckout() {
        if (loading || items.length === 0 || blockingItems) return;

        setError('');

        if (!customer?.name) {
            router.visit(menuHref(activeTableCode));
            return;
        }

        setLoading(true);

        try {
            const response = await axios.post(route('customer.order.store'), {
                customer_name: customer.name,
                customer_phone: customer.phone || null,
                table_code: customer.tableCode ?? activeTableCode,
                has_discount_access: discountAccess,
                items: items.map((item) => ({
                    menu_id: item.menuId,
                    quantity: item.quantity,
                })),
            });

            rememberPendingOrder({
                id: response.data.order_id,
                code: response.data.order_code,
            });
            router.visit(route('customer.payment.choose', { order: response.data.order_id }));
        } catch (err) {
            setError(resolveCartError(err, { maxItemQuantity }));
        } finally {
            setLoading(false);
        }
    }

    const heading =
        variant === 'aside' && count > 0 ? (
            <header className="cart-panel__head">
                <CardTitle as="h2" className="cart-panel__title">
                    Keranjang
                </CardTitle>
                <p className="cart-panel__subtitle">Item Tersimpan: {count}</p>
            </header>
        ) : null;

    if (items.length === 0) {
        return <CartEmpty variant={variant} className={className} />;
    }

    return (
        <div className={['cart-panel', className].filter(Boolean).join(' ')} data-variant={variant}>
            {heading}

            <div
                className={[
                    'cart-panel__items',
                    variant === 'page' ? 'cart-list' : null,
                ]
                    .filter(Boolean)
                    .join(' ')}
            >
                {items.map((item) => (
                    <CartItemRow
                        key={item.menuId}
                        item={item}
                        discountAccess={discountAccess}
                        maxItemQuantity={maxItemQuantity}
                        loading={loading}
                        onIncrement={handleIncrement}
                        onDecrement={handleDecrement}
                    />
                ))}
            </div>

            <CartSummary
                variant={variant}
                subtotal={total}
                discountTotal={discountTotal}
            />

            {error && (
                <div className="notice" data-tone="danger" role="alert">
                    {error}
                </div>
            )}

            <div className="page-cta">
                <Button
                    size="lg"
                    block
                    onClick={handleCheckout}
                    disabled={loading || blockingItems}
                >
                    {loading
                        ? 'Memproses...'
                        : `Lanjut Pembayaran ${formatRupiah(grandTotal)}`}
                </Button>
            </div>
        </div>
    );
}
