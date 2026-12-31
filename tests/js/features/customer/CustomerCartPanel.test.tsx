import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';

const axiosMock = vi.hoisted(() => ({
    get: vi.fn(),
    post: vi.fn(),
}));

const routerMock = vi.hoisted(() => ({
    visit: vi.fn(),
}));

vi.mock('axios', () => ({
    default: axiosMock,
}));

vi.mock('@inertiajs/react', () => ({
    router: routerMock,
}));

import CustomerCartPanel from '@/features/customer/components/CustomerCartPanel';
import useCartStore from '@/features/customer/store/cartStore';
import type { Menu } from '@/types/models';

const routeMock = vi.hoisted(() =>
    vi.fn((name: string, params?: { meja?: string }) =>
        params?.meja ? `/route/${name}/${params.meja}` : `/route/${name}`,
    ),
);

function menu(overrides: Partial<Menu> = {}): Menu {
    return {
        id: 1,
        category_id: 1,
        name: 'Kopi Susu',
        price: 18000,
        discounted_price: null,
        image: '/images/kopi-susu.webp',
        status: 'active',
        available_servings: 5,
        is_available: true,
        availability_status: 'remaining',
        ...overrides,
    };
}

function seedCart() {
    useCartStore.setState({
        items: [
            {
                menuId: 1,
                name: 'Kopi Susu',
                price: 18000,
                discountedPrice: null,
                quantity: 1,
                image: '/images/kopi-susu.webp',
                availableServings: 5,
                isAvailable: true,
            },
        ],
        tableCode: 'T01',
        hydrated: true,
    });
}

describe('CustomerCartPanel snapshot refresh', () => {
    beforeEach(() => {
        axiosMock.get.mockReset();
        axiosMock.post.mockReset();
        routeMock.mockClear();
        vi.stubGlobal('route', routeMock);
        window.sessionStorage.clear();
        useCartStore.setState({ items: [], tableCode: null, hydrated: false });
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        window.sessionStorage.clear();
    });

    it('refreshes cart price and stock from the snapshot endpoint on mount', async () => {
        seedCart();
        axiosMock.get.mockResolvedValue({
            data: {
                menus: [
                    menu({
                        price: 20000,
                        discounted_price: 15000,
                        available_servings: 2,
                        is_available: true,
                        availability_status: 'remaining',
                    }),
                ],
            },
        });

        render(<CustomerCartPanel maxItemQuantity={10} hasDiscountAccess />);

        await waitFor(() => {
            expect(useCartStore.getState().items[0]).toMatchObject({
                menuId: 1,
                price: 20000,
                discountedPrice: 15000,
                availableServings: 2,
                isAvailable: true,
            });
        });

        expect(axiosMock.get).toHaveBeenCalledWith(
            '/route/customer.menu.snapshot',
            expect.objectContaining({
                params: { ids: '1' },
            }),
        );
    });

    it('marks a missing menu unavailable without deleting the cart item', async () => {
        seedCart();
        axiosMock.get.mockResolvedValue({ data: { menus: [] } });

        render(<CustomerCartPanel maxItemQuantity={10} />);

        await waitFor(() => {
            expect(useCartStore.getState().items[0]).toMatchObject({
                menuId: 1,
                isAvailable: false,
                availableServings: null,
            });
        });

        expect(useCartStore.getState().items).toHaveLength(1);
        expect(screen.getByText(/Menu tidak tersedia/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Lanjut Pembayaran/ })).toBeDisabled();
    });

    it('renders the same simplified price hierarchy in the aside variant', () => {
        useCartStore.setState({
            items: [
                {
                    menuId: 1,
                    name: 'Kopi Susu',
                    price: 18000,
                    discountedPrice: 15000,
                    quantity: 1,
                    image: '/images/kopi-susu.webp',
                    availableServings: 5,
                    isAvailable: true,
                },
            ],
            tableCode: 'T01',
            hydrated: true,
        });
        axiosMock.get.mockResolvedValue({ data: { menus: [menu({ discounted_price: 15000 })] } });

        const { container } = render(
            <div className="cart-aside">
                <CustomerCartPanel variant="aside" maxItemQuantity={10} hasDiscountAccess />
            </div>,
        );

        const aside = container.querySelector('.cart-aside') as HTMLElement;
        expect(within(aside).getByRole('heading', { name: 'Keranjang' })).toBeInTheDocument();
        expect(aside.querySelector('.cart-item__original')).toHaveTextContent('Rp18.000');
        expect(aside.querySelector('.cart-item__meta')).toBeNull();
        expect(aside.querySelectorAll('.cart-item__subtotal')).toHaveLength(1);
        expect(aside.querySelector('.cart-item__subtotal')).toHaveTextContent('Rp15.000');

        const pricing = aside.querySelector('.cart-item__pricing') as HTMLElement;
        const children = Array.from(pricing.children);
        expect(children).toHaveLength(2);
        expect(children[0]).toHaveClass('cart-item__subtotal');
        expect(children[1]).toHaveClass('cart-item__original');
    });

    it('polls while items exist, refetches when item IDs change, and aborts on unmount', async () => {
        const intervalCallbacks: Array<() => void> = [];
        const clearIntervalSpy = vi.spyOn(window, 'clearInterval');
        vi.spyOn(window, 'setInterval').mockImplementation((handler, timeout) => {
            if (timeout === 60_000) intervalCallbacks.push(handler as () => void);
            return 1 as unknown as number;
        });

        seedCart();
        axiosMock.get.mockResolvedValue({ data: { menus: [menu()] } });

        const { unmount } = render(<CustomerCartPanel maxItemQuantity={10} />);

        await waitFor(() => {
            expect(axiosMock.get).toHaveBeenCalledTimes(1);
        });
        expect(intervalCallbacks).toHaveLength(1);

        axiosMock.get.mockClear();
        await act(async () => {
            intervalCallbacks[0]();
        });

        await waitFor(() => {
            expect(axiosMock.get).toHaveBeenCalledTimes(1);
        });
        expect(axiosMock.get).toHaveBeenCalledWith(
            '/route/customer.menu.snapshot',
            expect.objectContaining({
                params: { ids: '1' },
            }),
        );

        axiosMock.get.mockClear();
        await act(async () => {
            useCartStore.setState({
                items: [
                    ...useCartStore.getState().items,
                    {
                        menuId: 2,
                        name: 'Teh Melati',
                        price: 8000,
                        discountedPrice: null,
                        quantity: 1,
                        image: null,
                        availableServings: 4,
                        isAvailable: true,
                    },
                ],
            });
        });

        await waitFor(() => {
            expect(axiosMock.get).toHaveBeenCalledWith(
                '/route/customer.menu.snapshot',
                expect.objectContaining({
                    params: { ids: '1,2' },
                }),
            );
        });

        const lastCall = axiosMock.get.mock.calls[axiosMock.get.mock.calls.length - 1];
        const signal = lastCall?.[1]?.signal as AbortSignal | undefined;
        expect(signal?.aborted).toBe(false);

        unmount();

        expect(signal?.aborted).toBe(true);
        expect(clearIntervalSpy).toHaveBeenCalled();

        axiosMock.get.mockClear();
        const staleCallback = intervalCallbacks[0];
        staleCallback?.();
        await Promise.resolve();
        expect(axiosMock.get).not.toHaveBeenCalled();
    });

    it('redirects checkout to entry without posting when the customer phone is invalid', async () => {
        seedCart();
        window.sessionStorage.setItem(
            'minepos_customer',
            JSON.stringify({
                name: 'Budi',
                phone: '123',
                hasDiscountAccess: true,
                tableCode: 'T01',
            }),
        );
        axiosMock.get.mockResolvedValue({ data: { menus: [menu()] } });

        render(<CustomerCartPanel maxItemQuantity={10} />);

        await waitFor(() => {
            expect(axiosMock.get).toHaveBeenCalled();
        });

        fireEvent.click(screen.getByRole('button', { name: /Lanjut Pembayaran/ }));

        expect(routerMock.visit).toHaveBeenCalledWith('/route/customer.entry/T01');
        expect(routeMock).toHaveBeenCalledWith('customer.entry', { meja: 'T01' });
        expect(axiosMock.post).not.toHaveBeenCalled();
    });

    it('redirects checkout to entry without posting when no cached customer exists', async () => {
        seedCart();
        axiosMock.get.mockResolvedValue({ data: { menus: [menu()] } });

        render(<CustomerCartPanel maxItemQuantity={10} />);

        await waitFor(() => {
            expect(axiosMock.get).toHaveBeenCalled();
        });

        fireEvent.click(screen.getByRole('button', { name: /Lanjut Pembayaran/ }));

        expect(routerMock.visit).toHaveBeenCalledWith('/route/customer.entry/T01');
        expect(axiosMock.post).not.toHaveBeenCalled();
    });

    it('validates the customer prop over cached identity and redirects to entry for an invalid phone', async () => {
        seedCart();
        window.sessionStorage.setItem(
            'minepos_customer',
            JSON.stringify({
                name: 'Budi',
                phone: '081200000000',
                hasDiscountAccess: true,
                tableCode: 'T01',
            }),
        );
        axiosMock.get.mockResolvedValue({ data: { menus: [menu()] } });

        render(
            <CustomerCartPanel
                maxItemQuantity={10}
                customer={{
                    name: 'Sari',
                    phone: '',
                    hasDiscountAccess: false,
                    tableCode: 'T02',
                }}
            />,
        );

        await waitFor(() => {
            expect(axiosMock.get).toHaveBeenCalled();
        });

        fireEvent.click(screen.getByRole('button', { name: /Lanjut Pembayaran/ }));

        expect(routerMock.visit).toHaveBeenCalledWith('/route/customer.entry/T02');
        expect(axiosMock.post).not.toHaveBeenCalled();
    });

    it('uses the customer prop for discount, table, and checkout payload', async () => {
        seedCart();
        window.sessionStorage.setItem(
            'minepos_customer',
            JSON.stringify({
                name: 'Cache Lama',
                phone: '089999999999',
                hasDiscountAccess: false,
                tableCode: 'T09',
            }),
        );
        axiosMock.get.mockResolvedValue({ data: { menus: [menu({ discounted_price: 15000 })] } });
        axiosMock.post.mockResolvedValueOnce({
            data: { id: 1, public_id: 'PUB-1', order_id: 'PUB-1', order_code: 'ORD-1', total_amount: 15000 },
        });

        render(
            <CustomerCartPanel
                maxItemQuantity={10}
                customer={{
                    name: 'Sari',
                    phone: '081211112222',
                    hasDiscountAccess: true,
                    tableCode: 'T01',
                }}
            />,
        );

        await waitFor(() => {
            expect(axiosMock.get).toHaveBeenCalled();
        });

        fireEvent.click(screen.getByRole('button', { name: /Lanjut Pembayaran/ }));

        await waitFor(() => {
            expect(routerMock.visit).toHaveBeenCalledWith('/route/customer.payment.choose');
        });
        expect(axiosMock.post).toHaveBeenCalledWith('/route/customer.order.store', {
            customer_name: 'Sari',
            customer_phone: '081211112222',
            table_code: 'T01',
            has_discount_access: true,
            items: [{ menu_id: 1, quantity: 1 }],
        });
    });

    it('falls back to cached customer identity when no customer prop is passed', async () => {
        seedCart();
        window.sessionStorage.setItem(
            'minepos_customer',
            JSON.stringify({
                name: 'Budi',
                phone: '081200000000',
                hasDiscountAccess: true,
                tableCode: 'T01',
            }),
        );
        axiosMock.get.mockResolvedValue({ data: { menus: [menu({ discounted_price: 15000 })] } });
        axiosMock.post.mockResolvedValueOnce({
            data: { id: 1, public_id: 'PUB-2', order_id: 'PUB-2', order_code: 'ORD-2', total_amount: 15000 },
        });

        render(<CustomerCartPanel maxItemQuantity={10} />);

        await waitFor(() => {
            expect(axiosMock.get).toHaveBeenCalled();
        });

        fireEvent.click(screen.getByRole('button', { name: /Lanjut Pembayaran/ }));

        await waitFor(() => {
            expect(routerMock.visit).toHaveBeenCalledWith('/route/customer.payment.choose');
        });
        expect(axiosMock.post).toHaveBeenCalledWith('/route/customer.order.store', {
            customer_name: 'Budi',
            customer_phone: '081200000000',
            table_code: 'T01',
            has_discount_access: true,
            items: [{ menu_id: 1, quantity: 1 }],
        });
    });
});
