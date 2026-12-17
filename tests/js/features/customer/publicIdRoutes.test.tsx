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
    type LinkProps = { href: string; children?: ReactNode; className?: string };
    const React = await import('react');

    return {
        Head: () => null,
        Link: ({ href, children, className }: LinkProps) => React.createElement('a', { href, className }, children),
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
import QrisUpload from '@/features/customer/pages/Payment/QrisUpload';
import ReceiptShow from '@/features/receipt/pages/Show';
import useCartStore from '@/features/customer/store/cartStore';
import type { ReceiptPageProps } from '@/types/pages';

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

function receiptProps(
    overrides: Partial<ReceiptPageProps['order']> = {},
    options: { isOwner?: boolean } = {},
): ReceiptPageProps {
    return {
        auth: { user: null },
        flash: { success: null, error: null, order_id: null, order_total: null },
        cafe: {
            name: 'MinePOS',
            logo_path: null,
            logo_url: null,
            hero_path: null,
            hero_url: null,
            address: 'Jl. Contoh',
            phone: '081200000000',
            instagram: '',
            whatsapp: '',
            whatsapp_number: '',
            email: '',
            receipt_title: 'Struk MinePOS',
            receipt_header: '',
        },
        about: {
            description: '',
            app_name: 'MinePOS',
            version: '1.0',
            developer: '',
            contacts: [],
        },
        limits: { customer_max_item_quantity: 10 },
        pendingOrderCount: 0,
        receiptUrl: `https://example.test/pesanan/${PUBLIC_ID}`,
        isOwner: options.isOwner ?? true,
        qrisProofEnabled: true,
        whatsappShareEnabled: true,
        order: {
            id: 42,
            public_id: PUBLIC_ID,
            order_code: 'ORD-42',
            status: 'submitted',
            status_label: 'Menunggu Kasir',
            payment_method: 'qris',
            payment_label: 'QRIS',
            total_amount: 25000,
            paid_amount: 0,
            remaining_amount: 25000,
            subtotal: 25000,
            discount: 0,
            customer_name: 'Budi',
            created_at: '2026-12-16T10:00:00+07:00',
            cashier_name: null,
            table_number: null,
            qris_status: null,
            rejection_note: null,
            items: [],
            payments: [],
            ...overrides,
        },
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
    it('uses public_id for payment choose QRIS action and QRIS upload navigation', async () => {
        vi.mocked(axios.post).mockResolvedValueOnce({
            data: { qris_image: '/qris.png', qris_name: 'MinePOS', total_amount: 25000 },
        });

        render(<PaymentChoose order={chooseOrder()} items={[]} table_number={null} qrisProofEnabled={true} />);

        fireEvent.click(screen.getByRole('radio', { name: /QRIS/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Konfirmasi Pembayaran' }));

        await waitFor(() => expect(inertia.visit).toHaveBeenCalledWith(`/route/customer.payment.qris/${PUBLIC_ID}`));

        expect(axios.post).toHaveBeenCalledWith(`/route/customer.payment.qris-init/${PUBLIC_ID}`);
        expect(routeMock).toHaveBeenCalledWith('customer.payment.qris-init', { order: PUBLIC_ID });
        expect(routeMock).toHaveBeenCalledWith('customer.payment.qris', { order: PUBLIC_ID });
        expect(routeMock).not.toHaveBeenCalledWith('customer.payment.qris-init', { order: 42 });
        expect(routeMock).not.toHaveBeenCalledWith('customer.payment.qris', { order: 42 });
        expect(routeMock).not.toHaveBeenCalledWith('order.show', expect.anything());
    });

    it('routes QRIS payment choice to the receipt when proof upload is disabled', async () => {
        render(<PaymentChoose order={chooseOrder()} items={[]} table_number={null} qrisProofEnabled={false} />);

        fireEvent.click(screen.getByRole('radio', { name: /QRIS/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Konfirmasi Pembayaran' }));

        await waitFor(() => expect(inertia.visit).toHaveBeenCalledWith(`/route/order.show/${PUBLIC_ID}`));

        expect(axios.post).toHaveBeenCalledWith(`/route/customer.payment.qris-init/${PUBLIC_ID}`);
        expect(routeMock).toHaveBeenCalledWith('customer.payment.qris-init', { order: PUBLIC_ID });
        expect(routeMock).toHaveBeenCalledWith('order.show', { order: PUBLIC_ID });
        expect(routeMock).not.toHaveBeenCalledWith('customer.payment.qris', expect.anything());
        expect(routeMock).not.toHaveBeenCalledWith('customer.payment.qris', { order: PUBLIC_ID });
        expect(inertia.visit).not.toHaveBeenCalledWith(expect.stringContaining('/route/customer.payment.qris/'));
    });

    it('uses public_id for payment choose cash action and unified receipt navigation', async () => {
        vi.mocked(axios.post).mockResolvedValueOnce({
            data: { message: 'ok', order_code: 'ORD-42' },
        });

        render(<PaymentChoose order={chooseOrder()} items={[]} table_number={null} qrisProofEnabled={true} />);

        fireEvent.click(screen.getByRole('radio', { name: /Bayar ke Kasir/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Konfirmasi Pembayaran' }));

        await waitFor(() => expect(inertia.visit).toHaveBeenCalledWith(`/route/order.show/${PUBLIC_ID}`));

        expect(axios.post).toHaveBeenCalledWith(`/route/customer.payment.cash/${PUBLIC_ID}`);
        expect(routeMock).toHaveBeenCalledWith('customer.payment.cash', { order: PUBLIC_ID });
        expect(routeMock).toHaveBeenCalledWith('order.show', { order: PUBLIC_ID });
        expect(routeMock).not.toHaveBeenCalledWith('customer.payment.cash', { order: 42 });
        expect(routeMock).not.toHaveBeenCalledWith('order.show', { order: 42 });
        expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
        expect(screen.queryByText('Bayar di Kasir')).not.toBeInTheDocument();
    });

    it('uses public_id for QRIS upload back, skip, and upload-success navigation', async () => {
        render(
            <QrisUpload
                order={qrisUploadOrder()}
                qrisImage="/qris.png"
                qrisName="MinePOS"
                totalAmount={25000}
                rejectedMessage={null}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'Kembali ke pilihan pembayaran' }));

        expect(routeMock).toHaveBeenCalledWith('customer.payment.choose', { order: PUBLIC_ID });
        expect(routeMock).not.toHaveBeenCalledWith('customer.payment.choose', { order: 42 });
        expect(inertia.visit).toHaveBeenCalledWith(`/route/customer.payment.choose/${PUBLIC_ID}`);

        fireEvent.click(screen.getByRole('button', { name: 'Lewati unggah bukti' }));

        expect(routeMock).toHaveBeenCalledWith('order.show', { order: PUBLIC_ID });
        expect(routeMock).not.toHaveBeenCalledWith('order.show', { order: 42 });
        expect(inertia.visit).toHaveBeenCalledWith(`/route/order.show/${PUBLIC_ID}`);

        inertia.visit.mockClear();
        vi.mocked(axios.post).mockResolvedValueOnce({
            data: { message: 'Bukti berhasil dikirim', order_code: 'ORD-42', proof_url: null },
        });

        const input = document.getElementById('proof-upload') as HTMLInputElement;
        const file = new File(['proof'], 'proof.png', { type: 'image/png' });
        fireEvent.change(input, { target: { files: [file] } });
        fireEvent.click(screen.getByRole('button', { name: 'Kirim Bukti Pembayaran' }));

        await waitFor(() => expect(inertia.visit).toHaveBeenCalledWith(`/route/order.show/${PUBLIC_ID}`));

        expect(routeMock).toHaveBeenCalledWith('customer.payment.qris-proof', { order: PUBLIC_ID });
        expect(routeMock).not.toHaveBeenCalledWith('customer.payment.qris-proof', { order: 42 });
        expect(screen.queryByText('Bukti Dikirim!')).not.toBeInTheDocument();
    });

    it('uses public_id for the rejected receipt re-upload link', () => {
        render(
            <ReceiptShow
                {...receiptProps({
                    status: 'submitted',
                    qris_status: 'rejected',
                    rejection_note: 'Bukti tidak jelas',
                })}
            />,
        );

        expect(screen.getByRole('heading', { name: 'Bukti Pembayaran Ditolak' })).toBeInTheDocument();
        expect(poll.start).not.toHaveBeenCalled();
        expect(poll.stop).toHaveBeenCalled();

        fireEvent.click(screen.getByRole('button', { name: 'Upload Ulang Bukti' }));

        expect(routeMock).toHaveBeenCalledWith('customer.payment.qris', { order: PUBLIC_ID });
        expect(routeMock).not.toHaveBeenCalledWith('customer.payment.qris', { order: 42 });
        expect(inertia.visit).toHaveBeenCalledWith(`/route/customer.payment.qris/${PUBLIC_ID}`);
    });

    it('uses public_id for the optional QRIS proof upload action and routes Oke to history', () => {
        render(
            <ReceiptShow
                {...receiptProps({
                    status: 'submitted',
                    payment_method: 'qris',
                    qris_status: null,
                    rejection_note: null,
                })}
            />,
        );

        fireEvent.click(screen.getByRole('button', { name: 'Upload Bukti Pembayaran (opsional)' }));

        expect(routeMock).toHaveBeenCalledWith('customer.payment.qris', { order: PUBLIC_ID });
        expect(routeMock).not.toHaveBeenCalledWith('customer.payment.qris', { order: 42 });
        expect(inertia.visit).toHaveBeenCalledWith(`/route/customer.payment.qris/${PUBLIC_ID}`);

        inertia.visit.mockClear();
        fireEvent.click(screen.getByRole('button', { name: 'Oke' }));

        expect(routeMock).toHaveBeenCalledWith('customer.history');
        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.history');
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

    it('keeps the confirm button loading and disabled after a successful payment POST until navigation finishes', async () => {
        vi.mocked(axios.post).mockResolvedValueOnce({
            data: { message: 'ok', order_code: 'ORD-42' },
        });

        render(<PaymentChoose order={chooseOrder()} items={[]} table_number={null} qrisProofEnabled={true} />);

        fireEvent.click(screen.getByRole('radio', { name: /Bayar ke Kasir/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Konfirmasi Pembayaran' }));

        await waitFor(() => expect(inertia.visit).toHaveBeenCalledWith(`/route/order.show/${PUBLIC_ID}`));

        const loadingButton = screen.getByRole('button', { name: 'Memproses...' });
        expect(loadingButton).toBeDisabled();
        fireEvent.click(loadingButton);
        expect(axios.post).toHaveBeenCalledTimes(1);
    });

    it('re-enables the confirm button after a payment API error so the customer can retry', async () => {
        vi.mocked(axios.post).mockRejectedValueOnce({
            response: { data: { message: 'Pembayaran gagal diproses' } },
        });

        render(<PaymentChoose order={chooseOrder()} items={[]} table_number={null} qrisProofEnabled={true} />);

        fireEvent.click(screen.getByRole('radio', { name: /Bayar ke Kasir/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Konfirmasi Pembayaran' }));

        await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Pembayaran gagal diproses'));
        expect(inertia.visit).not.toHaveBeenCalled();

        const retryButton = screen.getByRole('button', { name: 'Konfirmasi Pembayaran' });
        expect(retryButton).toBeEnabled();

        vi.mocked(axios.post).mockResolvedValueOnce({
            data: { message: 'ok', order_code: 'ORD-42' },
        });
        fireEvent.click(retryButton);

        await waitFor(() => expect(inertia.visit).toHaveBeenCalledWith(`/route/order.show/${PUBLIC_ID}`));
        expect(axios.post).toHaveBeenCalledTimes(2);
    });

    it('keeps QRIS upload, skip, and back controls disabled after a successful upload until navigation finishes', async () => {
        vi.mocked(axios.post).mockResolvedValueOnce({
            data: { message: 'Bukti berhasil dikirim', order_code: 'ORD-42', proof_url: null },
        });

        render(
            <QrisUpload
                order={qrisUploadOrder()}
                qrisImage="/qris.png"
                qrisName="MinePOS"
                totalAmount={25000}
                rejectedMessage={null}
            />,
        );

        const input = document.getElementById('proof-upload') as HTMLInputElement;
        const file = new File(['proof'], 'proof.png', { type: 'image/png' });
        fireEvent.change(input, { target: { files: [file] } });
        fireEvent.click(screen.getByRole('button', { name: 'Kirim Bukti Pembayaran' }));

        await waitFor(() => expect(inertia.visit).toHaveBeenCalledWith(`/route/order.show/${PUBLIC_ID}`));

        const uploadingButton = screen.getByRole('button', { name: 'Mengupload...' });
        expect(uploadingButton).toBeDisabled();
        expect(screen.getByRole('button', { name: 'Lewati unggah bukti' })).toBeDisabled();
        expect(screen.getByRole('button', { name: 'Kembali ke pilihan pembayaran' })).toBeDisabled();

        fireEvent.click(uploadingButton);
        expect(axios.post).toHaveBeenCalledTimes(1);
    });

    it('re-enables QRIS upload controls after an API error so the customer can retry', async () => {
        vi.mocked(axios.post).mockRejectedValueOnce({
            response: { data: { message: 'Upload bukti gagal diproses' } },
        });

        render(
            <QrisUpload
                order={qrisUploadOrder()}
                qrisImage="/qris.png"
                qrisName="MinePOS"
                totalAmount={25000}
                rejectedMessage={null}
            />,
        );

        const input = document.getElementById('proof-upload') as HTMLInputElement;
        const file = new File(['proof'], 'proof.png', { type: 'image/png' });
        fireEvent.change(input, { target: { files: [file] } });
        fireEvent.click(screen.getByRole('button', { name: 'Kirim Bukti Pembayaran' }));

        await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('Upload bukti gagal diproses'));
        expect(inertia.visit).not.toHaveBeenCalled();

        expect(screen.getByRole('button', { name: 'Kirim Bukti Pembayaran' })).toBeEnabled();
        expect(screen.getByRole('button', { name: 'Lewati unggah bukti' })).toBeEnabled();
        expect(screen.getByRole('button', { name: 'Kembali ke pilihan pembayaran' })).toBeEnabled();

        vi.mocked(axios.post).mockResolvedValueOnce({
            data: { message: 'Bukti berhasil dikirim', order_code: 'ORD-42', proof_url: null },
        });
        fireEvent.click(screen.getByRole('button', { name: 'Kirim Bukti Pembayaran' }));

        await waitFor(() => expect(inertia.visit).toHaveBeenCalledWith(`/route/order.show/${PUBLIC_ID}`));
        expect(axios.post).toHaveBeenCalledTimes(2);
    });
});
