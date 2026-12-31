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
import type { QrisUploadOrder, ReceiptPageProps } from '@/types/pages';

function chooseOrder() {
    return {
        id: 42,
        public_id: PUBLIC_ID,
        order_code: 'ORD-42',
        total_amount: 25000,
        customer_name: 'Budi',
    };
}

function qrisUploadOrder(status: QrisUploadOrder['status'] = 'draft') {
    return {
        id: 42,
        public_id: PUBLIC_ID,
        order_code: 'ORD-42',
        status,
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
    it('opens proof-enabled QRIS upload with public_id without posting qris-init', async () => {
        render(<PaymentChoose order={chooseOrder()} items={[]} table_number={null} qrisProofEnabled={true} />);

        fireEvent.click(screen.getByRole('radio', { name: /QRIS/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Konfirmasi Pembayaran' }));

        await waitFor(() => expect(inertia.visit).toHaveBeenCalledWith(`/route/customer.payment.qris/${PUBLIC_ID}`));

        expect(axios.post).not.toHaveBeenCalled();
        expect(routeMock).toHaveBeenCalledWith('customer.payment.qris', { order: PUBLIC_ID });
        expect(routeMock).not.toHaveBeenCalledWith('customer.payment.qris-init', expect.anything());
        expect(routeMock).not.toHaveBeenCalledWith('customer.payment.qris', { order: 42 });
        expect(routeMock).not.toHaveBeenCalledWith('order.show', expect.anything());

        const loadingButton = screen.getByRole('button', { name: 'Memproses...' });
        expect(loadingButton).toBeDisabled();
        fireEvent.click(loadingButton);
        expect(axios.post).not.toHaveBeenCalled();
        expect(inertia.visit).toHaveBeenCalledTimes(1);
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

    it('uses public_id for draft QRIS upload back and skip via qris-init', async () => {
        render(
            <QrisUpload
                order={qrisUploadOrder('draft')}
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

        inertia.visit.mockClear();
        routeMock.mockClear();
        vi.mocked(axios.post).mockClear();

        fireEvent.click(screen.getByRole('button', { name: 'Lewati unggah bukti' }));

        await waitFor(() => expect(inertia.visit).toHaveBeenCalledWith(`/route/order.show/${PUBLIC_ID}`));

        expect(axios.post).toHaveBeenCalledTimes(1);
        expect(axios.post).toHaveBeenCalledWith(`/route/customer.payment.qris-init/${PUBLIC_ID}`);
        expect(routeMock).toHaveBeenCalledWith('customer.payment.qris-init', { order: PUBLIC_ID });
        expect(routeMock).not.toHaveBeenCalledWith('customer.payment.qris-init', { order: 42 });
        expect(routeMock).toHaveBeenCalledWith('order.show', { order: PUBLIC_ID });
        expect(routeMock).not.toHaveBeenCalledWith('order.show', { order: 42 });
    });

    it('uses public_id for draft QRIS proof upload and navigates to the order page', async () => {
        vi.mocked(axios.post).mockResolvedValueOnce({
            data: { message: 'Bukti berhasil dikirim', order_code: 'ORD-42', proof_url: null },
        });

        render(
            <QrisUpload
                order={qrisUploadOrder('draft')}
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

        expect(axios.post).toHaveBeenCalledWith(
            `/route/customer.payment.qris-proof/${PUBLIC_ID}`,
            expect.any(FormData),
            expect.objectContaining({ headers: { 'Content-Type': 'multipart/form-data' } }),
        );
        expect(routeMock).toHaveBeenCalledWith('customer.payment.qris-proof', { order: PUBLIC_ID });
        expect(routeMock).not.toHaveBeenCalledWith('customer.payment.qris-proof', { order: 42 });
        expect(routeMock).toHaveBeenCalledWith('order.show', { order: PUBLIC_ID });
        expect(routeMock).not.toHaveBeenCalledWith('order.show', { order: 42 });
        expect(screen.queryByText('Bukti Dikirim!')).not.toBeInTheDocument();
    });

    it('routes non-draft QRIS upload back and skip to the order page without posting qris-init', async () => {
        render(
            <QrisUpload
                order={qrisUploadOrder('submitted')}
                qrisImage="/qris.png"
                qrisName="MinePOS"
                totalAmount={25000}
                rejectedMessage={null}
            />,
        );

        expect(screen.queryByRole('button', { name: 'Kembali ke pilihan pembayaran' })).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Kembali ke halaman pesanan' }));

        expect(routeMock).toHaveBeenCalledWith('order.show', { order: PUBLIC_ID });
        expect(routeMock).not.toHaveBeenCalledWith('order.show', { order: 42 });
        expect(routeMock).not.toHaveBeenCalledWith('customer.payment.choose', expect.anything());
        expect(inertia.visit).toHaveBeenCalledWith(`/route/order.show/${PUBLIC_ID}`);

        inertia.visit.mockClear();
        routeMock.mockClear();
        vi.mocked(axios.post).mockClear();

        fireEvent.click(screen.getByRole('button', { name: 'Lewati unggah bukti' }));

        await waitFor(() => expect(inertia.visit).toHaveBeenCalledWith(`/route/order.show/${PUBLIC_ID}`));

        expect(axios.post).not.toHaveBeenCalled();
        expect(routeMock).not.toHaveBeenCalledWith('customer.payment.qris-init', expect.anything());
        expect(routeMock).toHaveBeenCalledWith('order.show', { order: PUBLIC_ID });
    });

    it('uploads proof on a non-draft QRIS page and navigates to the order page', async () => {
        vi.mocked(axios.post).mockResolvedValueOnce({
            data: { message: 'Bukti berhasil dikirim', order_code: 'ORD-42', proof_url: null },
        });

        render(
            <QrisUpload
                order={qrisUploadOrder('submitted')}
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

        expect(routeMock).toHaveBeenCalledWith('customer.payment.qris-proof', { order: PUBLIC_ID });
        expect(routeMock).not.toHaveBeenCalledWith('customer.payment.qris-proof', { order: 42 });
        expect(screen.queryByText('Bukti Dikirim!')).not.toBeInTheDocument();
    });

    it('shows the rejected banner on a non-draft QRIS page and re-uploads proof to the order page', async () => {
        vi.mocked(axios.post).mockResolvedValueOnce({
            data: { message: 'Bukti berhasil dikirim', order_code: 'ORD-42', proof_url: null },
        });

        render(
            <QrisUpload
                order={qrisUploadOrder('submitted')}
                qrisImage="/qris.png"
                qrisName="MinePOS"
                totalAmount={25000}
                rejectedMessage="Bukti tidak jelas"
            />,
        );

        expect(screen.getByText('Bukti Ditolak Kasir')).toBeInTheDocument();
        expect(screen.getAllByText('Bukti tidak jelas').length).toBeGreaterThan(0);

        fireEvent.click(screen.getByRole('button', { name: 'Kembali ke halaman pesanan' }));

        expect(inertia.visit).toHaveBeenCalledWith(`/route/order.show/${PUBLIC_ID}`);
        expect(routeMock).not.toHaveBeenCalledWith('customer.payment.choose', expect.anything());

        inertia.visit.mockClear();
        routeMock.mockClear();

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

    it('uses public_id for the optional QRIS proof upload action and routes Kembali ke Riwayat to history', () => {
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
        fireEvent.click(screen.getByRole('button', { name: 'Kembali ke Riwayat' }));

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

    it('keeps draft QRIS skip, upload, and back controls disabled through navigation and re-enables after failure', async () => {
        vi.mocked(axios.post).mockRejectedValueOnce({
            response: { data: { message: 'qris init gagal diproses' } },
        });

        render(
            <QrisUpload
                order={qrisUploadOrder('draft')}
                qrisImage="/qris.png"
                qrisName="MinePOS"
                totalAmount={25000}
                rejectedMessage={null}
            />,
        );

        const input = document.getElementById('proof-upload') as HTMLInputElement;
        const file = new File(['proof'], 'proof.png', { type: 'image/png' });
        fireEvent.change(input, { target: { files: [file] } });
        fireEvent.click(screen.getByRole('button', { name: 'Lewati unggah bukti' }));

        await waitFor(() => expect(screen.getByRole('alert')).toHaveTextContent('qris init gagal diproses'));
        expect(inertia.visit).not.toHaveBeenCalled();

        expect(screen.getByRole('button', { name: 'Lewati unggah bukti' })).toBeEnabled();
        expect(screen.getByRole('button', { name: 'Kirim Bukti Pembayaran' })).toBeEnabled();
        expect(screen.getByRole('button', { name: 'Kembali ke pilihan pembayaran' })).toBeEnabled();

        vi.mocked(axios.post).mockResolvedValueOnce({ data: { message: 'ok' } });
        fireEvent.click(screen.getByRole('button', { name: 'Lewati unggah bukti' }));

        await waitFor(() => expect(inertia.visit).toHaveBeenCalledWith(`/route/order.show/${PUBLIC_ID}`));

        const skipButton = screen.getByRole('button', { name: 'Lewati unggah bukti' });
        expect(skipButton).toBeDisabled();
        expect(screen.getByRole('button', { name: 'Kirim Bukti Pembayaran' })).toBeDisabled();
        expect(screen.getByRole('button', { name: 'Kembali ke pilihan pembayaran' })).toBeDisabled();

        fireEvent.click(skipButton);
        expect(axios.post).toHaveBeenCalledTimes(2);
    });
});
