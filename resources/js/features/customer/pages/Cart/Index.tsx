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
    hasServerCustomerIdentity,
    hydrateFromServerCustomer,
    isValidCustomerPhone,
    readCustomerSession,
    syncIdentityToServer,
} from '@/features/customer/lib/customerSession';
import { normalizeMaxItemQuantity } from '@/features/customer/lib/cartRules';
import { useIsMobile } from '@/Hooks/useMediaQuery';
import { PageHeader } from '@/Components/ui/ds';
import type { CustomerSession } from '@/features/customer/lib/customerSession';
import type { SharedProps } from '@/types/shared';

export default function CustomerCart() {
    const isMobile = useIsMobile();
    const { limits, customer: serverCustomer } = usePage().props as SharedProps;
    const maxItemQuantity = normalizeMaxItemQuantity(limits?.customer_max_item_quantity);
    const { setTable, hydrated, count } = useCart();
    const [customer] = useState<CustomerSession | null>(() =>
        hydrateFromServerCustomer(serverCustomer, readCustomerSession()),
    );
    const syncAttemptedRef = useRef(false);

    useEffect(() => {
        setTable(customer?.tableCode ?? null);
    }, [customer, setTable]);

    useEffect(() => {
        if (syncAttemptedRef.current) return;
        if (hasServerCustomerIdentity(serverCustomer)) return;
        if (!customer?.name || !isValidCustomerPhone(customer.phone)) return;

        syncAttemptedRef.current = true;
        void syncIdentityToServer(customer).catch(() => {
            // Server tetap otoritatif; kegagalan sinkronisasi tidak memblokir UI.
        });
    }, [customer, serverCustomer]);

    useEffect(() => {
        if (!hydrated || isMobile) return;

        router.visit(
            customer?.tableCode ? route('customer.menu', { meja: customer.tableCode }) : route('customer.menu'),
            { replace: true },
        );
    }, [customer, hydrated, isMobile]);

    if (!hydrated || !isMobile) return null;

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
