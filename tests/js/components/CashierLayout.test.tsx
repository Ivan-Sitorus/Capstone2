import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen } from '@testing-library/react';

const routeMock = vi.hoisted(() => {
    const resolve = (name: string) => `/route/${name}`;
    (globalThis as unknown as { route: typeof resolve }).route = resolve;
    return vi.fn(resolve);
});

const page = vi.hoisted(() => ({
    props: {
        flash: { success: null as string | null, error: null as string | null },
        pendingOrderCount: 3,
        cafe: { name: 'Kopi Kita', logo_url: null as string | null },
    },
}));

const inertia = vi.hoisted(() => ({
    post: vi.fn(),
}));

const mobile = vi.hoisted(() => ({ value: false }));

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');
    type LinkProps = {
        href: string;
        children?: import('react').ReactNode;
        prefetch?: boolean;
        cacheFor?: string;
        [key: string]: unknown;
    };

    return {
        usePage: () => page,
        router: inertia,
        Link: ({ href, children, prefetch: _prefetch, cacheFor: _cacheFor, ...rest }: LinkProps) =>
            React.createElement('a', { href, ...rest }, children),
    };
});

vi.mock('@base-ui/react/drawer', async () => {
    const React = await import('react');
    type BasicProps = { children?: import('react').ReactNode; [key: string]: unknown };
    const passthrough = ({ children }: BasicProps) => React.createElement('div', null, children);
    const button = ({ children, ...rest }: BasicProps) => React.createElement('button', rest, children);

    return {
        Drawer: {
            Root: passthrough,
            Trigger: button,
            Portal: passthrough,
            Backdrop: () => null,
            Viewport: passthrough,
            Popup: passthrough,
            Title: ({ children }: BasicProps) => React.createElement('h2', null, children),
            Close: button,
            Content: passthrough,
        },
    };
});

vi.mock('@/Hooks/useMediaQuery', () => ({
    default: () => mobile.value,
    useIsMobile: () => mobile.value,
}));

import CashierLayout, { useCashierSidebar } from '@/Layouts/CashierLayout';

function Probe() {
    const sidebar = useCashierSidebar();
    return <output data-testid="sidebar-probe">{`${sidebar.collapsed}:${sidebar.width}`}</output>;
}

function resetPage() {
    page.props.flash = { success: null, error: null };
    page.props.pendingOrderCount = 3;
    page.props.cafe = { name: 'Kopi Kita', logo_url: null };
}

describe('CashierLayout', () => {
    beforeEach(() => {
        resetPage();
        mobile.value = false;
        window.localStorage.clear();
        window.history.pushState({}, '', '/');
        inertia.post.mockClear();
        routeMock.mockClear();
        (globalThis as unknown as { route: typeof routeMock }).route = routeMock;
    });

    afterEach(() => {
        vi.useRealTimers();
        window.localStorage.clear();
    });

    it('renders the brand, navigation, active link, pending badge, and logout', () => {
        window.history.pushState({}, '', '/route/kasir.order-history');

        render(
            <CashierLayout>
                <p>Halaman kasir</p>
            </CashierLayout>,
        );

        expect(screen.getByText('Kopi Kita')).toBeInTheDocument();
        expect(screen.getByText('Halaman kasir')).toBeInTheDocument();

        const active = screen.getByRole('link', { name: 'Riwayat Pesanan' });
        expect(active).toHaveAttribute('href', '/route/kasir.order-history');
        expect(active).toHaveAttribute('data-active', 'true');

        const pending = screen.getByRole('link', { name: 'Pesanan Aktif, 3 pesanan tertunda' });
        expect(pending).toHaveAttribute('href', '/route/kasir.active-orders');
        expect(pending.querySelector('.nav-count-badge')).toHaveTextContent('3');

        expect(screen.getByRole('link', { name: 'Dashboard' })).toHaveAttribute('data-active', 'false');

        fireEvent.click(screen.getByRole('button', { name: 'Keluar' }));
        expect(routeMock).toHaveBeenCalledWith('logout');
        expect(inertia.post).toHaveBeenCalledWith('/route/logout');
    });

    it('collapses and expands the sidebar, persisting the choice and updating the context', () => {
        render(
            <CashierLayout fullscreen>
                <Probe />
            </CashierLayout>,
        );

        expect(screen.getByTestId('sidebar-probe')).toHaveTextContent('false:260');
        expect(screen.getByRole('main')).toHaveClass('cashier-main');

        fireEvent.click(screen.getByRole('button', { name: 'Collapse sidebar' }));

        expect(document.querySelector('.cashier-sidebar')).toHaveAttribute('data-collapsed', 'true');
        expect(screen.getByTestId('sidebar-probe')).toHaveTextContent('true:84');
        expect(window.localStorage.getItem('cashier-sidebar-collapsed')).toBe('true');
        expect(screen.queryByText('Dashboard')).not.toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Expand sidebar' })).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Expand sidebar' }));

        expect(document.querySelector('.cashier-sidebar')).toHaveAttribute('data-collapsed', 'false');
        expect(screen.getByTestId('sidebar-probe')).toHaveTextContent('false:260');
        expect(window.localStorage.getItem('cashier-sidebar-collapsed')).toBe('false');
        expect(screen.getByText('Dashboard')).toBeInTheDocument();
    });

    it('starts collapsed when localStorage says so', () => {
        window.localStorage.setItem('cashier-sidebar-collapsed', 'true');

        render(<CashierLayout>Konten</CashierLayout>);

        expect(document.querySelector('.cashier-sidebar')).toHaveAttribute('data-collapsed', 'true');
        expect(screen.queryByText('Kopi Kita')).not.toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Expand sidebar' })).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'Pesanan Aktif, 3 pesanan tertunda' })).toBeInTheDocument();
    });

    it('uses the plain wrapper instead of the fullscreen main when not fullscreen', () => {
        render(<CashierLayout>Konten</CashierLayout>);

        expect(document.querySelector('.cashier-main--plain')).toBeInTheDocument();
        expect(document.querySelector('.cashier-panel')).toContainElement(screen.getByText('Konten'));
        expect(document.querySelector('.cashier-main')).not.toBeInTheDocument();
    });

    it('shows a success toast and dismisses it after three seconds', () => {
        vi.useFakeTimers();
        page.props.flash = { success: 'Pesanan disimpan', error: null };

        render(<CashierLayout>Konten</CashierLayout>);

        const toast = screen.getByRole('status');
        expect(toast).toHaveAttribute('data-tone', 'success');
        expect(toast).toHaveTextContent('Pesanan disimpan');

        act(() => {
            vi.advanceTimersByTime(3000);
        });

        expect(screen.queryByRole('status')).not.toBeInTheDocument();
    });

    it('shows an error toast for flash errors', () => {
        page.props.flash = { success: null, error: 'Gagal menyimpan' };

        render(<CashierLayout>Konten</CashierLayout>);

        expect(screen.getByRole('status')).toHaveAttribute('data-tone', 'error');
        expect(screen.getByRole('status')).toHaveTextContent('Gagal menyimpan');
    });

    it('does not render a toast without flash messages', () => {
        render(<CashierLayout>Konten</CashierLayout>);

        expect(screen.queryByRole('status')).not.toBeInTheDocument();
    });

    it('replaces the desktop sidebar with a hamburger drawer on mobile', () => {
        mobile.value = true;

        render(<CashierLayout>Konten mobile</CashierLayout>);

        expect(document.querySelector('.cashier-sidebar')).not.toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Buka menu navigasi' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Tutup menu' })).toBeInTheDocument();
        expect(screen.getByRole('main')).toHaveClass('cashier-main--plain-mobile');
    });
});
