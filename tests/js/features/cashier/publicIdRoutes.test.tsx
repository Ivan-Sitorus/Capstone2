import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';

const PUBLIC_ID = '01JORDERPUBLICID000000000';

const inertia = vi.hoisted(() => ({
    visit: vi.fn(),
    get: vi.fn(),
    reload: vi.fn(),
}));

const poll = vi.hoisted(() => ({
    start: vi.fn(),
    stop: vi.fn(),
}));

const formState = vi.hoisted(() => {
    return {
        data: {} as Record<string, unknown>,
        setData: vi.fn(),
        setError: vi.fn(),
        clearErrors: vi.fn(),
        transform: vi.fn(),
        post: vi.fn(),
        processing: false,
        errors: {} as Record<string, string | undefined>,
    };
});

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    interface MockLinkProps {
        href: string;
        children?: ReactNode;
        [key: string]: unknown;
    }

    return {
        Link: ({ href, children, ...rest }: MockLinkProps) => React.createElement('a', { href, ...rest }, children),
        Head: () => null,
        router: inertia,
        usePage: () => ({ url: '/kasir/pesanan-aktif' }),
        usePoll: () => poll,
        useForm: (initial: Record<string, unknown>) => {
            formState.data = initial;
            return formState;
        },
    };
});

vi.mock('axios', () => ({
    default: {
        patch: vi.fn().mockResolvedValue({ data: {} }),
        post: vi.fn().mockResolvedValue({ data: {} }),
    },
}));

const routeMock = vi.hoisted(() =>
    vi.fn((name: string, params?: Record<string, unknown>) => {
        const order = params?.order;
        return order == null ? `/route/${name}` : `/route/${name}/${String(order)}`;
    }),
);

import axios from 'axios';
import ActiveOrders from '@/features/cashier/pages/ActiveOrders';
import OrderHistory from '@/features/cashier/pages/OrderHistory';
import OrderShow from '@/features/cashier/pages/Order/Show';
import PaymentModal from '@/features/cashier/pages/Receivables/PaymentModal';
import type { ActiveOrderRow, CashierOrderDetail, OrderHistoryRow } from '@/types/pages';
import type { Receivable } from '@/types/models';

const historyRow: OrderHistoryRow = {
    id: 42,
    public_id: PUBLIC_ID,
    order_code: 'ORD-42',
    created_at: '2026-12-07T10:00:00.000Z',
    total_amount: 25000,
    payment_method: 'cash',
    cashier_name: 'Kasir',
    customer_name: 'Budi',
    status: 'completed',
};

const historyPaginator = {
    current_page: 1,
    data: [historyRow],
    first_page_url: '/kasir/riwayat-pesanan?page=1',
    from: 1,
    last_page: 1,
    last_page_url: '/kasir/riwayat-pesanan?page=1',
    links: [],
    next_page_url: null,
    path: '/kasir/riwayat-pesanan',
    per_page: 25,
    prev_page_url: null,
    to: 1,
    total: 1,
};

const activeRow: ActiveOrderRow = {
    id: 42,
    public_id: PUBLIC_ID,
    order_code: 'ORD-42',
    status: 'submitted',
    payment_method: 'qris',
    customer_name: 'Budi',
    table_number: '1',
    created_at: '2026-12-07T10:00:00.000Z',
    itemsSummary: '1x Espresso',
    total_amount: 25000,
    paid_amount: 0,
    remaining_amount: 25000,
    is_paid: false,
    phone: '081200000000',
    last_payment_date: null,
    payment_proof_url: '/proofs/order.png',
    rejection_note: null,
    qris_note: null,
    qris_status: 'proof_submitted',
    items: [{ name: 'Espresso', quantity: 1, unit_price: 25000, subtotal: 25000 }],
};

const activePaginator = {
    data: [activeRow],
    path: '/kasir/pesanan-aktif',
    per_page: 25,
    next_cursor: null,
    next_page_url: null,
    prev_cursor: null,
    prev_page_url: null,
};

const activeCounts = {
    all: 1,
    pending: 1,
    processing: 0,
    unpaid: 0,
    belum_bayar: 0,
};

function cashierOrder(overrides: Partial<CashierOrderDetail> = {}): CashierOrderDetail {
    return {
        id: 42,
        public_id: PUBLIC_ID,
        order_code: 'ORD-42',
        status: 'processing',
        total_amount: 25000,
        customer_name: 'Budi',
        phone: '081200000000',
        payment_method: 'cash',
        payment_proof_url: null,
        rejection_note: null,
        qris_note: null,
        qris_status: null,
        created_at: '2026-12-07T10:00:00.000Z',
        cashier_name: 'Kasir',
        table_number: '1',
        items: [{ id: 1, name: 'Espresso', unit_price: 25000, quantity: 1, subtotal: 25000 }],
        ...overrides,
    };
}

const receivable: Receivable = {
    id: 7,
    public_id: PUBLIC_ID,
    order_code: 'ORD-7',
    customer_name: 'Budi',
    phone: '081200000000',
    total_amount: 50000,
    paid_amount: 0,
    remaining_amount: 50000,
    is_paid: false,
    status: 'unpaid',
    created_at: '2026-12-07T10:00:00.000Z',
    cashier_name: 'Kasir',
    last_payment_date: null,
    items: [],
    payments: [],
};

beforeEach(() => {
    inertia.visit.mockClear();
    inertia.get.mockClear();
    inertia.reload.mockClear();
    poll.start.mockClear();
    poll.stop.mockClear();
    formState.post.mockClear();
    formState.transform.mockClear();
    formState.setError.mockClear();
    formState.clearErrors.mockClear();
    formState.processing = false;
    formState.errors = {};
    vi.mocked(axios.patch).mockClear();
    vi.mocked(axios.post).mockClear();
    routeMock.mockClear();
    vi.stubGlobal('route', routeMock);
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('cashier order route params', () => {
    it('links order history detail to public_id, not the numeric primary key', () => {
        render(<OrderHistory orders={historyPaginator} filters={{}} />);

        expect(routeMock).toHaveBeenCalledWith('kasir.order.show', { order: PUBLIC_ID });
        expect(routeMock).not.toHaveBeenCalledWith('kasir.order.show', { order: 42 });
        expect(screen.getByRole('link', { name: 'Detail' })).toHaveAttribute(
            'href',
            `/route/kasir.order.show/${PUBLIC_ID}`,
        );
    });

    it('passes public_id through the active-order card detail link', () => {
        render(<ActiveOrders orders={activePaginator} counts={activeCounts} filters={{}} />);

        fireEvent.click(screen.getByRole('button', { name: 'Detail' }));

        expect(routeMock).toHaveBeenCalledWith('kasir.order.show', { order: PUBLIC_ID });
        expect(inertia.visit).toHaveBeenCalledWith(`/route/kasir.order.show/${PUBLIC_ID}`);
    });

    it('uses public_id for active-order QRIS acceptance', async () => {
        render(<ActiveOrders orders={activePaginator} counts={activeCounts} filters={{}} />);

        fireEvent.click(screen.getByRole('button', { name: 'Lihat Bukti' }));
        fireEvent.click(screen.getByRole('button', { name: 'Konfirmasi Pembayaran' }));

        await waitFor(() => expect(routeMock).toHaveBeenCalledWith('kasir.order.qris.accept', { order: PUBLIC_ID }));
        expect(routeMock).not.toHaveBeenCalledWith('kasir.order.qris.accept', { order: 42 });
        expect(axios.post).toHaveBeenCalledWith(`/route/kasir.order.qris.accept/${PUBLIC_ID}`);
    });

    it('uses public_id for order detail status, cash, and QRIS actions', async () => {
        const processing = render(<OrderShow order={cashierOrder()} />);
        fireEvent.click(screen.getByRole('button', { name: 'Tandai Selesai' }));

        expect(routeMock).toHaveBeenCalledWith('kasir.order.update-status', { order: PUBLIC_ID });
        await waitFor(() => expect(axios.patch).toHaveBeenCalled());
        processing.unmount();

        const cash = render(<OrderShow order={cashierOrder({ status: 'pending', payment_method: 'cash' })} />);
        fireEvent.click(screen.getByRole('button', { name: 'Konfirmasi Pembayaran' }));

        expect(routeMock).toHaveBeenCalledWith('kasir.order.confirm-cash', { order: PUBLIC_ID });
        cash.unmount();

        const qris = render(
            <OrderShow
                order={cashierOrder({
                    status: 'submitted',
                    payment_method: 'qris',
                    payment_proof_url: '/proofs/order.png',
                })}
            />,
        );
        fireEvent.click(screen.getByRole('button', { name: '✓ Konfirmasi' }));

        expect(routeMock).toHaveBeenCalledWith('kasir.order.qris.accept', { order: PUBLIC_ID });
        qris.unmount();

        const submittedCash = render(
            <OrderShow order={cashierOrder({ status: 'submitted', payment_method: 'cash' })} />,
        );
        fireEvent.click(screen.getByRole('button', { name: 'Terima' }));

        expect(routeMock).toHaveBeenCalledWith('kasir.order.update-status', { order: PUBLIC_ID });
        submittedCash.unmount();

        const qrisAccepted = render(
            <OrderShow
                order={cashierOrder({
                    status: 'pending',
                    payment_method: 'qris',
                    qris_status: 'accepted',
                })}
            />,
        );
        fireEvent.click(screen.getByRole('button', { name: 'Proses Pesanan' }));

        expect(routeMock).toHaveBeenCalledWith('kasir.order.update-status', { order: PUBLIC_ID });
        qrisAccepted.unmount();
    });

    it('uses public_id when recording a receivable payment', () => {
        render(<PaymentModal order={receivable} onClose={vi.fn()} />);

        fireEvent.click(screen.getByRole('button', { name: 'Simpan Pembayaran' }));

        expect(routeMock).toHaveBeenCalledWith('kasir.receivables.pay', { order: PUBLIC_ID });
        expect(formState.post).toHaveBeenCalledWith(
            `/route/kasir.receivables.pay/${PUBLIC_ID}`,
            expect.objectContaining({ preserveScroll: true }),
        );
    });
});
