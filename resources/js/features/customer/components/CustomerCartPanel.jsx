/**
 * Panel keranjang pelanggan yang dipakai halaman mobile dan aside desktop.
 *
 * Isi: baris item, stepper kuantitas, hapus, ringkasan, CTA checkout, dan
 * notice galat. Logika checkout/kuantitas tidak diduplikasi di halaman.
 */
import { useEffect, useState } from 'react';
import { router } from '@inertiajs/react';
import axios from 'axios';
import { Coffee } from 'lucide-react';
import { formatRupiah } from '@/helpers';
import CartItemRow from '@/features/customer/components/CartItemRow';
import useCart from '@/features/customer/hooks/useCart';
import {
    effectiveUnitPrice,
    hasQuantityBlockers,
    maxQuantityForItem,
} from '@/features/customer/lib/cartRules';
import { resolveCartError } from '@/features/customer/lib/validationErrors';
import {
    BodyText,
    Button,
    Card,
    CardTitle,
    EmptyState,
    MoneyText,
    SectionLabel,
} from '@/Components/ui/ds';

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
    const {
        items,
        tableCode,
        updateQty,
        removeItem,
        refreshItems,
        clearCart,
        total,
        count,
    } = useCart();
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

    function handleRemove(item) {
        if (loading) return;
        removeItem(item.menuId);
    }

    function handleBackToMenu() {
        router.visit(menuHref(activeTableCode));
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

            clearCart();
            router.visit(route('customer.payment.choose', { order: response.data.order_id }));
        } catch (err) {
            setError(resolveCartError(err, { maxItemQuantity }));
        } finally {
            setLoading(false);
        }
    }

    const heading =
        variant === 'aside' ? (
            <header className="cart-panel__head">
                <CardTitle as="h2" className="cart-panel__title">
                    Keranjang
                </CardTitle>
                <p className="cart-panel__subtitle">Item Tersimpan: {count}</p>
            </header>
        ) : null;

    if (items.length === 0) {
        if (variant === 'aside') {
            return (
                <div className={['cart-panel', className].filter(Boolean).join(' ')} data-variant={variant}>
                    {heading}
                    <BodyText className="cart-panel__empty">
                        Belum ada item. Tambahkan menu untuk mulai memesan.
                    </BodyText>
                </div>
            );
        }

        return (
            <EmptyState
                icon={<Coffee size={30} strokeWidth={1.5} />}
                title="Keranjang Kosong"
                description="Tambahkan menu favoritmu dari halaman menu"
                action={<Button onClick={handleBackToMenu}>Kembali ke Menu</Button>}
            />
        );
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
                        onRemove={handleRemove}
                    />
                ))}
            </div>

            <Card as="section" className="summary cart-panel__summary" padding="none">
                <SectionLabel
                    as={variant === 'aside' ? 'h3' : 'h2'}
                    className="summary__title"
                >
                    Ringkasan Pesanan
                </SectionLabel>

                <div className="summary__rows">
                    <div className="type-body summary__row">
                        <span>Subtotal</span>
                        <span>
                            <MoneyText value={total} />
                        </span>
                    </div>
                    {discountAccess && discountTotal > 0 && (
                        <div className="type-body summary__row summary__row--discount">
                            <span>Diskon</span>
                            <span>
                                − <MoneyText value={discountTotal} />
                            </span>
                        </div>
                    )}
                </div>

                <div className="type-price type-price--strong summary__total">
                    <span>Total</span>
                    <MoneyText className="type-price--strong" value={grandTotal} />
                </div>
            </Card>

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
                        : `Lanjut Pembayaran  ${formatRupiah(grandTotal)}`}
                </Button>
            </div>
        </div>
    );
}
