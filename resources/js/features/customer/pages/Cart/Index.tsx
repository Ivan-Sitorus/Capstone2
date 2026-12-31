/**
 * Halaman keranjang pelanggan (mobile).
 *
 * Desktop memakai aside keranjang di halaman menu sebagai surface checkout,
 * jadi rute ini mengalihkan ke /pelanggan/menu pada layar >= 768px.
 *
 * Data: store keranjang (Zustand) + sessionStorage + props Inertia
 * (`limits`, shared `customer`).
 * Side effects: sinkronisasi cache ke sesi server, rehidrasi meja, redirect
 * desktop.
 */
import { useEffect, useRef, useState } from 'react';
import { router, Head, usePage } from '@inertiajs/react';
import CustomerLayout from '@/Layouts/CustomerLayout';
import CustomerCartPanel from '@/features/customer/components/CustomerCartPanel';
import useCart from '@/features/customer/hooks/useCart';
import {
    clearCustomerSession,
    hasCachedTableMismatch,
    hasServerCustomerIdentity,
    hasValidCustomerIdentity,
    hydrateFromServerCustomer,
    readCustomerSession,
    syncIdentityToServer,
} from '@/features/customer/lib/customerSession';
import { normalizeMaxItemQuantity } from '@/features/customer/lib/cartRules';
import { useIsMobile } from '@/Hooks/useMediaQuery';
import { PageHeader } from '@/Components/ui/ds';
import type { CustomerSession } from '@/features/customer/lib/customerSession';
import type { SharedProps } from '@/types/shared';

function normalizeTableCode(tableCode: string | null | undefined): string | null {
    const trimmed = typeof tableCode === 'string' ? tableCode.trim() : '';

    return trimmed === '' ? null : trimmed;
}

export default function CustomerCart() {
    const isMobile = useIsMobile();
    const { limits, customer: serverCustomer } = usePage().props as SharedProps;
    const maxItemQuantity = normalizeMaxItemQuantity(limits?.customer_max_item_quantity);
    const { setTable, hydrated, count, clearCart } = useCart();
    const [customer] = useState<CustomerSession | null>(() =>
        hydrateFromServerCustomer(serverCustomer, readCustomerSession()),
    );
    const syncAttemptedRef = useRef(false);
    const redirectAttemptedRef = useRef(false);

    useEffect(() => {
        setTable(customer?.tableCode ?? null);
    }, [customer, setTable]);

    useEffect(() => {
        if (hasServerCustomerIdentity(serverCustomer)) return;
        if (redirectAttemptedRef.current) return;

        const cached = readCustomerSession();
        const serverTableCode = normalizeTableCode(serverCustomer?.table_code);

        if (!hasValidCustomerIdentity(cached) || hasCachedTableMismatch(serverCustomer, cached)) {
            redirectAttemptedRef.current = true;
            clearCustomerSession();
            clearCart();
            router.visit(route('customer.entry', serverTableCode ? { meja: serverTableCode } : undefined), {
                replace: true,
            });
            return;
        }

        if (syncAttemptedRef.current) return;

        syncAttemptedRef.current = true;
        void syncIdentityToServer(cached).catch(() => {
            // Server tetap otoritatif; kegagalan sinkronisasi tidak memblokir UI.
        });
    }, [serverCustomer, clearCart]);

    useEffect(() => {
        if (!hydrated || isMobile || redirectAttemptedRef.current) return;
        if (!hasValidCustomerIdentity(customer)) return;

        router.visit(
            customer.tableCode ? route('customer.menu', { meja: customer.tableCode }) : route('customer.menu'),
            { replace: true },
        );
    }, [customer, hydrated, isMobile]);

    const cacheOnly = !hasServerCustomerIdentity(serverCustomer);
    const tableMismatch = cacheOnly && hasCachedTableMismatch(serverCustomer, customer);

    if (!hydrated || !isMobile || tableMismatch) return null;
    if (!hasValidCustomerIdentity(customer)) return null;

    return (
        <CustomerLayout activeTab="cart">
            <Head>
                <title>Keranjang - MinePOS</title>
            </Head>

            <div className="cart-page">
                <PageHeader
                    center
                    flush
                    titleVariant="eyebrow"
                    title="Keranjang"
                    subtitle={count > 0 ? `Item Tersimpan: ${count}` : undefined}
                />

                <CustomerCartPanel variant="page" maxItemQuantity={maxItemQuantity} customer={customer} />
            </div>
        </CustomerLayout>
    );
}
