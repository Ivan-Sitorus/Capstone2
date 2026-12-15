import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';

const PUBLIC_ID = '01JCUSTOMERPUBLICID0000000';

const inertia = vi.hoisted(() => ({
    visit: vi.fn(),
}));

const poll = vi.hoisted(() => ({
    start: vi.fn(),
    stop: vi.fn(),
}));

vi.mock('@inertiajs/react', async () => {
    type LinkProps = { href: string; children?: ReactNode };
    const React = await import('react');

    return {
        Head: () => null,
        Link: ({ href, children }: LinkProps) => React.createElement('a', { href }, children),
        router: inertia,
        usePoll: () => poll,
    };
});

vi.mock('@/Layouts/CustomerLayout', async () => {
    const React = await import('react');

    return {
        default: ({ children }: { children?: ReactNode }) => React.createElement('div', null, children),
    };
});

const axiosMock = vi.hoisted(() => ({
    get: vi.fn(),
    post: vi.fn(),
}));

vi.mock('axios', () => ({
    default: axiosMock,
}));

const routeMock = vi.hoisted(() =>
    vi.fn((name: string, params?: Record<string, unknown>) => {
        const order = params?.order;
        return order == null ? `/route/${name}` : `/route/${name}/${String(order)}`;
    }),
);

import axios from 'axios';
import CustomerCartPanel from '@/features/customer/components/CustomerCartPanel';
import PaymentChoose from '@/features/customer/pages/Payment/Choose';
import QrisStatus from '@/features/customer/pages/Payment/QrisStatus';
import QrisUpload from '@/features/customer/pages/Payment/QrisUpload';
import useCartStore from '@/features/customer/store/cartStore';

function chooseOrder() {
    return {
        id: 42,
        public_id: PUBLIC_ID,
        order_code: 'ORD-42',
        total_amount: 25000,
        customer_name: 'Budi',
    };
}

function qrisUploadOrder() {
    return {
        id: 42,
        public_id: PUBLIC_ID,
        order_code: 'ORD-42',
        total_amount: 25000,
    };
}

function qrisStatusOrder(
    status: 'pending' | 'submitted' | 'processing' | 'completed' | 'cancelled' = 'pending',
    rejectionNote: string | null = 'Bukti tidak jelas',
) {
    return {
        id: 42,
        public_id: PUBLIC_ID,
        order_code: 'ORD-42',
        status,
        total_amount: 25000,
        payment_method: 'qris' as const,
        rejection_note: rejectionNote,
    };
}

beforeEach(() => {
    window.sessionStorage.clear();
    inertia.visit.mockClear();
    poll.start.mockClear();
    poll.stop.mockClear();
    vi.mocked(axios.post).mockReset();
    vi.mocked(axios.post).mockResolvedValue({ data: {} });
    vi.mocked(axios.get).mockReset();
    vi.mocked(axios.get).mockResolvedValue({
        data: {
            menus: [
                {
                    id: 1,
                    category_id: 1,
                    name: 'Espresso',
                    price: 18000,
                    discounted_price: null,
                    image: null,
                    status: 'active',
                    available_servings: null,
                    is_available: true,
                    availability_status: 'unlimited',
                },
            ],
        },
    });
    routeMock.mockClear();
    vi.stubGlobal('route', routeMock);
    useCartStore.setState({ items: [], tableCode: null, hydrated: false });
});

afterEach(() => {
    vi.unstubAllGlobals();
});

describe('customer order route params', () => {
    it('uses public_id for payment choose cash/QRIS actions and QRIS navigation', async () => {
        vi.mocked(axios.post).mockResolvedValueOnce({
            data: { qris_image: '/qris.png', qris_name: 'MinePOS', total_amount: 25000 },
        });

        render(<PaymentChoose order={chooseOrder()} items={[]} table_number={null} />);

        fireEvent.click(screen.getByRole('radio', { name: /QRIS/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Konfirmasi Pembayaran' }));

        await waitFor(() => expect(inertia.visit).toHaveBeenCalledWith(`/route/customer.payment.qris/${PUBLIC_ID}`));

        expect(routeMock).toHaveBeenCalledWith('customer.payment.qris-init', { order: PUBLIC_ID });
        expect(routeMock).toHaveBeenCalledWith('customer.payment.qris', { order: PUBLIC_ID });
        expect(routeMock).not.toHaveBeenCalledWith('customer.payment.qris-init', { order: 42 });
        expect(routeMock).not.toHaveBeenCalledWith('customer.payment.qris', { order: 42 });
    });

    it('uses public_id for QRIS upload back and skip links', () => {
        render(
            <QrisUpload
                order={qrisUploadOrder()}
                qrisImage="/qris.png"
                qrisName="MinePOS"
                totalAmount={25000}
                rejectedMessage={null}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'Lewati unggah bukti' }));

        expect(routeMock).toHaveBeenCalledWith('customer.order.status', { order: PUBLIC_ID });
        expect(routeMock).not.toHaveBeenCalledWith('customer.order.status', { order: 42 });
        expect(inertia.visit).toHaveBeenCalledWith(`/route/customer.order.status/${PUBLIC_ID}`);
    });

    it('uses public_id for the rejected QRIS status re-upload link', () => {
        render(<QrisStatus order={qrisStatusOrder()} />);

        expect(screen.getByRole('heading', { name: 'Bukti Pembayaran Ditolak' })).toBeInTheDocument();
        expect(poll.start).not.toHaveBeenCalled();
        expect(poll.stop).toHaveBeenCalled();

        fireEvent.click(screen.getByRole('button', { name: 'Upload Ulang Bukti' }));

        expect(routeMock).toHaveBeenCalledWith('customer.payment.qris', { order: PUBLIC_ID });
        expect(inertia.visit).toHaveBeenCalledWith(`/route/customer.payment.qris/${PUBLIC_ID}`);
    });

    it('renders a submitted QRIS order as waiting for cashier confirmation', () => {
        render(<QrisStatus order={qrisStatusOrder('submitted', null)} />);

        expect(screen.getByRole('heading', { name: 'Menunggu Konfirmasi Kasir' })).toBeInTheDocument();
        expect(screen.getByText(/Pesanan Anda sedang menunggu konfirmasi kasir/i)).toBeInTheDocument();
        expect(screen.getByText('Halaman ini otomatis update setiap 15 detik')).toBeInTheDocument();
        expect(screen.queryByText(/setiap 5 detik/)).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Upload Ulang Bukti' })).not.toBeInTheDocument();
        expect(poll.start).toHaveBeenCalledTimes(1);
        expect(poll.stop).not.toHaveBeenCalled();
    });

    it('renders a cancelled QRIS order with its rejection note, CTA, and no polling', () => {
        render(<QrisStatus order={qrisStatusOrder('cancelled', 'Pembayaran tidak ditemukan')} />);

        expect(screen.getByRole('heading', { name: 'Pesanan Dibatalkan' })).toBeInTheDocument();
        expect(screen.getByText('Alasan:')).toBeInTheDocument();
        expect(screen.getByText('Pembayaran tidak ditemukan')).toBeInTheDocument();
        expect(screen.getByText(/Pesanan ini telah dibatalkan/i)).toBeInTheDocument();
        expect(poll.start).not.toHaveBeenCalled();
        expect(poll.stop).toHaveBeenCalled();

        fireEvent.click(screen.getByRole('button', { name: 'Kembali ke Riwayat' }));

        expect(routeMock).toHaveBeenCalledWith('customer.history');
        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.history');
    });

    it('renders a cancelled QRIS order without a note and still stops polling', () => {
        render(<QrisStatus order={qrisStatusOrder('cancelled', null)} />);

        expect(screen.getByRole('heading', { name: 'Pesanan Dibatalkan' })).toBeInTheDocument();
        expect(screen.queryByText('Alasan:')).not.toBeInTheDocument();
        expect(screen.getByText(/Pesanan ini telah dibatalkan/i)).toBeInTheDocument();
        expect(poll.start).not.toHaveBeenCalled();
        expect(poll.stop).toHaveBeenCalled();
    });

    it('stops polling for completed and rejected orders while keeping their branches intact', () => {
        const { rerender } = render(<QrisStatus order={qrisStatusOrder('submitted', null)} />);
        expect(poll.start).toHaveBeenCalledTimes(1);

        poll.start.mockClear();
        poll.stop.mockClear();

        rerender(<QrisStatus order={qrisStatusOrder('completed', null)} />);
        expect(screen.getByRole('heading', { name: 'Pesanan Selesai!' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Pesan Lagi' })).toBeInTheDocument();
        expect(poll.start).not.toHaveBeenCalled();
        expect(poll.stop).toHaveBeenCalled();

        poll.start.mockClear();

        rerender(<QrisStatus order={qrisStatusOrder('pending', 'Bukti tidak jelas')} />);
        expect(screen.getByRole('heading', { name: 'Bukti Pembayaran Ditolak' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Upload Ulang Bukti' })).toBeInTheDocument();
        expect(poll.start).not.toHaveBeenCalled();
    });

    it('keeps the confirmed processing branch and its copy unchanged', () => {
        render(<QrisStatus order={qrisStatusOrder('processing', null)} />);

        expect(screen.getByRole('heading', { name: 'Pembayaran Dikonfirmasi!' })).toBeInTheDocument();
        expect(screen.getByText(/Rp25\.000/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Upload Ulang Bukti' })).not.toBeInTheDocument();
        expect(screen.queryByRole('heading', { name: 'Pesanan Dibatalkan' })).not.toBeInTheDocument();
    });

    it('redirects after checkout with the route-safe public_id', async () => {
        window.sessionStorage.setItem(
            'minepos_customer',
            JSON.stringify({ name: 'Budi', phone: '081200000000', tableCode: 'T01' }),
        );
        useCartStore.setState({
            items: [
                {
                    menuId: 1,
                    name: 'Espresso',
                    price: 18000,
                    discountedPrice: null,
                    quantity: 1,
                    image: null,
                    availableServings: null,
                    isAvailable: true,
                },
            ],
            tableCode: 'T01',
            hydrated: true,
        });
        vi.mocked(axios.post).mockResolvedValueOnce({
            data: {
                id: 42,
                public_id: PUBLIC_ID,
                order_id: PUBLIC_ID,
                order_code: 'ORD-42',
                total_amount: 18000,
            },
        });

        render(<CustomerCartPanel maxItemQuantity={10} />);
        fireEvent.click(screen.getByRole('button', { name: /Lanjut Pembayaran/ }));

        await waitFor(() => expect(inertia.visit).toHaveBeenCalledWith(`/route/customer.payment.choose/${PUBLIC_ID}`));
        expect(routeMock).toHaveBeenCalledWith('customer.payment.choose', { order: PUBLIC_ID });
        expect(routeMock).not.toHaveBeenCalledWith('customer.payment.choose', { order: 42 });
    });

    it('falls back to the route-safe order_id alias when public_id is absent', async () => {
        window.sessionStorage.setItem('minepos_customer', JSON.stringify({ name: 'Budi', phone: '081200000000' }));
        useCartStore.setState({
            items: [
                {
                    menuId: 1,
                    name: 'Espresso',
                    price: 18000,
                    discountedPrice: null,
                    quantity: 1,
                    image: null,
                    availableServings: null,
                    isAvailable: true,
                },
            ],
            tableCode: null,
            hydrated: true,
        });
        vi.mocked(axios.post).mockResolvedValueOnce({
            data: {
                order_id: '01JALIASROUTESAFE000000000',
                order_code: 'ORD-42',
                total_amount: 18000,
            },
        });

        render(<CustomerCartPanel maxItemQuantity={10} />);
        fireEvent.click(screen.getByRole('button', { name: /Lanjut Pembayaran/ }));

        await waitFor(() =>
            expect(inertia.visit).toHaveBeenCalledWith('/route/customer.payment.choose/01JALIASROUTESAFE000000000'),
        );
        expect(routeMock).toHaveBeenCalledWith('customer.payment.choose', {
            order: '01JALIASROUTESAFE000000000',
        });
    });
});
