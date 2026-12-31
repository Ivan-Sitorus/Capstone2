import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, waitFor } from '@testing-library/react';

const axiosMock = vi.hoisted(() => ({
    post: vi.fn(),
}));

const inertia = vi.hoisted(() => ({
    visit: vi.fn(),
}));

const mobile = vi.hoisted(() => ({ value: true }));

const page = vi.hoisted(() => ({
    props: {
        limits: { customer_max_item_quantity: 2 },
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

vi.mock('axios', () => ({
    default: axiosMock,
}));

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    return {
        Head: ({ children }: { children?: import('react').ReactNode }) =>
            React.createElement(React.Fragment, null, children),
        router: inertia,
        usePage: () => page,
    };
});

vi.mock('@/Layouts/CustomerLayout', async () => {
    const React = await import('react');

    return {
        default: ({ children }: { children?: import('react').ReactNode }) =>
            React.createElement('div', { 'data-testid': 'customer-layout' }, children),
    };
});

vi.mock('@/Hooks/useMediaQuery', () => ({
    default: () => mobile.value,
    useIsMobile: () => mobile.value,
}));

vi.mock('@/features/customer/components/CustomerCartPanel', async () => {
    const React = await import('react');

    return {
        default: ({ customer }: { customer?: { name?: string } | null }) =>
            React.createElement('div', {
                'data-testid': 'cart-panel',
                'data-customer': customer?.name ?? '',
            }),
    };
});

const routeMock = vi.hoisted(() =>
    vi.fn((name: string, params?: { meja?: string }) =>
        params?.meja ? `/route/${name}/${params.meja}` : `/route/${name}`,
    ),
);

import CustomerCart from '@/features/customer/pages/Cart/Index';
import { CUSTOMER_SESSION_KEY } from '@/features/customer/lib/customerSession';
import useCartStore from '@/features/customer/store/cartStore';

function cartItem() {
    return {
        menuId: 1,
        name: 'Kopi Susu',
        price: 18000,
        discountedPrice: null,
        quantity: 1,
        image: null,
        availableServings: 5,
        isAvailable: true,
    };
}

describe('Customer Cart page identity', () => {
    beforeEach(() => {
        window.sessionStorage.clear();
        useCartStore.setState({ items: [], tableCode: null, hydrated: false });
        inertia.visit.mockClear();
        routeMock.mockClear();
        axiosMock.post.mockReset();
        axiosMock.post.mockResolvedValue({ data: { message: 'Identitas tersimpan.' } });
        mobile.value = true;
        page.props.customer = null;
        vi.stubGlobal('route', routeMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('hydrates canonical server identity and passes it to the cart panel without syncing', async () => {
        page.props.customer = {
            name: 'Sari',
            phone: '081211112222',
            has_discount_access: true,
            has_identity: true,
            table_code: 'T02',
            table_number: '7',
        };

        render(<CustomerCart />);

        await waitFor(() => {
            expect(screen.getByTestId('cart-panel')).toHaveAttribute('data-customer', 'Sari');
        });
        expect(axiosMock.post).not.toHaveBeenCalled();
        expect(useCartStore.getState().tableCode).toBe('T02');
        expect(JSON.parse(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY) ?? 'null')).toEqual({
            name: 'Sari',
            phone: '081211112222',
            hasDiscountAccess: true,
            tableCode: 'T02',
            tableNumber: '7',
        });
    });

    it('syncs a cache-only identity once and passes the effective customer to the panel', async () => {
        window.sessionStorage.setItem(
            CUSTOMER_SESSION_KEY,
            JSON.stringify({
                name: 'Budi',
                phone: '081200000000',
                hasDiscountAccess: true,
                tableCode: 'T01',
                tableNumber: '5',
            }),
        );

        const { rerender } = render(<CustomerCart />);

        await waitFor(() => {
            expect(screen.getByTestId('cart-panel')).toHaveAttribute('data-customer', 'Budi');
        });
        await waitFor(() => {
            expect(axiosMock.post).toHaveBeenCalledWith(
                '/route/customer.identity.submit',
                {
                    customer_name: 'Budi',
                    phone: '081200000000',
                    meja: 'T01',
                    has_discount_access: true,
                },
                expect.objectContaining({ withXSRFToken: true, withCredentials: true }),
            );
        });

        rerender(<CustomerCart />);
        await Promise.resolve();

        expect(axiosMock.post).toHaveBeenCalledTimes(1);
        expect(useCartStore.getState().tableCode).toBe('T01');
    });

    it('uses the server table code when server identity is valid and a stale cache exists', async () => {
        window.sessionStorage.setItem(
            CUSTOMER_SESSION_KEY,
            JSON.stringify({
                name: 'Lama',
                phone: '089999999999',
                hasDiscountAccess: true,
                tableCode: 'T01',
                tableNumber: '5',
            }),
        );
        page.props.customer = {
            name: 'Sari',
            phone: '081211112222',
            has_discount_access: false,
            has_identity: true,
            table_code: 'T02',
            table_number: 7,
        };

        render(<CustomerCart />);

        await waitFor(() => {
            expect(screen.getByTestId('cart-panel')).toHaveAttribute('data-customer', 'Sari');
        });
        expect(axiosMock.post).not.toHaveBeenCalled();
        expect(inertia.visit).not.toHaveBeenCalled();
        expect(useCartStore.getState().tableCode).toBe('T02');
        expect(JSON.parse(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY) ?? 'null')).toEqual({
            name: 'Sari',
            phone: '081211112222',
            hasDiscountAccess: false,
            tableCode: 'T02',
            tableNumber: '7',
        });
    });

    it('does not overwrite the server table when the cached identity belongs to another table', async () => {
        page.props.customer = {
            name: null,
            phone: null,
            has_discount_access: false,
            has_identity: false,
            table_code: 'T02',
            table_number: '7',
        };
        window.sessionStorage.setItem(
            CUSTOMER_SESSION_KEY,
            JSON.stringify({
                name: 'Budi',
                phone: '081200000000',
                hasDiscountAccess: true,
                tableCode: 'T01',
                tableNumber: '5',
            }),
        );
        useCartStore.setState({ items: [cartItem()], tableCode: 'T01', hydrated: true });

        const { container, rerender } = render(<CustomerCart />);

        await waitFor(() => {
            expect(inertia.visit).toHaveBeenCalledWith('/route/customer.entry/T02', { replace: true });
        });
        expect(routeMock).toHaveBeenCalledWith('customer.entry', { meja: 'T02' });
        expect(axiosMock.post).not.toHaveBeenCalled();
        expect(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY)).toBeNull();
        expect(useCartStore.getState().items).toEqual([]);
        expect(useCartStore.getState().tableCode).toBeNull();
        expect(container).toBeEmptyDOMElement();
        expect(inertia.visit).toHaveBeenCalledTimes(1);

        rerender(<CustomerCart />);
        await Promise.resolve();
        expect(inertia.visit).toHaveBeenCalledTimes(1);
        expect(axiosMock.post).not.toHaveBeenCalled();
    });

    it('clears an empty-phone cached identity and redirects to entry with the server table code', async () => {
        page.props.customer = {
            name: null,
            phone: null,
            has_discount_access: false,
            has_identity: false,
            table_code: 'T02',
            table_number: '7',
        };
        window.sessionStorage.setItem(
            CUSTOMER_SESSION_KEY,
            JSON.stringify({ name: 'Budi', phone: '', tableCode: 'T01' }),
        );
        useCartStore.setState({ items: [cartItem()], tableCode: 'T01', hydrated: true });

        const { container } = render(<CustomerCart />);

        await waitFor(() => {
            expect(inertia.visit).toHaveBeenCalledWith('/route/customer.entry/T02', { replace: true });
        });
        expect(axiosMock.post).not.toHaveBeenCalled();
        expect(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY)).toBeNull();
        expect(useCartStore.getState().items).toEqual([]);
        expect(useCartStore.getState().tableCode).toBeNull();
        expect(container).toBeEmptyDOMElement();
    });

    it('clears corrupt cache and redirects to bare entry when server table is unknown', async () => {
        window.sessionStorage.setItem(CUSTOMER_SESSION_KEY, 'bukan json');
        useCartStore.setState({ items: [cartItem()], tableCode: 'T01', hydrated: true });

        const { container } = render(<CustomerCart />);

        await waitFor(() => {
            expect(inertia.visit).toHaveBeenCalledWith('/route/customer.entry', { replace: true });
        });
        expect(axiosMock.post).not.toHaveBeenCalled();
        expect(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY)).toBeNull();
        expect(useCartStore.getState().items).toEqual([]);
        expect(useCartStore.getState().tableCode).toBeNull();
        expect(container).toBeEmptyDOMElement();
    });

    it('redirects an absent cached identity to entry without syncing or rendering the cart', async () => {
        page.props.customer = {
            name: null,
            phone: null,
            has_discount_access: false,
            has_identity: false,
            table_code: 'T02',
            table_number: '7',
        };
        useCartStore.setState({ items: [cartItem()], tableCode: 'T01', hydrated: true });

        const { container } = render(<CustomerCart />);

        await waitFor(() => {
            expect(inertia.visit).toHaveBeenCalledWith('/route/customer.entry/T02', { replace: true });
        });
        expect(axiosMock.post).not.toHaveBeenCalled();
        expect(useCartStore.getState().items).toEqual([]);
        expect(useCartStore.getState().tableCode).toBeNull();
        expect(container).toBeEmptyDOMElement();
    });

    it('syncs a whitespace-padded cached session with trimmed payload', async () => {
        window.sessionStorage.setItem(
            CUSTOMER_SESSION_KEY,
            JSON.stringify({
                name: '  Budi  ',
                phone: ' 081200000000 ',
                hasDiscountAccess: true,
                tableCode: ' T01 ',
                tableNumber: ' 5 ',
            }),
        );

        render(<CustomerCart />);

        await waitFor(() => {
            expect(screen.getByTestId('cart-panel')).toHaveAttribute('data-customer', 'Budi');
        });
        await waitFor(() => {
            expect(axiosMock.post).toHaveBeenCalledWith(
                '/route/customer.identity.submit',
                {
                    customer_name: 'Budi',
                    phone: '081200000000',
                    meja: 'T01',
                    has_discount_access: true,
                },
                expect.objectContaining({ withXSRFToken: true, withCredentials: true }),
            );
        });
    });

    it('redirects desktop visitors to the menu for the effective table', async () => {
        mobile.value = false;
        page.props.customer = {
            name: 'Sari',
            phone: '081211112222',
            has_discount_access: false,
            has_identity: true,
            table_code: 'T02',
            table_number: '7',
        };

        render(<CustomerCart />);

        await waitFor(() => {
            expect(inertia.visit).toHaveBeenCalledWith('/route/customer.menu/T02', { replace: true });
        });
    });
});
