import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';

vi.mock('axios', () => ({
    default: { post: vi.fn() },
    isAxiosError: (error: unknown) =>
        typeof error === 'object' && error !== null && (error as { isAxiosError?: boolean }).isAxiosError === true,
}));

const routeMock = vi.hoisted(() => vi.fn((name: string, params?: { order?: string }) => `/route/${name}/${params?.order}`));

import axios from 'axios';
import WhatsAppShareModal from '@/features/cashier/components/WhatsAppShareModal';
import type { CashierOrderDetail } from '@/types/pages';

function order(overrides: Partial<CashierOrderDetail> = {}): CashierOrderDetail {
    return {
        id: 7,
        public_id: '01JORDERPUBLIC00000000000',
        order_code: 'ORD-7',
        status: 'completed',
        total_amount: 45000,
        customer_name: 'Budi',
        phone: '081200000000',
        payment_method: 'cash',
        payment_proof_url: null,
        rejection_note: null,
        qris_note: null,
        qris_status: null,
        created_at: '2026-12-07T10:30:00+07:00',
        cashier_name: 'Sari',
        table_number: 'T01',
        items: [
            { id: 1, name: 'Kopi Susu', unit_price: 18000, quantity: 2, subtotal: 36000 },
            { id: 2, name: 'Teh', unit_price: 9000, quantity: 1, subtotal: 9000 },
        ],
        ...overrides,
    };
}

function mockResolved(value: unknown) {
    vi.mocked(axios.post).mockResolvedValueOnce(value as never);
}

describe('WhatsAppShareModal', () => {
    beforeEach(() => {
        vi.mocked(axios.post).mockReset();
        routeMock.mockClear();
        vi.stubGlobal('route', routeMock);
        vi.spyOn(window, 'open').mockImplementation(() => null);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('renders the order preview capped at two item lines', () => {
        render(<WhatsAppShareModal isOpen onClose={vi.fn()} order={order()} onSkip={vi.fn()} />);

        expect(screen.getByRole('dialog', { name: 'Kirim Struk via WhatsApp' })).toBeInTheDocument();
        expect(screen.getByText(/2x Kopi Susu, 1x Teh/)).toBeInTheDocument();
        expect(screen.getByText(/Rp45\.000/)).toBeInTheDocument();
    });

    it('summarises more than two items and handles an order without items', () => {
        const { rerender } = render(
            <WhatsAppShareModal
                isOpen
                onClose={vi.fn()}
                order={order({
                    items: [
                        { id: 1, name: 'Kopi', unit_price: 10000, quantity: 1, subtotal: 10000 },
                        { id: 2, name: 'Teh', unit_price: 5000, quantity: 1, subtotal: 5000 },
                        { id: 3, name: 'Roti', unit_price: 8000, quantity: 1, subtotal: 8000 },
                    ],
                })}
                onSkip={vi.fn()}
            />,
        );

        expect(screen.getByText(/dan 1 item lainnya/)).toBeInTheDocument();

        rerender(<WhatsAppShareModal isOpen onClose={vi.fn()} order={order({ items: [] })} onSkip={vi.fn()} />);
        expect(screen.getByText(/Struk Belanja di MinePOS total Rp45\.000\./)).toBeInTheDocument();
    });

    it('renders nothing when closed', () => {
        const { container } = render(
            <WhatsAppShareModal isOpen={false} onClose={vi.fn()} order={order()} onSkip={vi.fn()} />,
        );

        expect(container).toBeEmptyDOMElement();
    });

    it('requires a phone number and strips non-digits while typing', () => {
        render(<WhatsAppShareModal isOpen onClose={vi.fn()} order={order()} onSkip={vi.fn()} />);

        fireEvent.click(screen.getByRole('button', { name: /Kirim via WhatsApp/ }));
        expect(screen.getByRole('alert')).toHaveTextContent('Nomor WhatsApp tidak boleh kosong');
        expect(axios.post).not.toHaveBeenCalled();

        const input = screen.getByLabelText('Nomor WhatsApp Pelanggan');
        fireEvent.change(input, { target: { value: '0812-3456 abc' } });
        expect(input).toHaveValue('08123456');
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });

    it('posts the route-safe order id, opens the link, and closes the modal', async () => {
        mockResolved({ data: { wa_link: 'https://wa.me/62812?text=struk' } });

        const onClose = vi.fn();
        render(<WhatsAppShareModal isOpen onClose={onClose} order={order()} onSkip={vi.fn()} />);

        fireEvent.change(screen.getByLabelText('Nomor WhatsApp Pelanggan'), { target: { value: '628123456789' } });
        fireEvent.click(screen.getByRole('button', { name: /Kirim via WhatsApp/ }));

        await waitFor(() => expect(onClose).toHaveBeenCalledTimes(1));

        expect(routeMock).toHaveBeenCalledWith('kasir.order.whatsapp-link', {
            order: '01JORDERPUBLIC00000000000',
        });
        expect(axios.post).toHaveBeenCalledWith('/route/kasir.order.whatsapp-link/01JORDERPUBLIC00000000000', {
            phone: '628123456789',
        });
        expect(window.open).toHaveBeenCalledWith('https://wa.me/62812?text=struk', '_blank');
    });

    it('shows the API error message and keeps the modal open', async () => {
        vi.mocked(axios.post).mockRejectedValueOnce({
            isAxiosError: true,
            response: { data: { message: 'Nomor tidak terdaftar' } },
        });

        const onClose = vi.fn();
        render(<WhatsAppShareModal isOpen onClose={onClose} order={order()} onSkip={vi.fn()} />);

        fireEvent.change(screen.getByLabelText('Nomor WhatsApp Pelanggan'), { target: { value: '62812' } });
        fireEvent.click(screen.getByRole('button', { name: /Kirim via WhatsApp/ }));

        expect(await screen.findByRole('alert')).toHaveTextContent('Nomor tidak terdaftar');
        expect(onClose).not.toHaveBeenCalled();
        expect(window.open).not.toHaveBeenCalled();
        expect(screen.getByRole('button', { name: /Kirim via WhatsApp/ })).not.toBeDisabled();
    });

    it('falls back to a generic failure for non-axios errors', async () => {
        vi.mocked(axios.post).mockRejectedValueOnce(new Error('boom'));

        render(<WhatsAppShareModal isOpen onClose={vi.fn()} order={order()} onSkip={vi.fn()} />);

        fireEvent.change(screen.getByLabelText('Nomor WhatsApp Pelanggan'), { target: { value: '62812' } });
        fireEvent.click(screen.getByRole('button', { name: /Kirim via WhatsApp/ }));

        expect(await screen.findByRole('alert')).toHaveTextContent('Gagal membuat tautan WhatsApp');
    });

    it('calls onSkip', () => {
        const onSkip = vi.fn();
        render(<WhatsAppShareModal isOpen onClose={vi.fn()} order={order()} onSkip={onSkip} />);

        fireEvent.click(screen.getByRole('button', { name: 'Lewati' }));

        expect(onSkip).toHaveBeenCalledTimes(1);
    });
});
