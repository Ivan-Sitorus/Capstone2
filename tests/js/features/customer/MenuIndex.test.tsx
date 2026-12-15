import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, within } from '@testing-library/react';

const page = vi.hoisted(() => ({
    props: {
        limits: { customer_max_item_quantity: 2 },
        cafe: { name: 'MinePOS', logo_url: null },
        flash: { success: null, error: null },
    },
}));

const inertia = vi.hoisted(() => ({
    visit: vi.fn(),
}));

const mobile = vi.hoisted(() => ({ value: false }));

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');
    type Props = { children?: import('react').ReactNode };

    return {
        Head: ({ children }: Props) => React.createElement(React.Fragment, null, children),
        router: inertia,
        usePage: () => page,
        usePoll: vi.fn(),
        Link: ({ href, children, ...rest }: Props & { href: string }) =>
            React.createElement('a', { href, ...rest }, children),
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

const routeMock = vi.hoisted(() =>
    vi.fn((name: string, params?: Record<string, unknown>) => {
        const meja = params?.meja;
        return meja == null ? `/route/${name}` : `/route/${name}/${String(meja)}`;
    }),
);

import CustomerMenu from '@/features/customer/pages/Menu/Index';
import useCartStore from '@/features/customer/store/cartStore';
import { CUSTOMER_SESSION_KEY } from '@/features/customer/lib/customerSession';
import type { Category, Menu } from '@/types/models';

const table = { short_code: 'T01', table_number: '5' };

function menu(overrides: Partial<Menu> = {}): Menu {
    return {
        id: 1,
        category_id: 1,
        name: 'Kopi Susu',
        price: 18000,
        discounted_price: null,
        status: 'active',
        available_servings: 5,
        is_available: true,
        image: '/images/kopi-susu.webp',
        ...overrides,
    };
}

const categories: Category[] = [
    {
        id: 1,
        name: 'Kopi',
        menus: [
            menu({ discounted_price: 15000 }),
            menu({ id: 2, name: 'Espresso', price: 12000, available_servings: 0, is_available: false }),
        ],
    },
    {
        id: 2,
        name: 'Teh',
        menus: [menu({ id: 3, name: 'Teh Melati', price: 8000, available_servings: null, image: null })],
    },
];

function rememberCustomer(overrides: Record<string, unknown> = {}) {
    window.sessionStorage.setItem(
        CUSTOMER_SESSION_KEY,
        JSON.stringify({
            name: 'Budi',
            phone: '081200000000',
            hasDiscountAccess: true,
            tableCode: 'T01',
            tableNumber: '5',
            ...overrides,
        }),
    );
}

function renderMenu() {
    return render(<CustomerMenu categories={categories} table={table} />);
}

function cardFor(name: string): HTMLElement {
    const heading = screen.getByRole('heading', { name });
    return heading.closest('article') as HTMLElement;
}

describe('CustomerMenu', () => {
    beforeEach(() => {
        window.sessionStorage.clear();
        inertia.visit.mockClear();
        routeMock.mockClear();
        mobile.value = false;
        useCartStore.setState({ items: [], tableCode: null, hydrated: false });
        vi.stubGlobal('route', routeMock);
        rememberCustomer();
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        window.sessionStorage.clear();
    });

    it('renders the customer identity, category chips, menu cards, and discount pricing', () => {
        renderMenu();

        expect(screen.getByTestId('customer-layout')).toBeInTheDocument();
        expect(screen.getByText('Selamat datang,')).toBeInTheDocument();
        expect(screen.getByRole('heading', { name: /Budi/ })).toHaveTextContent('Budi');
        expect(document.querySelector('.menu-hero__table')).toHaveTextContent('Meja 5');

        expect(screen.getByRole('button', { name: 'Semua' })).toHaveAttribute('aria-pressed', 'true');
        expect(screen.getByRole('button', { name: 'Kopi' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Teh' })).toBeInTheDocument();
        expect(screen.getByText('3 Menu')).toBeInTheDocument();

        const kopiCard = cardFor('Kopi Susu');
        expect(within(kopiCard).getByText('Rp18.000')).toHaveClass('ds-money');
        expect(within(kopiCard).getByText('Rp15.000')).toBeInTheDocument();
        expect(within(kopiCard).getByRole('img', { name: 'Kopi Susu' })).toHaveAttribute(
            'src',
            '/images/kopi-susu.webp',
        );

        const espressoCard = cardFor('Espresso');
        expect(within(espressoCard).getByRole('button', { name: 'Habis' })).toBeDisabled();
        expect(espressoCard.querySelector('.menu-card__stock')).toBeNull();
        expect(within(espressoCard).getAllByText('Habis')).toHaveLength(1);
    });

    it('filters by category and search, showing the empty state when nothing matches', () => {
        renderMenu();

        fireEvent.click(screen.getByRole('button', { name: 'Teh' }));
        expect(screen.queryByRole('heading', { name: 'Kopi Susu' })).not.toBeInTheDocument();
        expect(screen.getByRole('heading', { name: 'Teh Melati' })).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Semua' }));
        fireEvent.change(screen.getByLabelText('Cari menu'), { target: { value: 'teh' } });
        expect(screen.getByRole('heading', { name: 'Teh Melati' })).toBeInTheDocument();
        expect(screen.queryByRole('heading', { name: 'Kopi Susu' })).not.toBeInTheDocument();

        fireEvent.change(screen.getByLabelText('Cari menu'), { target: { value: 'tidak-ada' } });
        expect(screen.getByText('Tidak ada menu ditemukan')).toBeInTheDocument();
        expect(screen.queryByText('3 Menu')).not.toBeInTheDocument();
    });

    it('adds a menu to the cart, updates quantity, and removes it when decremented from one', () => {
        renderMenu();

        const kopiCard = cardFor('Kopi Susu');
        fireEvent.click(within(kopiCard).getByRole('button', { name: '+ Tambah' }));

        expect(screen.getByRole('group', { name: 'Kopi Susu: 1' })).toBeInTheDocument();
        expect(screen.getByText('Item Tersimpan: 1')).toBeInTheDocument();

        fireEvent.click(within(kopiCard).getByRole('button', { name: 'Tambah Kopi Susu' }));
        expect(screen.getByRole('group', { name: 'Kopi Susu: 2' })).toBeInTheDocument();

        fireEvent.click(within(kopiCard).getByRole('button', { name: 'Kurangi Kopi Susu' }));
        expect(screen.getByRole('group', { name: 'Kopi Susu: 1' })).toBeInTheDocument();

        fireEvent.click(within(kopiCard).getByRole('button', { name: 'Kurangi Kopi Susu' }));
        expect(screen.queryByRole('group', { name: /Kopi Susu/ })).not.toBeInTheDocument();
        expect(within(cardFor('Kopi Susu')).getByRole('button', { name: '+ Tambah' })).toBeInTheDocument();
    });

    it('shows the mobile cart bar and navigates to the cart', () => {
        mobile.value = true;
        renderMenu();

        fireEvent.click(within(cardFor('Kopi Susu')).getByRole('button', { name: '+ Tambah' }));

        expect(screen.getByText('1 item di keranjang')).toBeInTheDocument();
        expect(document.querySelector('.cart-bar__total')).toHaveTextContent('Rp18.000');

        fireEvent.click(screen.getByRole('button', { name: 'Lihat keranjang' }));

        expect(routeMock).toHaveBeenCalledWith('customer.cart');
        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.cart');
    });

    it('paginates the catalog in chunks of 30 with a load-more control', () => {
        const many = Array.from({ length: 35 }, (_, index) =>
            menu({ id: 100 + index, category_id: 1, name: `Menu ${index + 1}`, image: null }),
        );
        render(<CustomerMenu categories={[{ id: 1, name: 'Banyak', menus: many }]} table={table} />);

        expect(screen.getByText('Menampilkan 30 dari 35 menu')).toBeInTheDocument();
        expect(screen.getByRole('heading', { name: 'Menu 1' })).toBeInTheDocument();
        expect(screen.queryByRole('heading', { name: 'Menu 31' })).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Muat lebih banyak' }));

        expect(screen.getByText('Semua 35 menu ditampilkan')).toBeInTheDocument();
        expect(screen.getByRole('heading', { name: 'Menu 35' })).toBeInTheDocument();
    });

    it('re-measures overflowing chips and toggles the expanded state', async () => {
        const originalOffsetWidth = Object.getOwnPropertyDescriptor(HTMLElement.prototype, 'offsetWidth');
        const originalClientWidth = Object.getOwnPropertyDescriptor(HTMLElement.prototype, 'clientWidth');
        Object.defineProperty(HTMLElement.prototype, 'offsetWidth', { configurable: true, get: () => 200 });
        Object.defineProperty(HTMLElement.prototype, 'clientWidth', { configurable: true, get: () => 100 });

        try {
            renderMenu();

            const toggle = await screen.findByRole('button', { name: 'Tampilkan semua kategori' });
            expect(toggle).toHaveAttribute('aria-expanded', 'false');

            fireEvent.click(toggle);
            expect(screen.getByRole('button', { name: 'Ringkas kategori menu' })).toHaveAttribute(
                'aria-expanded',
                'true',
            );

            fireEvent.click(screen.getByRole('button', { name: 'Ringkas kategori menu' }));
            expect(screen.getByRole('button', { name: 'Tampilkan semua kategori' })).toHaveAttribute(
                'aria-expanded',
                'false',
            );
        } finally {
            if (originalOffsetWidth) Object.defineProperty(HTMLElement.prototype, 'offsetWidth', originalOffsetWidth);
            if (originalClientWidth) Object.defineProperty(HTMLElement.prototype, 'clientWidth', originalClientWidth);
        }
    });

    it('redirects to entry when the customer session is missing', () => {
        window.sessionStorage.clear();

        const { container } = renderMenu();

        expect(container).toBeEmptyDOMElement();
        expect(routeMock).toHaveBeenCalledWith('customer.entry', { meja: 'T01' });
        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.entry/T01');
    });

    it('clears a session without a name and redirects to entry', () => {
        rememberCustomer({ name: '' });

        renderMenu();

        expect(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY)).toBeNull();
        expect(routeMock).toHaveBeenCalledWith('customer.entry', { meja: 'T01' });
        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.entry/T01');
    });

    it('redirects to the matching table when the stored session belongs to another table', () => {
        rememberCustomer({ tableCode: 'T02' });
        useCartStore.setState({
            items: [
                {
                    menuId: 1,
                    name: 'Kopi Susu',
                    price: 18000,
                    discountedPrice: null,
                    quantity: 1,
                    image: null,
                    availableServings: 5,
                    isAvailable: true,
                },
            ],
            tableCode: 'T02',
            hydrated: true,
        });

        renderMenu();

        expect(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY)).toBeNull();
        expect(useCartStore.getState().items).toEqual([]);
        expect(routeMock).toHaveBeenCalledWith('customer.entry', { meja: 'T01' });
        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.entry/T01');
    });

    it('recovers from corrupt session storage by clearing the cart and redirecting', () => {
        window.sessionStorage.setItem(CUSTOMER_SESSION_KEY, 'bukan json');

        renderMenu();

        expect(routeMock).toHaveBeenCalledWith('customer.entry');
        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.entry');
    });

    it('renders without a scanned table using the stored table number', () => {
        render(<CustomerMenu categories={categories} table={null} />);

        expect(screen.getByRole('heading', { name: /Budi/ })).toHaveTextContent('Meja 5');
    });

});
