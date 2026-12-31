/**
 * Panel keranjang pelanggan yang dipakai halaman mobile dan aside desktop.
 *
 * Isi: baris item, stepper kuantitas, ringkasan, CTA checkout, dan notice galat.
 * Harga/stok item disegarkan dari snapshot menu berdasarkan ID keranjang saat
 * mount, saat daftar ID berubah, dan tiap 60 detik selama item ada.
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
import { readCustomerSession } from '@/features/customer/lib/customerSession';
import { effectiveUnitPrice, hasQuantityBlockers, maxQuantityForItem } from '@/features/customer/lib/cartRules';
import { fetchMenuSnapshot, MENU_POLL_INTERVAL_MS } from '@/features/customer/lib/menuSnapshot';
import { rememberPendingOrder } from '@/features/customer/lib/pendingOrder';
import { resolveCartError } from '@/features/customer/lib/validationErrors';
import { Button, CardTitle } from '@/Components/ui/ds';
import type { CartItem, CartPanelVariant } from '@/features/customer/types';
import type { CustomerSession } from '@/features/customer/lib/customerSession';
import type { OrderStoreResponse } from '@/types/api';

function menuHref(tableCode: string | null): string {
    return tableCode ? route('customer.menu', { meja: tableCode }) : route('customer.menu');
}

export interface CustomerCartPanelProps {
    variant?: CartPanelVariant;
    maxItemQuantity: number;
    hasDiscountAccess?: boolean;
    customer?: CustomerSession | null;
    className?: string;
}

export default function CustomerCartPanel({
    variant = 'page',
    maxItemQuantity,
    hasDiscountAccess,
    customer,
    className,
}: CustomerCartPanelProps) {
    const { items, tableCode, updateQty, refreshItems, total, count } = useCart();
    const [cachedCustomer] = useState<CustomerSession | null>(readCustomerSession);
    const activeCustomer = customer ?? cachedCustomer;
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState('');

    // Kunci hanya ID menu: perubahan qty tidak perlu memicu request baru.
    const cartMenuIdsKey = Array.from(new Set(items.map((item) => item.menuId)))
        .sort((left, right) => left - right)
        .join(',');

    useEffect(() => {
        if (cartMenuIdsKey === '') return undefined;

        const menuIds = cartMenuIdsKey.split(',').map(Number);
        let active = true;
        let controller: AbortController | null = null;

        async function refreshFromSnapshot(): Promise<void> {
            if (!active) return;

            controller?.abort();
            controller = typeof AbortController === 'undefined' ? null : new AbortController();

            try {
                const menus = await fetchMenuSnapshot(menuIds, controller?.signal ?? undefined);

                if (active) refreshItems(menus);
            } catch {
                // Pertahankan snapshot terakhir saat jaringan gagal; interval
                // berikutnya mencoba lagi.
            }
        }

        void refreshFromSnapshot();
        const timer = window.setInterval(() => {
            void refreshFromSnapshot();
        }, MENU_POLL_INTERVAL_MS);

        return () => {
            active = false;
            controller?.abort();
            window.clearInterval(timer);
        };
    }, [cartMenuIdsKey, refreshItems]);

    const discountAccess = hasDiscountAccess ?? activeCustomer?.hasDiscountAccess === true;
    const activeTableCode = activeCustomer?.tableCode ?? tableCode ?? null;
    const blockingItems = hasQuantityBlockers(items, maxItemQuantity);

    const discountTotal = discountAccess
        ? items.reduce((sum, item) => sum + Math.max(0, item.price - effectiveUnitPrice(item, true)) * item.quantity, 0)
        : 0;
    const grandTotal = Math.max(0, total - discountTotal);

    function handleIncrement(item: CartItem): void {
        if (loading) return;

        const max = maxQuantityForItem(item, maxItemQuantity);

        if (item.quantity >= max) return;

        updateQty(item.menuId, item.quantity + 1);
    }

    function handleDecrement(item: CartItem): void {
        if (loading) return;
        updateQty(item.menuId, item.quantity - 1);
    }

    async function handleCheckout(): Promise<void> {
        if (loading || items.length === 0 || blockingItems) return;

        setError('');

        if (!activeCustomer?.name) {
            router.visit(menuHref(activeTableCode));
            return;
        }

        setLoading(true);

        try {
            const response = await axios.post<OrderStoreResponse>(route('customer.order.store'), {
                customer_name: activeCustomer.name,
                customer_phone: activeCustomer.phone || null,
                table_code: activeCustomer.tableCode ?? activeTableCode,
                has_discount_access: discountAccess,
                items: items.map((item) => ({
                    menu_id: item.menuId,
                    quantity: item.quantity,
                })),
            });

            // `order_id` adalah alias route-safe dari backend; `public_id`
            // menjadi sumber utama bila payload baru menyertakannya.
            const orderPublicId = response.data.public_id ?? response.data.order_id;

            rememberPendingOrder({
                public_id: orderPublicId,
                code: response.data.order_code,
            });
            router.visit(route('customer.payment.choose', { order: orderPublicId }));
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

            <div className={['cart-panel__items', variant === 'page' ? 'cart-list' : null].filter(Boolean).join(' ')}>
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

            <CartSummary variant={variant} subtotal={total} discountTotal={discountTotal} />

            {error && (
                <div className="notice" data-tone="danger" role="alert">
                    {error}
                </div>
            )}

            <div className="page-cta">
                <Button size="lg" block onClick={handleCheckout} disabled={loading || blockingItems}>
                    {loading ? 'Memproses...' : `Lanjut Pembayaran ${formatRupiah(grandTotal)}`}
                </Button>
            </div>
        </div>
    );
}
