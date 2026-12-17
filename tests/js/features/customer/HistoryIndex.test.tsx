import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';

const poll = vi.hoisted(() => ({
    start: vi.fn(),
    stop: vi.fn(),
}));

const routerMock = vi.hoisted(() => ({
    get: vi.fn(),
}));

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    return {
        Head: ({ children }: { children?: import('react').ReactNode }) =>
            React.createElement(React.Fragment, null, children),
        usePage: () => ({ url: '/' }),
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

const routeMock = vi.hoisted(() => vi.fn((name: string) => `/route/${name}`));

import CustomerHistory from '@/features/customer/pages/History/Index';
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
});
