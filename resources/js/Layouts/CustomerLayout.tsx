import type { ReactNode } from 'react';
import { useEffect, useState } from 'react';
import { usePage } from '@inertiajs/react';
import BottomNav from '@/features/customer/components/BottomNav';
import TopNav from '@/features/customer/components/TopNav';
import useCartStore from '@/features/customer/store/cartStore';
import {
    clearCustomerSession,
    hasValidCustomerIdentity,
    hydrateFromServerCustomer,
    readCustomerSession,
} from '@/features/customer/lib/customerSession';
import { useIsMobile } from '@/Hooks/useMediaQuery';
import { Toast, ToastRegion } from '@/Components/ui/ds';
import type { SharedProps } from '@/types/shared';

/**
 * `flash.info` is read by this layout but is not shared by
 * `HandleInertiaRequests::share()` today; the intersection keeps the existing
 * behaviour typed without widening the canonical `Flash` contract.
 */
type FlashWithInfo = SharedProps['flash'] & { info?: string | null };

export interface CustomerLayoutProps {
    children?: ReactNode;
    activeTab?: string;
    showBottomNav?: boolean;
}

/**
 * Shell pelanggan: latar motif SVG (seamless, tanpa background-attachment fixed),
 * kontainer fluid 430px di ponsel, lalu lebar tablet/desktop dari token shell.
 */
export default function CustomerLayout({ children, activeTab = 'menu', showBottomNav = true }: CustomerLayoutProps) {
    const { flash, customer } = usePage().props as SharedProps & { flash: FlashWithInfo };
    const [info, setInfo] = useState<string | null>(null);
    const isMobile = useIsMobile();

    useEffect(() => {
        try {
            const hydrated = hydrateFromServerCustomer(customer, readCustomerSession());

            if (!hasValidCustomerIdentity(hydrated)) {
                clearCustomerSession();
                useCartStore.getState().clearCart();
            }
        } catch (_) {
            // sessionStorage can be unavailable (private mode/privacy settings).
        }
    }, [customer]);

    /* ── Flash info toast ── */
    useEffect(() => {
        if (!flash?.info) return undefined;

        setInfo(flash.info);
        const timer = setTimeout(() => setInfo(null), 5000);
        return () => clearTimeout(timer);
    }, [flash]);

    return (
        <div className="app-shell" data-area="customer">
            <div className="app-shell__backdrop" aria-hidden="true" />

            <div className="app-shell__inner" data-nav={showBottomNav ? 'true' : 'false'}>
                <a className="skip-link" href="#main-content">
                    Lewati ke konten
                </a>

                {showBottomNav && !isMobile && <TopNav activeTab={activeTab} />}

                <div className="app-shell__content" id="main-content">
                    {children}
                </div>

                {showBottomNav && isMobile && <BottomNav activeTab={activeTab} />}
            </div>

            <ToastRegion>{info && <Toast icon={<span aria-hidden="true">⏳</span>}>{info}</Toast>}</ToastRegion>
        </div>
    );
}
