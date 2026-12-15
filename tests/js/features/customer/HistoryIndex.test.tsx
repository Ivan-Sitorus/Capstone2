import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, within } from '@testing-library/react';

const poll = vi.hoisted(() => ({
    start: vi.fn(),
    stop: vi.fn(),
}));

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    return {
        Head: ({ children }: { children?: import('react').ReactNode }) =>
            React.createElement(React.Fragment, null, children),
        usePage: () => ({ url: '/' }),
        usePoll: () => poll,
        Link: ({ href, children, ...rest }: { href: string; children?: import('react').ReactNode }) =>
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

import CustomerHistory from '@/features/customer/pages/History/Index';
import { CUSTOMER_SESSION_KEY } from '@/features/customer/lib/customerSession';
import { rememberPendingOrder } from '@/features/customer/lib/pendingOrder';
import useCartStore from '@/features/customer/store/cartStore';
import type { CustomerHistoryRow } from '@/types/pages';

function order(overrides: Partial<CustomerHistoryRow> = {}): CustomerHistoryRow {
    return {
        id: 1,
        public_id: '01JORDER000000000000000001',
        order_code: 'ORD-1',
        status: 'completed',
        total_amount: 36000,
        created_at: new Date().toISOString(),
        payment_method: 'cash',
        customer_name: 'Budi',
        itemsSummary: '2x Kopi Susu',
        items: [
            { name: 'Kopi Susu', quantity: 2, subtotal: 36000 },
            { name: 'Teh', quantity: 1, subtotal: 9000 },
        ],
        ...overrides,
    };
}

const emptyPaginator = { data: [], current_page: 1, last_page: 1, total: 0 };

describe('Customer History page', () => {
    beforeEach(() => {
        window.sessionStorage.clear();
        useCartStore.setState({ items: [], tableCode: null, hydrated: false });
        poll.start.mockClear();
        poll.stop.mockClear();
    });

    afterEach(() => {
        window.sessionStorage.clear();
    });

    it('renders the empty state with zero orders', () => {
        render(<CustomerHistory orders={emptyPaginator as never} />);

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

    it('renders orders grouped by today/yesterday and filters them by status', () => {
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

        render(<CustomerHistory orders={paginator as never} />);

        expect(screen.getByText('HARI INI')).toBeInTheDocument();
        expect(screen.getByText('KEMARIN')).toBeInTheDocument();
        expect(screen.getByText('ORD-TODAY')).toBeInTheDocument();
        expect(screen.getByText('ORD-YESTERDAY')).toBeInTheDocument();
        expect(document.querySelector('.ds-badge')).toHaveTextContent('Selesai');
        expect(screen.getAllByText('Pending').some((element) => element.classList.contains('ds-badge'))).toBe(true);
        expect(screen.getByRole('navigation', { name: 'Pagination' })).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Pending' }));

        expect(screen.getByRole('button', { name: 'Pending' })).toHaveAttribute('aria-pressed', 'true');
        expect(screen.getByRole('button', { name: 'Semua' })).toHaveAttribute('aria-pressed', 'false');
        expect(screen.getByText('ORD-YESTERDAY')).toBeInTheDocument();
        expect(screen.queryByText('ORD-TODAY')).not.toBeInTheDocument();
    });

    it('shows submitted orders as Menunggu Kasir under the Pending tab', () => {
        const paginator = {
            data: [
                order({ id: 1, order_code: 'ORD-SUBMITTED', status: 'submitted' }),
                order({ id: 2, order_code: 'ORD-PENDING', status: 'pending' }),
                order({ id: 3, order_code: 'ORD-DONE', status: 'completed' }),
            ],
            current_page: 1,
            last_page: 1,
            total: 3,
        };

        render(<CustomerHistory orders={paginator as never} />);

        expect(screen.getByText('ORD-SUBMITTED')).toBeInTheDocument();
        expect(screen.getAllByText('Menunggu Kasir').some((element) => element.classList.contains('ds-badge'))).toBe(
            true,
        );

        fireEvent.click(screen.getByRole('button', { name: 'Pending' }));

        expect(screen.getByText('ORD-SUBMITTED')).toBeInTheDocument();
        expect(screen.getByText('ORD-PENDING')).toBeInTheDocument();
        expect(screen.queryByText('ORD-DONE')).not.toBeInTheDocument();
    });

    it('opens a receipt modal with order, customer, payment, and item details', () => {
        window.sessionStorage.setItem(CUSTOMER_SESSION_KEY, JSON.stringify({ name: 'Sesi Budi' }));

        render(
            <CustomerHistory
                orders={
                    {
                        data: [order({ customer_name: null })],
                        current_page: 1,
                        last_page: 1,
                        total: 1,
                    } as never
                }
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'Detail' }));

        const dialog = screen.getByRole('dialog', { name: 'Struk Pesanan' });
        expect(dialog).toHaveAttribute('aria-modal', 'true');

        expect(within(dialog).getByText('No. Pesanan')).toBeInTheDocument();
        expect(within(dialog).getByText('ORD-1')).toBeInTheDocument();
        expect(within(dialog).getByText('Sesi Budi')).toBeInTheDocument();
        expect(within(dialog).getByText('Tunai')).toBeInTheDocument();
        expect(within(dialog).getByText('Kopi Susu')).toBeInTheDocument();
        expect(dialog.querySelector('.receipt-item__subtotal')).toHaveTextContent('Rp36.000');

        fireEvent.click(
            within(dialog.querySelector('.ds-modal__footer') as HTMLElement).getByRole('button', { name: 'Tutup' }),
        );

        expect(screen.queryByRole('dialog', { name: 'Struk Pesanan' })).not.toBeInTheDocument();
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
            />,
        );

        expect(screen.getByText('3x Roti Bakar')).toBeInTheDocument();
        expect(document.querySelector('.ds-badge')).toHaveTextContent('Selesai');
    });

    it('starts polling while an order is still open and stops when all are completed', () => {
        const { rerender } = render(
            <CustomerHistory
                orders={{ data: [order({ status: 'processing' })], current_page: 1, last_page: 1, total: 1 } as never}
            />,
        );

        expect(poll.start).toHaveBeenCalled();
        expect(poll.stop).not.toHaveBeenCalled();

        rerender(
            <CustomerHistory
                orders={{ data: [order({ status: 'completed' })], current_page: 1, last_page: 1, total: 1 } as never}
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
            />,
        );

        expect(useCartStore.getState().items).toEqual([]);
    });

    it('treats a missing paginator as an empty history', () => {
        render(<CustomerHistory orders={null} />);

        expect(screen.getByText('Total Pesanan: 0')).toBeInTheDocument();
        expect(screen.getByText('Belum ada pesanan')).toBeInTheDocument();
    });
});
