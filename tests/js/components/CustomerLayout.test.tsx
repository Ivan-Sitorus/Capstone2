import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, render, screen } from '@testing-library/react';

const page = vi.hoisted(() => ({
    props: {
        flash: { success: null, error: null, info: null as string | null },
        customer: null as {
            name: string | null;
            phone: string | null;
            has_discount_access: boolean;
            has_identity: boolean;
            table_code: string | null;
            table_number: string | number | null;
        } | null,
    },
}));

const mobile = vi.hoisted(() => ({ value: false }));

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    return {
        usePage: () => page,
        Link: ({ href, children, ...rest }: { href: string; children?: import('react').ReactNode }) =>
            React.createElement('a', { href, ...rest }, children),
    };
});

vi.mock('@/Hooks/useMediaQuery', () => ({
    default: () => mobile.value,
    useIsMobile: () => mobile.value,
}));

const routeMock = vi.hoisted(() =>
    vi.fn((name: string) => {
        const known: Record<string, string> = {
            'customer.menu': '/menu',
            'customer.cart': '/keranjang',
            'customer.history': '/riwayat',
            'customer.about': '/tentang',
        };
        return known[name] ?? `/route/${name}`;
    }),
);

import CustomerLayout from '@/Layouts/CustomerLayout';
import BottomNav from '@/features/customer/components/BottomNav';
import TopNav from '@/features/customer/components/TopNav';
import useCartStore from '@/features/customer/store/cartStore';
import { CUSTOMER_SESSION_KEY } from '@/features/customer/lib/customerSession';

function cartItems(count: number) {
    return Array.from({ length: count }, (_, index) => ({
        menuId: index + 1,
        name: `Menu ${index + 1}`,
        price: 10000,
        discountedPrice: null,
        quantity: 1,
        image: null,
        availableServings: null,
        isAvailable: true,
    }));
}

describe('CustomerLayout', () => {
    beforeEach(() => {
        window.sessionStorage.clear();
        page.props.flash = { success: null, error: null, info: null };
        page.props.customer = null;
        mobile.value = false;
        useCartStore.setState({ items: [], tableCode: null, hydrated: false });
        vi.stubGlobal('route', routeMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        vi.useRealTimers();
    });

    it('renders the shell, skip link, content, and bottom navigation', () => {
        render(
            <CustomerLayout activeTab="riwayat">
                <p>Konten halaman</p>
            </CustomerLayout>,
        );

        expect(screen.getByRole('link', { name: 'Lewati ke konten' })).toHaveAttribute('href', '#main-content');
        expect(screen.getByText('Konten halaman')).toBeInTheDocument();
        expect(document.querySelector('.app-shell')).toHaveAttribute('data-area', 'customer');

        const nav = screen.getByRole('navigation', { name: 'Navigasi pelanggan' });
        expect(nav).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Riwayat' })).toHaveAttribute('aria-current', 'page');
        expect(screen.queryByRole('link', { name: /Keranjang/ })).not.toBeInTheDocument();
    });

    it('renders only the top navigation on tablet/desktop', () => {
        mobile.value = false;

        render(
            <CustomerLayout activeTab="riwayat">
                <p>Konten</p>
            </CustomerLayout>,
        );

        expect(screen.getAllByRole('navigation', { name: 'Navigasi pelanggan' })).toHaveLength(1);
        expect(document.querySelector('.top-nav')).toBeInTheDocument();
        expect(document.querySelector('.bottom-nav')).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Menu' })).toHaveAttribute('href', '/menu');
        expect(screen.getByRole('link', { name: 'Riwayat' })).toHaveAttribute('href', '/riwayat');
        expect(screen.getByRole('link', { name: 'Tentang' })).toHaveAttribute('href', '/tentang');
        expect(screen.queryByRole('link', { name: /Keranjang/ })).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Riwayat' })).toHaveAttribute('aria-current', 'page');
        expect(screen.getByRole('link', { name: 'Menu' })).not.toHaveAttribute('aria-current');
    });

    it('renders only the bottom navigation on mobile', () => {
        mobile.value = true;

        render(
            <CustomerLayout activeTab="menu">
                <p>Konten</p>
            </CustomerLayout>,
        );

        expect(screen.getAllByRole('navigation', { name: 'Navigasi pelanggan' })).toHaveLength(1);
        expect(document.querySelector('.bottom-nav')).toBeInTheDocument();
        expect(document.querySelector('.top-nav')).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Menu' })).toHaveAttribute('href', '/menu');
        expect(screen.getByRole('link', { name: 'Keranjang' })).toHaveAttribute('href', '/keranjang');
        expect(screen.getByRole('link', { name: 'Riwayat' })).toHaveAttribute('href', '/riwayat');
        expect(screen.getByRole('link', { name: 'Tentang' })).toHaveAttribute('href', '/tentang');
        expect(screen.getByRole('link', { name: 'Menu' })).toHaveAttribute('aria-current', 'page');
        expect(screen.getByRole('link', { name: 'Keranjang' })).not.toHaveAttribute('aria-current');
    });

    it('hides the bottom navigation and keeps the content', () => {
        render(
            <CustomerLayout showBottomNav={false} activeTab="menu">
                <p>Konten</p>
            </CustomerLayout>,
        );

        expect(screen.queryByRole('navigation', { name: 'Navigasi pelanggan' })).not.toBeInTheDocument();
        expect(document.querySelector('.app-shell__inner')).toHaveAttribute('data-nav', 'false');
    });

    it('hides the top navigation too when navigation is disabled', () => {
        mobile.value = false;

        render(
            <CustomerLayout showBottomNav={false} activeTab="menu">
                <p>Konten</p>
            </CustomerLayout>,
        );

        expect(screen.queryByRole('navigation', { name: 'Navigasi pelanggan' })).not.toBeInTheDocument();
        expect(document.querySelector('.top-nav')).not.toBeInTheDocument();
    });

    it('clears the cart on mount when no customer session exists', () => {
        useCartStore.setState({ items: cartItems(2), tableCode: 'T01', hydrated: true });

        render(<CustomerLayout>Konten</CustomerLayout>);

        expect(useCartStore.getState().items).toEqual([]);
        expect(useCartStore.getState().tableCode).toBeNull();
    });

    it('keeps the cart when a customer session exists', () => {
        window.sessionStorage.setItem(
            CUSTOMER_SESSION_KEY,
            JSON.stringify({ name: 'Budi', phone: '081200000000', tableCode: 'T01' }),
        );
        useCartStore.setState({ items: cartItems(2), tableCode: 'T01', hydrated: true });

        render(<CustomerLayout>Konten</CustomerLayout>);

        expect(useCartStore.getState().items).toHaveLength(2);
    });

    it('clears the cart and invalid cached session when the cached phone is invalid', () => {
        window.sessionStorage.setItem(
            CUSTOMER_SESSION_KEY,
            JSON.stringify({ name: 'Budi', phone: '', tableCode: 'T01' }),
        );
        useCartStore.setState({ items: cartItems(2), tableCode: 'T01', hydrated: true });

        render(<CustomerLayout>Konten</CustomerLayout>);

        expect(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY)).toBeNull();
        expect(useCartStore.getState().items).toEqual([]);
        expect(useCartStore.getState().tableCode).toBeNull();
    });

    it('clears the cart and corrupt cached session storage', () => {
        window.sessionStorage.setItem(CUSTOMER_SESSION_KEY, 'bukan json');
        useCartStore.setState({ items: cartItems(2), tableCode: 'T01', hydrated: true });

        render(<CustomerLayout>Konten</CustomerLayout>);

        expect(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY)).toBeNull();
        expect(useCartStore.getState().items).toEqual([]);
        expect(useCartStore.getState().tableCode).toBeNull();
    });

    it('hydrates a valid server identity and keeps the cart even when cached storage is corrupt', () => {
        window.sessionStorage.setItem(CUSTOMER_SESSION_KEY, 'bukan json');
        page.props.customer = {
            name: 'Sari',
            phone: '081211112222',
            has_discount_access: true,
            has_identity: true,
            table_code: 'T02',
            table_number: '7',
        };
        useCartStore.setState({ items: cartItems(2), tableCode: 'T02', hydrated: true });

        render(<CustomerLayout>Konten</CustomerLayout>);

        expect(useCartStore.getState().items).toHaveLength(2);
        expect(JSON.parse(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY) ?? 'null')).toEqual({
            name: 'Sari',
            phone: '081211112222',
            hasDiscountAccess: true,
            tableCode: 'T02',
            tableNumber: '7',
        });
    });

    it('hydrates server customer identity into cache and keeps the cart without a cache', () => {
        page.props.customer = {
            name: 'Sari',
            phone: '081211112222',
            has_discount_access: true,
            has_identity: true,
            table_code: 'T01',
            table_number: '5',
        };
        useCartStore.setState({ items: cartItems(2), tableCode: 'T01', hydrated: true });

        render(<CustomerLayout>Konten</CustomerLayout>);

        expect(useCartStore.getState().items).toHaveLength(2);
        expect(JSON.parse(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY) ?? 'null')).toEqual({
            name: 'Sari',
            phone: '081211112222',
            hasDiscountAccess: true,
            tableCode: 'T01',
            tableNumber: '5',
        });
    });

    it('overwrites a stale cache with the canonical server customer identity', () => {
        window.sessionStorage.setItem(
            CUSTOMER_SESSION_KEY,
            JSON.stringify({ name: 'Lama', phone: '089999999999', tableCode: 'T01' }),
        );
        page.props.customer = {
            name: 'Sari',
            phone: '081211112222',
            has_discount_access: false,
            has_identity: true,
            table_code: 'T02',
            table_number: 7,
        };
        useCartStore.setState({ items: cartItems(2), tableCode: 'T01', hydrated: true });

        render(<CustomerLayout>Konten</CustomerLayout>);

        expect(useCartStore.getState().items).toHaveLength(2);
        expect(JSON.parse(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY) ?? 'null')).toEqual({
            name: 'Sari',
            phone: '081211112222',
            hasDiscountAccess: false,
            tableCode: 'T02',
            tableNumber: '7',
        });
    });

    it('shows a flash info toast and removes it after five seconds', () => {
        vi.useFakeTimers();
        page.props.flash = { success: null, error: null, info: 'Menunggu konfirmasi pembayaran' };

        render(<CustomerLayout>Konten</CustomerLayout>);

        expect(screen.getByRole('status')).toHaveTextContent('Menunggu konfirmasi pembayaran');

        act(() => {
            vi.advanceTimersByTime(5000);
        });

        expect(screen.queryByRole('status')).not.toBeInTheDocument();
    });

    it('does not show a toast when flash info is empty', () => {
        render(<CustomerLayout>Konten</CustomerLayout>);

        expect(screen.queryByRole('status')).not.toBeInTheDocument();
    });
});

describe('TopNav', () => {
    beforeEach(() => {
        window.sessionStorage.clear();
        mobile.value = false;
        useCartStore.setState({ items: [], tableCode: null, hydrated: false });
        vi.stubGlobal('route', routeMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('renders the three desktop tabs without the cart tab', () => {
        render(<TopNav activeTab="menu" />);

        expect(screen.getByRole('navigation', { name: 'Navigasi pelanggan' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Menu' })).toHaveAttribute('href', '/menu');
        expect(screen.getByRole('link', { name: 'Riwayat' })).toHaveAttribute('href', '/riwayat');
        expect(screen.getByRole('link', { name: 'Tentang' })).toHaveAttribute('href', '/tentang');
        expect(screen.queryByRole('link', { name: /Keranjang/ })).not.toBeInTheDocument();
    });

    it('marks only the active tab with aria-current', () => {
        render(<TopNav activeTab="tentang" />);

        expect(screen.getByRole('link', { name: 'Tentang' })).toHaveAttribute('aria-current', 'page');
        expect(screen.getByRole('link', { name: 'Menu' })).not.toHaveAttribute('aria-current');
        expect(screen.getByRole('link', { name: 'Riwayat' })).not.toHaveAttribute('aria-current');
    });

    it('renders no active state for a tab that is not part of the top navigation', () => {
        render(<TopNav activeTab="cart" />);

        expect(screen.getByRole('link', { name: 'Menu' })).not.toHaveAttribute('aria-current');
        expect(screen.getByRole('link', { name: 'Riwayat' })).not.toHaveAttribute('aria-current');
        expect(screen.getByRole('link', { name: 'Tentang' })).not.toHaveAttribute('aria-current');
    });
});

describe('BottomNav', () => {
    beforeEach(() => {
        window.sessionStorage.clear();
        mobile.value = false;
        useCartStore.setState({ items: [], tableCode: null, hydrated: false });
        vi.stubGlobal('route', routeMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('links the desktop tabs to their routes', () => {
        render(<BottomNav activeTab="menu" />);

        expect(screen.getByRole('link', { name: 'Menu' })).toHaveAttribute('href', '/menu');
        expect(screen.getByRole('link', { name: 'Menu' })).toHaveAttribute('aria-current', 'page');
        expect(screen.getByRole('link', { name: 'Riwayat' })).toHaveAttribute('href', '/riwayat');
        expect(screen.getByRole('link', { name: 'Tentang' })).toHaveAttribute('href', '/tentang');
        expect(screen.queryByRole('link', { name: /Keranjang/ })).not.toBeInTheDocument();
    });

    it('renders all four tabs on mobile with the active tab marked', () => {
        mobile.value = true;

        render(<BottomNav activeTab="riwayat" />);

        expect(screen.getByRole('navigation', { name: 'Navigasi pelanggan' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Menu' })).toHaveAttribute('href', '/menu');
        expect(screen.getByRole('link', { name: 'Keranjang' })).toHaveAttribute('href', '/keranjang');
        expect(screen.getByRole('link', { name: 'Riwayat' })).toHaveAttribute('href', '/riwayat');
        expect(screen.getByRole('link', { name: 'Tentang' })).toHaveAttribute('href', '/tentang');
        expect(screen.getByRole('link', { name: 'Riwayat' })).toHaveAttribute('aria-current', 'page');
        expect(screen.getByRole('link', { name: 'Menu' })).not.toHaveAttribute('aria-current');
    });

    it('adds the cart tab with a count badge on mobile', () => {
        mobile.value = true;
        useCartStore.setState({ items: cartItems(2), tableCode: 'T01', hydrated: true });

        render(<BottomNav activeTab="cart" />);

        const cartLink = screen.getByRole('link', { name: 'Keranjang, 2 item' });
        expect(cartLink).toHaveAttribute('href', '/keranjang');
        expect(cartLink).toHaveAttribute('aria-current', 'page');
        expect(cartLink.querySelector('.nav-count-badge')).toHaveTextContent('2');
    });

    it('omits the cart badge when the cart is empty', () => {
        mobile.value = true;

        render(<BottomNav activeTab="menu" />);

        const cartLink = screen.getByRole('link', { name: 'Keranjang' });
        expect(cartLink.querySelector('.nav-count-badge')).not.toBeInTheDocument();
    });
});
