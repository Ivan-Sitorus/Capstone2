import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';

const poll = vi.hoisted(() => ({
    start: vi.fn(),
    stop: vi.fn(),
}));

const routerMock = vi.hoisted(() => ({
    get: vi.fn(),
    reload: vi.fn(),
    visit: vi.fn(),
}));

const axiosMock = vi.hoisted(() => ({
    post: vi.fn(),
}));

const page = vi.hoisted(() => ({
    url: '/',
    props: undefined as
        | {
              customer?: {
                  name: string | null;
                  phone: string | null;
                  has_discount_access: boolean;
                  has_identity: boolean;
                  table_code: string | null;
                  table_number: string | number | null;
              } | null;
          }
        | undefined,
}));

vi.mock('axios', () => ({
    default: axiosMock,
}));

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    return {
        Head: ({ children }: { children?: import('react').ReactNode }) =>
            React.createElement(React.Fragment, null, children),
        usePage: () => page,
        usePoll: () => poll,
        router: routerMock,
        Link: ({
            href,
            children,
            preserveScroll: _preserveScroll,
            ...rest
        }: {
            href: string;
            children?: import('react').ReactNode;
            preserveScroll?: boolean;
            [key: string]: unknown;
        }) => React.createElement('a', { href, ...rest }, children),
    };
});

vi.mock('@/Layouts/CustomerLayout', async () => {
    const React = await import('react');

    return {
        default: ({ children }: { children?: import('react').ReactNode }) =>
            React.createElement('div', { 'data-testid': 'customer-layout' }, children),
    };
});

const routeMock = vi.hoisted(() =>
    vi.fn((name: string, params?: { meja?: string }) =>
        params?.meja ? `/route/${name}/${params.meja}` : `/route/${name}`,
    ),
);

import CustomerHistory from '@/features/customer/pages/History/Index';
import { CUSTOMER_SESSION_KEY } from '@/features/customer/lib/customerSession';
import { rememberPendingOrder } from '@/features/customer/lib/pendingOrder';
import useCartStore from '@/features/customer/store/cartStore';
import type { CustomerHistoryPageProps, CustomerHistoryRow } from '@/types/pages';

function order(overrides: Partial<CustomerHistoryRow> = {}): CustomerHistoryRow {
    return {
        id: 1,
        public_id: '01JORDER000000000000000001',
        order_code: 'ORD-1',
        status: 'completed',
        total_amount: 36000,
        created_at: new Date().toISOString(),
        payment_method: 'cash',
        receipt_url: '/pesanan/01JORDER000000000000000001',
        itemsSummary: '2x Kopi Susu',
        items: [
            { name: 'Kopi Susu', quantity: 2, subtotal: 36000 },
            { name: 'Teh', quantity: 1, subtotal: 9000 },
        ],
        ...overrides,
    };
}

const emptyPaginator = { data: [], current_page: 1, last_page: 1, total: 0 };

function allFilters(
    status: CustomerHistoryPageProps['filters']['status'] = 'all',
): CustomerHistoryPageProps['filters'] {
    return { status };
}

beforeEach(() => {
    window.sessionStorage.clear();
    useCartStore.setState({ items: [], tableCode: null, hydrated: false });
    poll.start.mockClear();
    poll.stop.mockClear();
    routerMock.get.mockClear();
    routerMock.reload.mockClear();
    routerMock.visit.mockClear();
    axiosMock.post.mockReset();
    axiosMock.post.mockResolvedValue({ data: { message: 'Identitas tersimpan.' } });
    page.props = undefined;
    routeMock.mockClear();
    vi.stubGlobal('route', routeMock);
});

afterEach(() => {
    vi.unstubAllGlobals();
    window.sessionStorage.clear();
});

describe('Customer History page', () => {
    it('renders the empty state with zero orders and controlled filters', () => {
        render(<CustomerHistory orders={emptyPaginator as never} filters={allFilters()} />);

        expect(screen.getByRole('heading', { name: 'Riwayat' })).toBeInTheDocument();
        expect(screen.getByText('Total Pesanan: 0')).toBeInTheDocument();
        expect(screen.getByText('Belum ada pesanan')).toBeInTheDocument();
        const filterGroup = screen.getByRole('group', { name: 'Filter status pesanan' });
        expect(filterGroup).toHaveClass('ds-filter-chips', 'ds-filter-chips--equal', 'history-tabs');
        const semua = screen.getByRole('button', { name: 'Semua' });
        expect(semua).toHaveAttribute('aria-pressed', 'true');
        expect(semua).toHaveClass('ds-filter-chips__item');
        expect(screen.queryByRole('navigation', { name: 'Pagination' })).not.toBeInTheDocument();
    });

    it('renders orders grouped by today/yesterday and preserves pagination', () => {
        const yesterday = new Date();
        yesterday.setDate(yesterday.getDate() - 1);

        const paginator = {
            data: [
                order({ id: 1, order_code: 'ORD-TODAY', status: 'completed' }),
                order({
                    id: 2,
                    order_code: 'ORD-YESTERDAY',
                    status: 'pending',
                    created_at: yesterday.toISOString(),
                    payment_method: 'qris',
                }),
            ],
            current_page: 1,
            last_page: 2,
            total: 12,
        };

        render(<CustomerHistory orders={paginator as never} filters={allFilters()} />);

        expect(screen.getByText('Total Pesanan: 12')).toBeInTheDocument();
        expect(screen.getByText('HARI INI')).toBeInTheDocument();
        expect(screen.getByText('KEMARIN')).toBeInTheDocument();
        expect(screen.getByText('ORD-TODAY')).toBeInTheDocument();
        expect(screen.getByText('ORD-YESTERDAY')).toBeInTheDocument();
        expect(document.querySelector('.ds-badge')).toHaveTextContent('Selesai');
        expect(screen.getAllByText('Pending').some((element) => element.classList.contains('ds-badge'))).toBe(true);

        const nav = screen.getByRole('navigation', { name: 'Pagination' });
        expect(nav).toBeInTheDocument();
        expect(screen.getByRole('link', { name: '2' })).toHaveAttribute('href', '/?page=2');
    });

    it('requests server-side status filtering instead of filtering rows locally', () => {
        const yesterday = new Date();
        yesterday.setDate(yesterday.getDate() - 1);

        const paginator = {
            data: [
                order({ id: 1, order_code: 'ORD-TODAY', status: 'completed' }),
                order({
                    id: 2,
                    order_code: 'ORD-YESTERDAY',
                    status: 'pending',
                    created_at: yesterday.toISOString(),
                    payment_method: 'qris',
                }),
            ],
            current_page: 1,
            last_page: 2,
            total: 2,
        };

        const { rerender } = render(<CustomerHistory orders={paginator as never} filters={allFilters()} />);

        fireEvent.click(screen.getByRole('button', { name: 'Pending' }));

        expect(routeMock).toHaveBeenCalledWith('customer.history');
        expect(routerMock.get).toHaveBeenCalledWith(
            '/route/customer.history',
            { status: 'pending' },
            { preserveState: true, preserveScroll: true, replace: true, only: ['orders', 'filters'] },
        );
        // Controlled by server props: no optimistic local filter or selection.
        expect(screen.getByRole('button', { name: 'Semua' })).toHaveAttribute('aria-pressed', 'true');
        expect(screen.getByRole('button', { name: 'Pending' })).toHaveAttribute('aria-pressed', 'false');
        expect(screen.getByText('ORD-TODAY')).toBeInTheDocument();
        expect(screen.getByText('ORD-YESTERDAY')).toBeInTheDocument();

        rerender(
            <CustomerHistory
                orders={
                    {
                        data: [
                            order({
                                id: 2,
                                order_code: 'ORD-YESTERDAY',
                                status: 'pending',
                                created_at: yesterday.toISOString(),
                            }),
                        ],
                        current_page: 1,
                        last_page: 1,
                        total: 1,
                    } as never
                }
                filters={allFilters('pending')}
            />,
        );

        expect(screen.getByRole('button', { name: 'Pending' })).toHaveAttribute('aria-pressed', 'true');
        expect(screen.getByRole('button', { name: 'Semua' })).toHaveAttribute('aria-pressed', 'false');
        expect(screen.getByText('ORD-YESTERDAY')).toBeInTheDocument();
        expect(screen.queryByText('ORD-TODAY')).not.toBeInTheDocument();
        expect(screen.getByText('Total Pesanan: 1')).toBeInTheDocument();
    });

    it('sends status undefined when the Semua filter is selected', () => {
        render(
            <CustomerHistory
                orders={{ data: [order({ status: 'processing' })], current_page: 1, last_page: 1, total: 1 } as never}
                filters={allFilters('processing')}
            />,
        );

        expect(screen.getByRole('button', { name: 'Diproses' })).toHaveAttribute('aria-pressed', 'true');

        fireEvent.click(screen.getByRole('button', { name: 'Semua' }));

        expect(routerMock.get).toHaveBeenCalledWith(
            '/route/customer.history',
            { status: undefined },
            { preserveState: true, preserveScroll: true, replace: true, only: ['orders', 'filters'] },
        );
    });

    it('renders submitted orders as Menunggu Kasir from server-filtered data', () => {
        const paginator = {
            data: [
                order({ id: 1, order_code: 'ORD-SUBMITTED', status: 'submitted' }),
                order({ id: 2, order_code: 'ORD-PENDING', status: 'pending' }),
            ],
            current_page: 1,
            last_page: 1,
            total: 2,
        };

        render(<CustomerHistory orders={paginator as never} filters={allFilters('pending')} />);

        expect(screen.getByText('ORD-SUBMITTED')).toBeInTheDocument();
        expect(screen.getByText('ORD-PENDING')).toBeInTheDocument();
        expect(screen.getAllByText('Menunggu Kasir').some((element) => element.classList.contains('ds-badge'))).toBe(
            true,
        );
    });

    it('links Detail to the canonical public receipt page without a modal', () => {
        render(
            <CustomerHistory
                orders={
                    {
                        data: [
                            order({
                                order_code: 'ORD-1',
                                receipt_url: '/pesanan/01JORDER000000000000000001',
                            }),
                        ],
                        current_page: 1,
                        last_page: 1,
                        total: 1,
                    } as never
                }
                filters={allFilters()}
            />,
        );

        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();

        const detail = screen.getByRole('link', { name: /Detail/ });
        expect(detail).toHaveTextContent('Detail');
        expect(detail).toHaveAttribute('href', '/pesanan/01JORDER000000000000000001');
        expect(detail).toHaveAttribute('aria-label', 'Detail struk pesanan ORD-1');
        expect(detail).toHaveClass('history-card__detail');
        expect(detail).not.toHaveAttribute('target');
    });

    it('falls back to the item summary when an order has no item rows', () => {
        render(
            <CustomerHistory
                orders={
                    {
                        data: [order({ items: [], itemsSummary: '3x Roti Bakar', payment_method: null })],
                        current_page: 1,
                        last_page: 1,
                        total: 1,
                    } as never
                }
                filters={allFilters()}
            />,
        );

        expect(screen.getByText('3x Roti Bakar')).toBeInTheDocument();
        expect(document.querySelector('.ds-badge')).toHaveTextContent('Selesai');
    });

    it('starts polling while an order is still open and stops when all are completed', () => {
        const { rerender } = render(
            <CustomerHistory
                orders={{ data: [order({ status: 'processing' })], current_page: 1, last_page: 1, total: 1 } as never}
                filters={allFilters()}
            />,
        );

        expect(poll.start).toHaveBeenCalled();
        expect(poll.stop).not.toHaveBeenCalled();

        rerender(
            <CustomerHistory
                orders={{ data: [order({ status: 'completed' })], current_page: 1, last_page: 1, total: 1 } as never}
                filters={allFilters()}
            />,
        );

        expect(poll.stop).toHaveBeenCalled();
    });

    it('reconciles a settled pending order by clearing the cart', () => {
        rememberPendingOrder({ public_id: '01JORDER000000000000000001', order_code: 'ORD-1' });
        useCartStore.setState({
            items: [
                {
                    menuId: 1,
                    name: 'Kopi Susu',
                    price: 18000,
                    discountedPrice: null,
                    quantity: 2,
                    image: null,
                    availableServings: 5,
                    isAvailable: true,
                },
            ],
            tableCode: 'T01',
            hydrated: true,
        });

        render(
            <CustomerHistory
                orders={{ data: [order({ status: 'processing' })], current_page: 1, last_page: 1, total: 1 } as never}
                filters={allFilters()}
            />,
        );

        expect(useCartStore.getState().items).toEqual([]);
    });

    it('treats a missing paginator as an empty history', () => {
        render(<CustomerHistory orders={null} filters={allFilters()} />);

        expect(screen.getByText('Total Pesanan: 0')).toBeInTheDocument();
        expect(screen.getByText('Belum ada pesanan')).toBeInTheDocument();
    });

    it('syncs a valid cached identity then reloads orders and customer props', async () => {
        page.props = { customer: null };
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

        render(<CustomerHistory orders={emptyPaginator as never} filters={allFilters()} />);

        await waitFor(() => {
            expect(axiosMock.post).toHaveBeenCalledWith(
                '/route/customer.identity.submit',
                {
                    customer_name: 'Budi',
                    phone: '081200000000',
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

        await waitFor(() => {
            expect(routerMock.reload).toHaveBeenCalledWith({ only: ['orders', 'filters', 'customer'] });
        });
        expect(routerMock.reload).toHaveBeenCalledTimes(1);
        expect(axiosMock.post).toHaveBeenCalledTimes(1);
    });

    it('hydrates the cache from server identity without syncing', () => {
        page.props = {
            customer: {
                name: 'Sari',
                phone: '081211112222',
                has_discount_access: true,
                has_identity: true,
                table_code: 'T01',
                table_number: '5',
            },
        };
        window.sessionStorage.setItem(
            CUSTOMER_SESSION_KEY,
            JSON.stringify({ name: 'Lama', phone: '089999999999', tableCode: 'T01' }),
        );

        render(<CustomerHistory orders={emptyPaginator as never} filters={allFilters()} />);

        expect(axiosMock.post).not.toHaveBeenCalled();
        expect(routerMock.reload).not.toHaveBeenCalled();
        expect(routerMock.visit).not.toHaveBeenCalled();
        expect(JSON.parse(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY) ?? 'null')).toEqual({
            name: 'Sari',
            phone: '081211112222',
            hasDiscountAccess: true,
            tableCode: 'T01',
            tableNumber: '5',
        });
    });

    it('does not hydrate a server identity flagged true with an invalid phone and syncs a valid cache instead', async () => {
        page.props = {
            customer: {
                name: 'Sari',
                phone: '123',
                has_discount_access: true,
                has_identity: true,
                table_code: 'T01',
                table_number: 5,
            },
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

        render(<CustomerHistory orders={emptyPaginator as never} filters={allFilters()} />);

        await waitFor(() => {
            expect(axiosMock.post).toHaveBeenCalledWith(
                '/route/customer.identity.submit',
                {
                    customer_name: 'Budi',
                    phone: '081200000000',
                    meja: 'T01',
                    has_discount_access: true,
                },
                expect.objectContaining({ withCredentials: true, withXSRFToken: true }),
            );
        });
        await waitFor(() => {
            expect(routerMock.reload).toHaveBeenCalledWith({ only: ['orders', 'filters', 'customer'] });
        });
        expect(JSON.parse(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY) ?? 'null')).toEqual({
            name: 'Budi',
            phone: '081200000000',
            hasDiscountAccess: true,
            tableCode: 'T01',
            tableNumber: '5',
        });
        expect(routerMock.visit).not.toHaveBeenCalled();
    });

    it('clears cache and cart and redirects to entry when cached table differs from server table', async () => {
        page.props = {
            customer: {
                name: null,
                phone: null,
                has_discount_access: false,
                has_identity: false,
                table_code: 'T02',
                table_number: 7,
            },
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

        const { rerender } = render(<CustomerHistory orders={emptyPaginator as never} filters={allFilters()} />);

        await waitFor(() => {
            expect(routerMock.visit).toHaveBeenCalledWith('/route/customer.entry/T02', { replace: true });
        });
        expect(routeMock).toHaveBeenCalledWith('customer.entry', { meja: 'T02' });
        expect(axiosMock.post).not.toHaveBeenCalled();
        expect(routerMock.reload).not.toHaveBeenCalled();
        expect(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY)).toBeNull();
        expect(useCartStore.getState().items).toEqual([]);
        expect(useCartStore.getState().tableCode).toBeNull();

        rerender(<CustomerHistory orders={emptyPaginator as never} filters={allFilters()} />);
        await Promise.resolve();

        expect(routerMock.visit).toHaveBeenCalledTimes(1);
        expect(axiosMock.post).not.toHaveBeenCalled();
        expect(routerMock.reload).not.toHaveBeenCalled();
    });

    it('ignores cache with an invalid phone and does not sync or reload', async () => {
        page.props = { customer: null };
        window.sessionStorage.setItem(
            CUSTOMER_SESSION_KEY,
            JSON.stringify({ name: 'Budi', phone: '', tableCode: 'T01' }),
        );

        render(<CustomerHistory orders={emptyPaginator as never} filters={allFilters()} />);

        await Promise.resolve();
        expect(axiosMock.post).not.toHaveBeenCalled();
        expect(routerMock.reload).not.toHaveBeenCalled();
    });

    it('does not reload when cache-only identity sync fails', async () => {
        page.props = { customer: null };
        axiosMock.post.mockRejectedValueOnce(new Error('offline'));
        window.sessionStorage.setItem(
            CUSTOMER_SESSION_KEY,
            JSON.stringify({ name: 'Budi', phone: '081200000000', tableCode: 'T01' }),
        );

        render(<CustomerHistory orders={emptyPaginator as never} filters={allFilters()} />);

        await waitFor(() => {
            expect(axiosMock.post).toHaveBeenCalledTimes(1);
        });
        await Promise.resolve();
        expect(routerMock.reload).not.toHaveBeenCalled();
        expect(screen.getByText('Belum ada pesanan')).toBeInTheDocument();
    });

    it('does not reload again once a sync attempt has been made', async () => {
        page.props = { customer: null };
        window.sessionStorage.setItem(
            CUSTOMER_SESSION_KEY,
            JSON.stringify({ name: 'Budi', phone: '081200000000', tableCode: 'T01' }),
        );

        const { rerender } = render(<CustomerHistory orders={emptyPaginator as never} filters={allFilters()} />);

        await waitFor(() => {
            expect(routerMock.reload).toHaveBeenCalledTimes(1);
        });

        rerender(<CustomerHistory orders={emptyPaginator as never} filters={allFilters('pending')} />);
        await Promise.resolve();

        expect(axiosMock.post).toHaveBeenCalledTimes(1);
        expect(routerMock.reload).toHaveBeenCalledTimes(1);
    });
});
