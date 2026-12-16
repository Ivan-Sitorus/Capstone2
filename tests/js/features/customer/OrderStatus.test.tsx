import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';

const PUBLIC_ID = '01JCUSTOMERPUBLICID0000000';

const inertia = vi.hoisted(() => ({
    visit: vi.fn(),
}));

const poll = vi.hoisted(() => ({
    start: vi.fn(),
    stop: vi.fn(),
}));

const usePollMock = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/react', () => ({
    router: inertia,
    usePoll: (...args: unknown[]) => {
        usePollMock(...args);
        return poll;
    },
}));

vi.mock('@/Layouts/CustomerLayout', async () => {
    const React = await import('react');

    return {
        default: ({ children, activeTab }: { children?: ReactNode; activeTab?: string }) =>
            React.createElement('div', { 'data-testid': 'customer-layout', 'data-active-tab': activeTab }, children),
    };
});

const routeMock = vi.hoisted(() =>
    vi.fn((name: string, params?: Record<string, unknown>) =>
        params?.order == null ? `/route/${name}` : `/route/${name}/${String(params.order)}`,
    ),
);

import OrderStatus from '@/features/customer/pages/Order/Status';
import { rememberPendingOrder } from '@/features/customer/lib/pendingOrder';
import useCartStore from '@/features/customer/store/cartStore';
import type { CustomerOrderStatusOrder } from '@/types/pages';

function makeOrder(overrides: Partial<CustomerOrderStatusOrder> = {}): CustomerOrderStatusOrder {
    return {
        id: 42,
        public_id: PUBLIC_ID,
        order_code: 'ORD-42',
        status: 'submitted',
        total_amount: 45000,
        payment_method: 'cash',
        created_at: '2026-12-16T10:30:00+07:00',
        qris_status: null,
        rejection_note: null,
        table_number: null,
        items: [
            { name: 'Kopi Susu', quantity: 2, subtotal: 36000 },
            { name: 'Teh', quantity: 1, subtotal: 9000 },
        ],
        ...overrides,
    };
}

beforeEach(() => {
    window.sessionStorage.clear();
    useCartStore.setState({ items: [], tableCode: null, hydrated: false });
    inertia.visit.mockClear();
    poll.start.mockClear();
    poll.stop.mockClear();
    usePollMock.mockClear();
    routeMock.mockClear();
    vi.stubGlobal('route', routeMock);
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('customer unified order status page', () => {
    it('renders the submitted cash state with items, table, method, Oke CTA, and 15s polling', () => {
        render(<OrderStatus order={makeOrder({ table_number: '7' })} />);

        expect(screen.getByTestId('customer-layout')).toHaveAttribute('data-active-tab', 'riwayat');
        expect(screen.getByRole('heading', { name: 'Menunggu Konfirmasi Kasir' })).toBeInTheDocument();
        expect(screen.getByText('ORD-42')).toBeInTheDocument();
        expect(screen.getByText(/Silakan tunjukkan pesanan ini ke kasir/)).toBeInTheDocument();
        expect(screen.getByText('Meja')).toBeInTheDocument();
        expect(screen.getByText('7')).toBeInTheDocument();
        expect(screen.getByText('Tunai')).toBeInTheDocument();
        expect(screen.getByText('Halaman ini otomatis update setiap 15 detik')).toBeInTheDocument();

        const items = document.querySelectorAll('.order-status__item');
        expect(items).toHaveLength(2);
        expect(items[0]).toHaveTextContent('2× Kopi Susu');
        expect(items[0]).toHaveTextContent('Rp36.000');
        expect(items[1]).toHaveTextContent('1× Teh');
        expect(items[1]).toHaveTextContent('Rp9.000');

        expect(usePollMock).toHaveBeenCalledWith(15_000, { only: ['order'] }, { autoStart: false, keepAlive: false });
        expect(poll.start).toHaveBeenCalledTimes(1);
        expect(poll.stop).not.toHaveBeenCalled();

        expect(screen.queryByRole('button', { name: /Upload Bukti Pembayaran/ })).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Oke' }));

        expect(routeMock).toHaveBeenCalledWith('customer.history');
        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.history');
    });

    it('renders accepted pending orders as Menunggu Diproses with Lihat Riwayat', () => {
        render(
            <OrderStatus order={makeOrder({ status: 'pending', payment_method: 'qris', qris_status: 'accepted' })} />,
        );

        expect(screen.getByRole('heading', { name: 'Menunggu Diproses' })).toBeInTheDocument();
        expect(screen.getByText(/telah diterima kasir/)).toBeInTheDocument();
        expect(screen.getByText('QRIS')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Oke' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Upload Bukti Pembayaran/ })).not.toBeInTheDocument();
        expect(poll.start).toHaveBeenCalledTimes(1);

        fireEvent.click(screen.getByRole('button', { name: 'Lihat Riwayat' }));

        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.history');
    });

    it('renders processing with Bayar Nanti method label and Lihat Riwayat CTA', () => {
        render(
            <OrderStatus order={makeOrder({ status: 'processing', payment_method: 'pay_later', table_number: null })} />,
        );

        expect(screen.getByRole('heading', { name: 'Pembayaran Dikonfirmasi!' })).toBeInTheDocument();
        expect(screen.getByText('Bayar Nanti')).toBeInTheDocument();
        expect(screen.getByText('Halaman ini otomatis update setiap 15 detik')).toBeInTheDocument();
        expect(poll.start).toHaveBeenCalledTimes(1);

        fireEvent.click(screen.getByRole('button', { name: 'Lihat Riwayat' }));

        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.history');
    });

    it('renders completed with Pesan Lagi and stops polling', () => {
        render(<OrderStatus order={makeOrder({ status: 'completed' })} />);

        expect(screen.getByRole('heading', { name: 'Pesanan Selesai!' })).toBeInTheDocument();
        expect(screen.getByText('Silakan ambil pesanan Anda di kasir.')).toBeInTheDocument();
        expect(screen.queryByText('Halaman ini otomatis update setiap 15 detik')).not.toBeInTheDocument();
        expect(poll.start).not.toHaveBeenCalled();
        expect(poll.stop).toHaveBeenCalled();

        fireEvent.click(screen.getByRole('button', { name: 'Pesan Lagi' }));

        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.menu');
    });

    it('renders cancelled with its rejection/expiry note and Kembali ke Riwayat without polling', () => {
        render(
            <OrderStatus
                order={makeOrder({
                    status: 'cancelled',
                    rejection_note: 'Tidak diterima kasir (kedaluwarsa)',
                })}
            />,
        );

        expect(screen.getByRole('heading', { name: 'Pesanan Dibatalkan' })).toBeInTheDocument();
        expect(screen.getByText('Alasan:')).toBeInTheDocument();
        expect(screen.getByText('Tidak diterima kasir (kedaluwarsa)')).toBeInTheDocument();
        expect(screen.getByText(/Pesanan ini telah dibatalkan/)).toBeInTheDocument();
        expect(poll.start).not.toHaveBeenCalled();
        expect(poll.stop).toHaveBeenCalled();

        fireEvent.click(screen.getByRole('button', { name: 'Kembali ke Riwayat' }));

        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.history');
    });

    it('renders cancelled without a note and still stops polling', () => {
        render(<OrderStatus order={makeOrder({ status: 'cancelled', rejection_note: null })} />);

        expect(screen.getByRole('heading', { name: 'Pesanan Dibatalkan' })).toBeInTheDocument();
        expect(screen.queryByText('Alasan:')).not.toBeInTheDocument();
        expect(poll.start).not.toHaveBeenCalled();
        expect(poll.stop).toHaveBeenCalled();
    });

    it('renders rejected QRIS proof with reason and Upload Ulang Bukti', () => {
        render(
            <OrderStatus
                order={makeOrder({
                    status: 'submitted',
                    payment_method: 'qris',
                    qris_status: 'rejected',
                    rejection_note: 'Bukti buram.',
                })}
            />,
        );

        expect(screen.getByRole('heading', { name: 'Bukti Pembayaran Ditolak' })).toBeInTheDocument();
        expect(screen.getByText('Alasan:')).toBeInTheDocument();
        expect(screen.getByText('Bukti buram.')).toBeInTheDocument();
        expect(screen.getByText(/Silakan upload ulang bukti pembayaran yang valid/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Oke' })).not.toBeInTheDocument();
        expect(screen.queryByText('Halaman ini otomatis update setiap 15 detik')).not.toBeInTheDocument();
        expect(poll.start).not.toHaveBeenCalled();
        expect(poll.stop).toHaveBeenCalled();

        fireEvent.click(screen.getByRole('button', { name: 'Upload Ulang Bukti' }));

        expect(routeMock).toHaveBeenCalledWith('customer.payment.qris', { order: PUBLIC_ID });
        expect(inertia.visit).toHaveBeenCalledWith(`/route/customer.payment.qris/${PUBLIC_ID}`);
    });

    it('offers optional proof upload for unaccepted QRIS and shows a waiting note after proof submission', () => {
        const { rerender } = render(
            <OrderStatus order={makeOrder({ status: 'submitted', payment_method: 'qris', qris_status: null })} />,
        );

        expect(screen.getByText('QRIS')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Oke' })).toBeInTheDocument();
        const upload = screen.getByRole('button', { name: 'Upload Bukti Pembayaran (opsional)' });
        expect(screen.queryByText(/Bukti pembayaran sudah dikirim/)).not.toBeInTheDocument();

        fireEvent.click(upload);
        expect(inertia.visit).toHaveBeenCalledWith(`/route/customer.payment.qris/${PUBLIC_ID}`);

        rerender(
            <OrderStatus
                order={makeOrder({
                    status: 'submitted',
                    payment_method: 'qris',
                    qris_status: 'proof_submitted',
                })}
            />,
        );

        expect(screen.getByText('Bukti pembayaran sudah dikirim. Menunggu verifikasi kasir.')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Upload Bukti Pembayaran (opsional)' })).not.toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Oke' })).toBeInTheDocument();

        rerender(
            <OrderStatus order={makeOrder({ status: 'pending', payment_method: 'qris', qris_status: null })} />,
        );

        expect(screen.getByRole('heading', { name: 'Menunggu Konfirmasi Kasir' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Oke' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Upload Bukti Pembayaran (opsional)' })).toBeInTheDocument();
    });

    it('stops polling when the order transitions to completed or rejected', () => {
        const { rerender } = render(
            <OrderStatus order={makeOrder({ status: 'submitted', payment_method: 'qris', qris_status: null })} />,
        );
        expect(poll.start).toHaveBeenCalledTimes(1);

        poll.start.mockClear();
        poll.stop.mockClear();

        rerender(<OrderStatus order={makeOrder({ status: 'completed' })} />);
        expect(screen.getByRole('heading', { name: 'Pesanan Selesai!' })).toBeInTheDocument();
        expect(poll.start).not.toHaveBeenCalled();
        expect(poll.stop).toHaveBeenCalled();

        poll.start.mockClear();
        poll.stop.mockClear();

        rerender(
            <OrderStatus
                order={makeOrder({
                    status: 'submitted',
                    payment_method: 'qris',
                    qris_status: 'proof_submitted',
                })}
            />,
        );
        expect(poll.start).toHaveBeenCalledTimes(1);

        poll.start.mockClear();
        poll.stop.mockClear();

        rerender(
            <OrderStatus
                order={makeOrder({
                    status: 'pending',
                    payment_method: 'qris',
                    qris_status: 'rejected',
                    rejection_note: 'Bukti tidak jelas',
                })}
            />,
        );
        expect(screen.getByRole('heading', { name: 'Bukti Pembayaran Ditolak' })).toBeInTheDocument();
        expect(poll.start).not.toHaveBeenCalled();
        expect(poll.stop).toHaveBeenCalled();
    });

    it('keeps the Item fallback dash when the order has no item lines', () => {
        render(<OrderStatus order={makeOrder({ items: [] })} />);

        const itemBlock = document.querySelector('.order-status__items');
        expect(itemBlock).not.toBeNull();
        expect(itemBlock).toHaveTextContent('Item-');
    });

    it('reconciles a settled pending order by clearing the cart', () => {
        rememberPendingOrder({ public_id: PUBLIC_ID, order_code: 'ORD-42' });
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

        render(<OrderStatus order={makeOrder({ status: 'processing' })} />);

        expect(useCartStore.getState().items).toEqual([]);
    });
});
