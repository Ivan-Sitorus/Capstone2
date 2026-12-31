import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';

const page = vi.hoisted(() => ({
    props: {
        limits: { customer_max_item_quantity: 2 },
        cafe: { name: 'MinePOS', logo_url: null },
        flash: { success: null, error: null },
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

const inertia = vi.hoisted(() => ({
    visit: vi.fn(),
}));

const axiosMock = vi.hoisted(() => ({
    get: vi.fn(),
    post: vi.fn(),
}));

const mobile = vi.hoisted(() => ({ value: false }));

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');
    type Props = { children?: import('react').ReactNode };

    return {
        Head: ({ children }: Props) => React.createElement(React.Fragment, null, children),
        router: inertia,
        usePage: () => page,
        Link: ({ href, children, ...rest }: Props & { href: string }) =>
            React.createElement('a', { href, ...rest }, children),
    };
});

vi.mock('axios', () => ({
    default: axiosMock,
}));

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
import type { CustomerMenuDataResponse, CustomerMenuFilters, CustomerMenuPagination } from '@/types/api';
import type { Menu, MenuCategorySummary } from '@/types/models';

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
        availability_status: 'remaining',
        image: '/images/kopi-susu.webp',
        ...overrides,
    };
}

const baseMenus: Menu[] = [
    menu({ discounted_price: 15000 }),
    menu({
        id: 2,
        name: 'Espresso',
        price: 12000,
        available_servings: 0,
        is_available: false,
        availability_status: 'sold_out',
    }),
    menu({
        id: 3,
        category_id: 2,
        name: 'Teh Melati',
        price: 8000,
        available_servings: null,
        is_available: true,
        availability_status: 'unlimited',
        image: null,
    }),
];

const categories: MenuCategorySummary[] = [
    { id: 1, name: 'Kopi', menu_count: 2 },
    { id: 2, name: 'Teh', menu_count: 1 },
];

const defaultFilters: CustomerMenuFilters = { category: null, search: '' };

const defaultPagination: CustomerMenuPagination = {
    page: 1,
    per_page: 30,
    total: 3,
    has_more: false,
};

let snapshotCatalog: Menu[] = [...baseMenus];

function dataPayload(
    menus: Menu[],
    options: {
        filters?: Partial<CustomerMenuFilters>;
        pagination?: Partial<CustomerMenuPagination>;
    } = {},
): CustomerMenuDataResponse {
    return {
        menus,
        filters: { category: null, search: '', ...options.filters },
        pagination: {
            page: 1,
            per_page: 30,
            total: menus.length,
            has_more: false,
            ...options.pagination,
        },
    };
}

function snapshotIdsFromParams(value: unknown): number[] {
    return String(value ?? '')
        .split(',')
        .map((part) => Number(part))
        .filter((id) => Number.isInteger(id) && id > 0);
}

type DataResponder = (params: Record<string, unknown>) => CustomerMenuDataResponse | Promise<CustomerMenuDataResponse>;

type SnapshotResponder = (ids: number[]) => Menu[] | Promise<Menu[]>;

function mockApi(dataResponder?: DataResponder, snapshotResponder?: SnapshotResponder) {
    axiosMock.get.mockImplementation((url: string, config?: { params?: Record<string, unknown> }) => {
        if (url === '/route/customer.menu.snapshot') {
            const ids = snapshotIdsFromParams(config?.params?.ids);
            const menus = snapshotResponder
                ? snapshotResponder(ids)
                : snapshotCatalog.filter((item) => ids.includes(item.id));

            return Promise.resolve(menus).then((list) => ({ data: { menus: list } }));
        }

        if (url === '/route/customer.menu.data') {
            if (!dataResponder) return Promise.reject(new Error('Unexpected menu data request'));

            return Promise.resolve(dataResponder(config?.params ?? {})).then((payload) => ({ data: payload }));
        }

        return Promise.reject(new Error(`Unexpected GET ${url}`));
    });
}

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

function renderMenu(
    overrides: Partial<{
        categories: MenuCategorySummary[];
        menus: Menu[];
        filters: CustomerMenuFilters;
        pagination: CustomerMenuPagination;
        table: typeof table | null;
    }> = {},
) {
    return render(
        <CustomerMenu
            categories={overrides.categories ?? categories}
            menus={overrides.menus ?? baseMenus}
            filters={overrides.filters ?? defaultFilters}
            pagination={overrides.pagination ?? defaultPagination}
            table={overrides.table === undefined ? table : overrides.table}
        />,
    );
}

function cardFor(name: string): HTMLElement {
    const heading = screen.getByRole('heading', { name });
    return heading.closest('article') as HTMLElement;
}

function menuDataCallCount(): number {
    return (axiosMock.get.mock.calls as unknown[][]).filter((call) => call[0] === '/route/customer.menu.data').length;
}

const incompleteCategories: MenuCategorySummary[] = [
    { id: 1, name: 'Kopi', menu_count: 2 },
    { id: 2, name: 'Teh', menu_count: 2 },
];

describe('CustomerMenu', () => {
    beforeEach(() => {
        window.sessionStorage.clear();
        inertia.visit.mockClear();
        routeMock.mockClear();
        mobile.value = false;
        axiosMock.get.mockReset();
        axiosMock.post.mockReset();
        axiosMock.post.mockResolvedValue({ data: { message: 'Identitas tersimpan.' } });
        snapshotCatalog = [...baseMenus];
        mockApi();
        useCartStore.setState({ items: [], tableCode: null, hydrated: false });
        vi.stubGlobal('route', routeMock);
        rememberCustomer();
        page.props.customer = {
            name: 'Budi',
            phone: '081200000000',
            has_discount_access: true,
            has_identity: true,
            table_code: 'T01',
            table_number: '5',
        };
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

        const filterGroup = screen.getByRole('group', { name: 'Kategori menu' });
        expect(filterGroup).toHaveClass('ds-filter-chips', 'ds-filter-chips--scroll', 'chips');
        const semua = screen.getByRole('button', { name: 'Semua' });
        expect(semua).toHaveAttribute('aria-pressed', 'true');
        expect(semua).toHaveClass('ds-filter-chips__item');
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

    it('does not refetch the initial page on mount', async () => {
        renderMenu();

        await new Promise((resolve) => {
            window.setTimeout(resolve, 350);
        });

        expect(axiosMock.get).not.toHaveBeenCalled();
    });

    it('filters a complete scope locally with no menu data request', async () => {
        renderMenu();

        fireEvent.click(screen.getByRole('button', { name: 'Kopi' }));

        await waitFor(() => {
            expect(screen.queryByRole('heading', { name: 'Teh Melati' })).not.toBeInTheDocument();
        });
        expect(Array.from(document.querySelectorAll('.menu-card__name')).map((node) => node.textContent)).toEqual([
            'Espresso',
            'Kopi Susu',
        ]);
        expect(screen.getByText('2 Menu')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Teh' }));
        await waitFor(() => {
            expect(screen.queryByRole('heading', { name: 'Kopi Susu' })).not.toBeInTheDocument();
        });
        expect(screen.getByRole('heading', { name: 'Teh Melati' })).toBeInTheDocument();
        expect(screen.getByText('1 Menu')).toBeInTheDocument();

        fireEvent.change(screen.getByLabelText('Cari menu'), { target: { value: 'tidak-ada' } });
        await waitFor(
            () => {
                expect(screen.getByText('Tidak ada menu ditemukan')).toBeInTheDocument();
            },
            { timeout: 1500 },
        );
        expect(screen.queryByText('2 Menu')).not.toBeInTheDocument();
        expect(menuDataCallCount()).toBe(0);
        expect(axiosMock.get).not.toHaveBeenCalled();
    });

    it('applies a trimmed case-insensitive search on a complete scope without a request', async () => {
        renderMenu();

        fireEvent.change(screen.getByLabelText('Cari menu'), { target: { value: '  TEH  ' } });

        await waitFor(
            () => {
                expect(screen.getByRole('heading', { name: 'Teh Melati' })).toBeInTheDocument();
                expect(screen.queryByRole('heading', { name: 'Kopi Susu' })).not.toBeInTheDocument();
            },
            { timeout: 1500 },
        );
        expect(screen.getByText('1 Menu')).toBeInTheDocument();
        expect(menuDataCallCount()).toBe(0);
        expect(axiosMock.get).not.toHaveBeenCalled();
    });

    it('filters by category and debounced search through the server and shows the empty state', async () => {
        mockApi((params) => {
            if (Number(params.category) === 2) {
                return dataPayload([baseMenus[2]], {
                    filters: { category: 2, search: '' },
                    pagination: { total: 1 },
                });
            }
            if (params.search === 'teh') {
                return dataPayload([baseMenus[2]], {
                    filters: { category: null, search: 'teh' },
                    pagination: { total: 1 },
                });
            }
            if (params.search === 'tidak-ada') {
                return dataPayload([], {
                    filters: { category: null, search: 'tidak-ada' },
                    pagination: { total: 0 },
                });
            }
            return dataPayload(baseMenus, { pagination: { total: 3 } });
        });

        renderMenu({
            menus: [baseMenus[0], baseMenus[1]],
            categories: [
                { id: 1, name: 'Kopi', menu_count: 3 },
                { id: 2, name: 'Teh', menu_count: 2 },
            ],
            pagination: { page: 1, per_page: 2, total: 5, has_more: true },
        });

        fireEvent.click(screen.getByRole('button', { name: 'Teh' }));

        await waitFor(() => {
            expect(screen.queryByRole('heading', { name: 'Kopi Susu' })).not.toBeInTheDocument();
        });
        expect(screen.getByRole('heading', { name: 'Teh Melati' })).toBeInTheDocument();
        expect(screen.getByText('1 Menu')).toBeInTheDocument();
        expect(axiosMock.get).toHaveBeenCalledWith(
            '/route/customer.menu.data',
            expect.objectContaining({
                params: expect.objectContaining({ category: 2, page: 1 }),
            }),
        );

        fireEvent.click(screen.getByRole('button', { name: 'Semua' }));
        await waitFor(() => {
            expect(screen.getByRole('heading', { name: 'Kopi Susu' })).toBeInTheDocument();
        });

        fireEvent.change(screen.getByLabelText('Cari menu'), { target: { value: 'teh' } });

        await waitFor(
            () => {
                expect(axiosMock.get).toHaveBeenCalledWith(
                    '/route/customer.menu.data',
                    expect.objectContaining({
                        params: expect.objectContaining({ search: 'teh', page: 1 }),
                    }),
                );
            },
            { timeout: 1500 },
        );
        await waitFor(() => {
            expect(screen.getByRole('heading', { name: 'Teh Melati' })).toBeInTheDocument();
        });
        expect(screen.queryByRole('heading', { name: 'Kopi Susu' })).not.toBeInTheDocument();

        fireEvent.change(screen.getByLabelText('Cari menu'), { target: { value: 'tidak-ada' } });

        await waitFor(
            () => {
                expect(screen.getByText('Tidak ada menu ditemukan')).toBeInTheDocument();
            },
            { timeout: 1500 },
        );
        expect(screen.queryByText('3 Menu')).not.toBeInTheDocument();
        expect(document.querySelector('.menu-page__group-head')).not.toBeNull();
        expect(document.querySelector('.menu-group__label')).toHaveAttribute('aria-hidden', 'true');
        expect(document.querySelector('.menu-page__layout .cart-aside')).not.toBeNull();
    });

    it('reuses a cached result when revisiting an incomplete scope', async () => {
        mockApi((params) => {
            if (Number(params.category) === 2) {
                return dataPayload([baseMenus[2]], {
                    filters: { category: 2, search: '' },
                    pagination: { page: 1, per_page: 30, total: 2, has_more: true },
                });
            }
            return dataPayload(baseMenus, { pagination: { total: 3 } });
        });

        renderMenu({ categories: incompleteCategories });

        fireEvent.click(screen.getByRole('button', { name: 'Teh' }));
        await waitFor(() => {
            expect(screen.getByRole('heading', { name: 'Teh Melati' })).toBeInTheDocument();
        });
        expect(menuDataCallCount()).toBe(1);
        expect(screen.getByText('2 Menu')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Semua' }));
        await waitFor(() => {
            expect(screen.getByRole('heading', { name: 'Kopi Susu' })).toBeInTheDocument();
        });

        fireEvent.click(screen.getByRole('button', { name: 'Teh' }));
        await waitFor(() => {
            expect(screen.queryByRole('heading', { name: 'Kopi Susu' })).not.toBeInTheDocument();
        });
        expect(screen.getByRole('heading', { name: 'Teh Melati' })).toBeInTheDocument();
        expect(screen.getByText('2 Menu')).toBeInTheDocument();
        expect(menuDataCallCount()).toBe(1);
    });

    it('shows a loading state and disables category chips while a filter request is pending', async () => {
        let resolveData!: (value: CustomerMenuDataResponse) => void;
        const pending = new Promise<CustomerMenuDataResponse>((resolve) => {
            resolveData = resolve;
        });

        mockApi(() => pending);

        renderMenu({ categories: incompleteCategories });

        fireEvent.click(screen.getByRole('button', { name: 'Teh' }));

        await waitFor(() => {
            expect(screen.getByRole('button', { name: 'Teh' })).toBeDisabled();
        });
        expect(screen.getByRole('status')).toHaveTextContent('Memuat menu...');
        expect(screen.queryByText('Tidak ada menu ditemukan')).not.toBeInTheDocument();

        const groupHead = document.querySelector('.menu-page__group-head') as HTMLElement | null;
        expect(groupHead).not.toBeNull();
        const placeholder = groupHead?.querySelector('.menu-group__label') as HTMLElement;
        expect(placeholder).toHaveAttribute('aria-hidden', 'true');
        expect(placeholder.textContent).toBe('\u00A0');
        expect(document.querySelector('.menu-page__layout .cart-aside')).not.toBeNull();

        await act(async () => {
            resolveData(
                dataPayload([baseMenus[2]], {
                    filters: { category: 2, search: '' },
                    pagination: { total: 1 },
                }),
            );
        });

        await waitFor(() => {
            expect(screen.getByRole('heading', { name: 'Teh Melati' })).toBeInTheDocument();
        });
        expect(screen.getByRole('button', { name: 'Teh' })).not.toBeDisabled();
        expect(screen.getByText('1 Menu')).toBeInTheDocument();
        expect(document.querySelector('.menu-group__label')).not.toHaveAttribute('aria-hidden');
        expect(document.querySelector('.menu-page__layout .cart-aside')).not.toBeNull();
    });

    it('shows a retryable inline notice when menu data fails', async () => {
        let attempts = 0;

        mockApi(() => {
            attempts += 1;
            if (attempts === 1) return Promise.reject(new Error('network down'));
            return dataPayload([baseMenus[2]], {
                filters: { category: 2, search: '' },
                pagination: { total: 1 },
            });
        });

        renderMenu({ categories: incompleteCategories });

        fireEvent.click(screen.getByRole('button', { name: 'Teh' }));

        const alert = await screen.findByRole('alert');
        expect(alert).toHaveTextContent('Gagal memuat menu');
        expect(screen.queryByText('Tidak ada menu ditemukan')).not.toBeInTheDocument();
        expect(document.querySelector('.menu-page__group-head')).not.toBeNull();
        expect(document.querySelector('.menu-group__label')).toHaveAttribute('aria-hidden', 'true');
        expect(document.querySelector('.menu-page__layout .cart-aside')).not.toBeNull();

        fireEvent.click(within(alert).getByRole('button', { name: 'Coba lagi' }));

        await waitFor(() => {
            expect(screen.getByRole('heading', { name: 'Teh Melati' })).toBeInTheDocument();
        });
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
        expect(attempts).toBe(2);
    });

    it('ignores out-of-order responses from earlier filter requests', async () => {
        const requests: Array<{
            params: Record<string, unknown>;
            resolve: (value: { data: CustomerMenuDataResponse }) => void;
        }> = [];

        axiosMock.get.mockImplementation((url: string, config?: { params?: Record<string, unknown> }) => {
            if (url === '/route/customer.menu.snapshot') {
                return Promise.resolve({ data: { menus: [] } });
            }
            if (url === '/route/customer.menu.data') {
                return new Promise((resolve) => {
                    requests.push({ params: config?.params ?? {}, resolve });
                });
            }
            return Promise.reject(new Error(`Unexpected GET ${url}`));
        });

        renderMenu({ categories: incompleteCategories });

        fireEvent.click(screen.getByRole('button', { name: 'Teh' }));
        await waitFor(() => {
            expect(requests).toHaveLength(1);
        });

        fireEvent.change(screen.getByLabelText('Cari menu'), { target: { value: 'kopi' } });
        await waitFor(
            () => {
                expect(requests).toHaveLength(2);
            },
            { timeout: 1500 },
        );

        await act(async () => {
            requests[1].resolve({
                data: dataPayload([baseMenus[0]], {
                    filters: { category: 2, search: 'kopi' },
                    pagination: { total: 1 },
                }),
            });
        });

        await waitFor(() => {
            expect(screen.getByRole('heading', { name: 'Kopi Susu' })).toBeInTheDocument();
        });

        await act(async () => {
            requests[0].resolve({
                data: dataPayload([baseMenus[2]], {
                    filters: { category: 2, search: '' },
                    pagination: { total: 1 },
                }),
            });
            await Promise.resolve();
        });

        expect(screen.queryByRole('heading', { name: 'Teh Melati' })).not.toBeInTheDocument();
        expect(screen.getByRole('heading', { name: 'Kopi Susu' })).toBeInTheDocument();
    });

    it('adds a menu to the cart, updates quantity, and removes it when decremented from one', async () => {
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

    it('loads the next server page and appends deduped menus', async () => {
        const pageOne = Array.from({ length: 30 }, (_, index) =>
            menu({ id: 100 + index, category_id: 1, name: `Menu ${index + 1}`, image: null }),
        );
        const pageTwo = Array.from({ length: 5 }, (_, index) =>
            menu({ id: 130 + index, category_id: 1, name: `Menu ${index + 31}`, image: null }),
        );
        const paginationOne: CustomerMenuPagination = {
            page: 1,
            per_page: 30,
            total: 35,
            has_more: true,
        };

        mockApi((params) => {
            if (Number(params.page) === 2) {
                return dataPayload([pageOne[0], ...pageTwo], {
                    pagination: { page: 2, per_page: 30, total: 35, has_more: false },
                });
            }
            return dataPayload(pageOne, { pagination: paginationOne });
        });

        renderMenu({
            categories: [{ id: 1, name: 'Banyak', menu_count: 35 }],
            menus: pageOne,
            pagination: paginationOne,
        });

        expect(screen.getByText('Menampilkan 30 dari 35 menu')).toBeInTheDocument();
        expect(screen.getByRole('heading', { name: 'Menu 1' })).toBeInTheDocument();
        expect(screen.queryByRole('heading', { name: 'Menu 31' })).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Muat lebih banyak' }));

        await waitFor(() => {
            expect(screen.getByText('Semua 35 menu ditampilkan')).toBeInTheDocument();
        });

        expect(axiosMock.get).toHaveBeenCalledWith(
            '/route/customer.menu.data',
            expect.objectContaining({
                params: expect.objectContaining({ page: 2 }),
            }),
        );
        expect(screen.getByRole('heading', { name: 'Menu 35' })).toBeInTheDocument();
        expect(document.querySelectorAll('.menu-card')).toHaveLength(35);
        expect(menuDataCallCount()).toBe(1);

        fireEvent.click(screen.getByRole('button', { name: 'Banyak' }));
        await waitFor(() => {
            expect(screen.getByText('Menampilkan 30 dari 35 menu')).toBeInTheDocument();
        });
        expect(screen.getByText('35 Menu')).toBeInTheDocument();
        expect(document.querySelectorAll('.menu-card')).toHaveLength(30);
        expect(menuDataCallCount()).toBe(1);
    });

    it('keeps a load-more result in the filter cache for revisits while the scope is incomplete', async () => {
        const pageOne = Array.from({ length: 30 }, (_, index) =>
            menu({ id: 100 + index, category_id: 1, name: `Menu ${index + 1}`, image: null }),
        );
        const pageTwo = Array.from({ length: 5 }, (_, index) =>
            menu({ id: 130 + index, category_id: 1, name: `Menu ${index + 31}`, image: null }),
        );

        mockApi((params) => {
            if (Number(params.page) === 2) {
                return dataPayload([pageOne[0], ...pageTwo], {
                    filters: { category: null, search: 'menu' },
                    pagination: { page: 2, per_page: 30, total: 35, has_more: false },
                });
            }
            if (params.category !== undefined) {
                return dataPayload(pageOne, {
                    filters: { category: 1, search: 'menu' },
                    pagination: { page: 1, per_page: 30, total: 35, has_more: true },
                });
            }
            return dataPayload(pageOne, {
                filters: { category: null, search: 'menu' },
                pagination: { page: 1, per_page: 30, total: 35, has_more: true },
            });
        });

        renderMenu({
            menus: pageOne,
            filters: { category: null, search: 'menu' },
            pagination: { page: 1, per_page: 30, total: 35, has_more: true },
            categories: [{ id: 1, name: 'Banyak', menu_count: 40 }],
        });

        fireEvent.click(screen.getByRole('button', { name: 'Muat lebih banyak' }));
        await waitFor(() => {
            expect(screen.getByText('Semua 35 menu ditampilkan')).toBeInTheDocument();
        });
        expect(document.querySelectorAll('.menu-card')).toHaveLength(35);
        expect(menuDataCallCount()).toBe(1);

        fireEvent.click(screen.getByRole('button', { name: 'Banyak' }));
        await waitFor(() => {
            expect(screen.getByText('Menampilkan 30 dari 35 menu')).toBeInTheDocument();
        });
        expect(menuDataCallCount()).toBe(2);

        fireEvent.click(screen.getByRole('button', { name: 'Semua' }));
        await waitFor(() => {
            expect(screen.getByText('Semua 35 menu ditampilkan')).toBeInTheDocument();
        });
        expect(document.querySelectorAll('.menu-card')).toHaveLength(35);
        expect(menuDataCallCount()).toBe(2);
    });

    it('polls a bounded snapshot for loaded menu IDs and merges availability', async () => {
        const intervalCallbacks: Array<() => void> = [];
        vi.spyOn(window, 'setInterval').mockImplementation((handler, timeout) => {
            if (timeout === 60_000) intervalCallbacks.push(handler as () => void);
            return 1 as unknown as number;
        });

        mockApi(undefined, () => [
            menu({ id: 1, available_servings: 0, is_available: false, availability_status: 'sold_out' }),
            menu({
                id: 2,
                name: 'Espresso',
                price: 12000,
                available_servings: 2,
                is_available: true,
                availability_status: 'remaining',
            }),
        ]);

        renderMenu();

        await waitFor(() => {
            expect(intervalCallbacks.length).toBeGreaterThan(0);
        });
        expect(axiosMock.get).not.toHaveBeenCalled();

        intervalCallbacks[0]();

        await waitFor(() => {
            expect(within(cardFor('Kopi Susu')).getByRole('button', { name: 'Habis' })).toBeDisabled();
        });

        expect(within(cardFor('Espresso')).getByRole('button', { name: '+ Tambah' })).toBeInTheDocument();
        expect(within(cardFor('Teh Melati')).getByRole('button', { name: 'Habis' })).toBeDisabled();
        expect(axiosMock.get).toHaveBeenCalledWith(
            '/route/customer.menu.snapshot',
            expect.objectContaining({
                params: { ids: '1,2,3' },
            }),
        );
    });

    it('ignores a stale snapshot response that resolves after a filter switch', async () => {
        const intervalCallbacks: Array<() => void> = [];
        vi.spyOn(window, 'setInterval').mockImplementation((handler, timeout) => {
            if (timeout === 60_000) intervalCallbacks.push(handler as () => void);
            return 1 as unknown as number;
        });

        let resolveSnapshot!: (menus: Menu[]) => void;
        const delayedSnapshot = new Promise<Menu[]>((resolve) => {
            resolveSnapshot = resolve;
        });
        const staleTeh = menu({
            id: 3,
            category_id: 2,
            name: 'Teh Melati',
            price: 8000,
            available_servings: 0,
            is_available: false,
            availability_status: 'sold_out',
            image: null,
        });

        mockApi(
            (params) => {
                if (Number(params.category) === 2) {
                    return dataPayload([baseMenus[2]], {
                        filters: { category: 2, search: '' },
                        pagination: { total: 1 },
                    });
                }
                return dataPayload(baseMenus, { pagination: { total: 3 } });
            },
            () => delayedSnapshot,
        );

        renderMenu();

        await waitFor(() => {
            expect(intervalCallbacks.length).toBeGreaterThan(0);
        });

        act(() => {
            intervalCallbacks[0]();
        });

        await waitFor(() => {
            expect(axiosMock.get).toHaveBeenCalledWith(
                '/route/customer.menu.snapshot',
                expect.objectContaining({ params: { ids: '1,2,3' } }),
            );
        });

        fireEvent.click(screen.getByRole('button', { name: 'Teh' }));

        await waitFor(() => {
            expect(screen.getByRole('heading', { name: 'Teh Melati' })).toBeInTheDocument();
        });
        expect(within(cardFor('Teh Melati')).getByRole('button', { name: '+ Tambah' })).toBeInTheDocument();

        await act(async () => {
            resolveSnapshot([staleTeh]);
            await Promise.resolve();
        });

        expect(screen.getByRole('heading', { name: 'Teh Melati' })).toBeInTheDocument();
        expect(within(cardFor('Teh Melati')).getByRole('button', { name: '+ Tambah' })).toBeInTheDocument();
        expect(within(cardFor('Teh Melati')).queryByRole('button', { name: 'Habis' })).not.toBeInTheDocument();
    });

    it('updates the menu pool and cached results on snapshot refresh', async () => {
        const intervalCallbacks: Array<() => void> = [];
        vi.spyOn(window, 'setInterval').mockImplementation((handler, timeout) => {
            if (timeout === 60_000) intervalCallbacks.push(handler as () => void);
            return 1 as unknown as number;
        });

        mockApi(
            (params) => {
                if (Number(params.category) === 2) {
                    return dataPayload([baseMenus[2]], {
                        filters: { category: 2, search: '' },
                        pagination: { page: 1, per_page: 30, total: 2, has_more: true },
                    });
                }
                return dataPayload(baseMenus, { pagination: { total: 3 } });
            },
            () => [
                menu({
                    id: 3,
                    category_id: 2,
                    name: 'Teh Melati',
                    price: 9000,
                    available_servings: 0,
                    is_available: false,
                    availability_status: 'sold_out',
                    image: null,
                }),
            ],
        );

        renderMenu({ categories: incompleteCategories });

        fireEvent.click(screen.getByRole('button', { name: 'Teh' }));
        await waitFor(() => {
            expect(screen.getByRole('heading', { name: 'Teh Melati' })).toBeInTheDocument();
        });
        expect(within(cardFor('Teh Melati')).getByRole('button', { name: '+ Tambah' })).toBeInTheDocument();
        await waitFor(() => {
            expect(intervalCallbacks.length).toBeGreaterThan(0);
        });

        act(() => {
            intervalCallbacks[0]();
        });

        await waitFor(() => {
            expect(within(cardFor('Teh Melati')).getByRole('button', { name: 'Habis' })).toBeDisabled();
        });
        expect(within(cardFor('Teh Melati')).getByText('Rp9.000')).toBeInTheDocument();
        expect(axiosMock.get).toHaveBeenCalledWith(
            '/route/customer.menu.snapshot',
            expect.objectContaining({ params: { ids: '3' } }),
        );

        fireEvent.click(screen.getByRole('button', { name: 'Semua' }));
        await waitFor(() => {
            expect(screen.getByRole('heading', { name: 'Kopi Susu' })).toBeInTheDocument();
        });
        expect(within(cardFor('Teh Melati')).getByRole('button', { name: 'Habis' })).toBeDisabled();
        expect(within(cardFor('Teh Melati')).getByText('Rp9.000')).toBeInTheDocument();
        expect(menuDataCallCount()).toBe(1);

        fireEvent.click(screen.getByRole('button', { name: 'Teh' }));
        await waitFor(() => {
            expect(screen.getByRole('heading', { name: 'Teh Melati' })).toBeInTheDocument();
        });
        expect(within(cardFor('Teh Melati')).getByRole('button', { name: 'Habis' })).toBeDisabled();
        expect(within(cardFor('Teh Melati')).getByText('Rp9.000')).toBeInTheDocument();
        expect(menuDataCallCount()).toBe(1);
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
        page.props.customer = null;
        window.sessionStorage.clear();

        const { container } = renderMenu();

        expect(container).toBeEmptyDOMElement();
        expect(routeMock).toHaveBeenCalledWith('customer.entry', { meja: 'T01' });
        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.entry/T01');
        expect(axiosMock.post).not.toHaveBeenCalled();
    });

    it('clears a session without a name and redirects to entry', () => {
        page.props.customer = null;
        rememberCustomer({ name: '' });

        renderMenu();

        expect(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY)).toBeNull();
        expect(routeMock).toHaveBeenCalledWith('customer.entry', { meja: 'T01' });
        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.entry/T01');
        expect(axiosMock.post).not.toHaveBeenCalled();
    });

    it('redirects to the matching table when the stored session belongs to another table', () => {
        page.props.customer = null;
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
        expect(axiosMock.post).not.toHaveBeenCalled();
    });

    it('recovers from corrupt session storage by clearing the cart and redirecting', () => {
        page.props.customer = null;
        window.sessionStorage.setItem(CUSTOMER_SESSION_KEY, 'bukan json');

        renderMenu();

        expect(routeMock).toHaveBeenCalledWith('customer.entry', { meja: 'T01' });
        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.entry/T01');
    });

    it('renders without a scanned table using the stored table number', () => {
        renderMenu({ table: null });

        expect(screen.getByRole('heading', { name: /Budi/ })).toHaveTextContent('Meja 5');
    });

    it('shows the table number from the server table prop when the stored session lacks one', () => {
        rememberCustomer({ tableNumber: null });
        renderMenu({ table: { short_code: 'T01', table_number: '12' } });

        expect(document.querySelector('.menu-hero__table')).toHaveTextContent('Meja 12');
    });

    it('prefers the server table number over the stored session table number', () => {
        rememberCustomer({ tableNumber: '5' });
        renderMenu({ table: { short_code: 'T01', table_number: '12' } });

        expect(document.querySelector('.menu-hero__table')).toHaveTextContent('Meja 12');
    });

    it('hides the table segment when neither the table prop nor stored session has a number', () => {
        page.props.customer = {
            name: 'Budi',
            phone: '081200000000',
            has_discount_access: true,
            has_identity: true,
            table_code: 'T01',
            table_number: null,
        };
        rememberCustomer({ tableNumber: null });
        renderMenu({ table: null });

        expect(document.querySelector('.menu-hero__table')).toBeNull();
        expect(screen.getByRole('heading', { name: /Budi/ })).not.toHaveTextContent(/Meja/);
    });

    it('syncs a valid cached identity when the shared customer prop has no identity', async () => {
        page.props.customer = null;
        rememberCustomer({ name: 'Budi', phone: '081234567890', tableCode: 'T01', tableNumber: '5' });

        renderMenu();

        await waitFor(() => {
            expect(screen.getByRole('heading', { name: /Budi/ })).toBeInTheDocument();
        });

        expect(axiosMock.post).toHaveBeenCalledWith(
            '/route/customer.identity.submit',
            {
                customer_name: 'Budi',
                phone: '081234567890',
                meja: 'T01',
                has_discount_access: true,
            },
            expect.objectContaining({
                headers: expect.objectContaining({ Accept: 'application/json' }),
                withCredentials: true,
                withXSRFToken: true,
            }),
        );
    });

    it('uses canonical server identity without POST and overwrites stale cache', () => {
        rememberCustomer({ name: 'Lama', phone: '089999999999', hasDiscountAccess: false });
        page.props.customer = {
            name: 'Budi Baru',
            phone: '081211112222',
            has_discount_access: true,
            has_identity: true,
            table_code: 'T01',
            table_number: '5',
        };

        renderMenu();

        expect(screen.getByRole('heading', { name: /Budi Baru/ })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Semua' })).toBeInTheDocument();
        expect(axiosMock.post).not.toHaveBeenCalled();
        expect(JSON.parse(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY) ?? 'null')).toEqual({
            name: 'Budi Baru',
            phone: '081211112222',
            hasDiscountAccess: true,
            tableCode: 'T01',
            tableNumber: '5',
        });
    });

    it('clears cache and cart and redirects to entry when cache-only identity sync fails', async () => {
        page.props.customer = null;
        rememberCustomer();
        axiosMock.post.mockRejectedValueOnce(new Error('offline'));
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
            tableCode: 'T01',
            hydrated: true,
        });

        renderMenu();

        await waitFor(() => {
            expect(inertia.visit).toHaveBeenCalledWith('/route/customer.entry/T01');
        });
        expect(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY)).toBeNull();
        expect(useCartStore.getState().items).toEqual([]);
    });

    it('clears a cached session whose name is only whitespace and redirects to entry', () => {
        page.props.customer = null;
        rememberCustomer({ name: '   ' });

        renderMenu();

        expect(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY)).toBeNull();
        expect(routeMock).toHaveBeenCalledWith('customer.entry', { meja: 'T01' });
        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.entry/T01');
        expect(axiosMock.post).not.toHaveBeenCalled();
    });

    it('syncs a whitespace-padded cached identity with trimmed payload', async () => {
        page.props.customer = null;
        rememberCustomer({ name: '  Budi  ', phone: ' 081234567890 ', tableCode: ' T01 ', tableNumber: ' 5 ' });

        renderMenu();

        await waitFor(() => {
            expect(screen.getByRole('heading', { name: /Budi/ })).toBeInTheDocument();
        });

        expect(axiosMock.post).toHaveBeenCalledWith(
            '/route/customer.identity.submit',
            {
                customer_name: 'Budi',
                phone: '081234567890',
                meja: 'T01',
                has_discount_access: true,
            },
            expect.objectContaining({
                headers: expect.objectContaining({ Accept: 'application/json' }),
                withCredentials: true,
                withXSRFToken: true,
            }),
        );
        expect(JSON.parse(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY) ?? 'null')).toEqual({
            name: 'Budi',
            phone: '081234567890',
            hasDiscountAccess: true,
            tableCode: 'T01',
            tableNumber: '5',
        });
    });

    it('does not auto-sync a cached identity with an invalid phone', () => {
        page.props.customer = null;
        rememberCustomer({ phone: '' });

        renderMenu();

        expect(axiosMock.post).not.toHaveBeenCalled();
        expect(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY)).toBeNull();
        expect(routeMock).toHaveBeenCalledWith('customer.entry', { meja: 'T01' });
        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.entry/T01');
    });
});
