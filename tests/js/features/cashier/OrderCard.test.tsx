import { describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';
import OrderCard from '@/features/cashier/components/OrderCard';
import type { ActiveOrderRow } from '@/types/pages';

function order(overrides: Partial<ActiveOrderRow> = {}): ActiveOrderRow {
    return {
        id: 11,
        public_id: '01JORDERPUBLIC00000000011',
        order_code: 'ORD-11',
        status: 'pending',
        payment_method: 'qris',
        customer_name: 'Budi',
        table_number: 'T01',
        created_at: '2026-12-07T10:30:00+07:00',
        itemsSummary: '2x Kopi Susu',
        total_amount: 36000,
        paid_amount: 0,
        remaining_amount: 36000,
        is_paid: false,
        phone: '081200000000',
        last_payment_date: null,
        payment_proof_url: null,
        rejection_note: null,
        qris_note: null,
        qris_status: 'pending',
        items: [{ name: 'Kopi Susu', quantity: 2, unit_price: 18000, subtotal: 36000 }],
        ...overrides,
    };
}

function props(orderRow: ActiveOrderRow) {
    return {
        order: orderRow,
        onDetail: vi.fn(),
        onOpenQrisModal: vi.fn(),
        onMarkDone: vi.fn(),
        onConfirmPayment: vi.fn(),
        onCancel: vi.fn(),
    };
}

describe('OrderCard', () => {
    it('renders identity, method, status, time, items, and total', () => {
        const handlers = props(order());

        render(<OrderCard {...handlers} />);

        expect(screen.getByText('ORD-11')).toBeInTheDocument();
        expect(screen.getByText('QRIS')).toBeInTheDocument();
        expect(screen.getByText('Pending')).toBeInTheDocument();
        expect(screen.getByText(/Meja T01/)).toBeInTheDocument();
        expect(screen.getByText('Belum Bayar')).toBeInTheDocument();
        expect(screen.getByText('2x Kopi Susu')).toBeInTheDocument();
        expect(screen.getByText('Rp36.000')).toBeInTheDocument();
        expect(screen.getByText('10.30 · 7 Des 2026')).toBeInTheDocument();
    });

    it('opens the QRIS modal for a legacy pending QRIS order awaiting acceptance and shows proof state', () => {
        const handlers = props(order());
        const { rerender } = render(<OrderCard {...handlers} />);

        fireEvent.click(screen.getByRole('button', { name: 'Terima QRIS' }));
        expect(handlers.onOpenQrisModal).toHaveBeenCalledWith(expect.objectContaining({ public_id: order().public_id }));

        const proofHandlers = props(order({ payment_proof_url: '/proof.webp' }));
        rerender(<OrderCard {...proofHandlers} />);

        fireEvent.click(screen.getByRole('button', { name: 'Lihat Bukti' }));
        expect(proofHandlers.onOpenQrisModal).toHaveBeenCalledTimes(1);
    });

    it('shows Menunggu Kasir for submitted orders and accepts cash with Terima', () => {
        const handlers = props(order({ status: 'submitted', payment_method: 'cash' }));

        render(<OrderCard {...handlers} />);

        expect(screen.getByText('Menunggu Kasir')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Terima QRIS' })).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Terima' }));
        expect(handlers.onMarkDone).toHaveBeenCalledWith(11, '01JORDERPUBLIC00000000011', 'pending');
    });

    it('keeps generic pending available as the next menu status for submitted cash orders', () => {
        const handlers = props(order({ status: 'submitted', payment_method: 'cash' }));

        render(<OrderCard {...handlers} />);
        fireEvent.click(screen.getByRole('button', { name: 'Opsi pesanan' }));

        const pending = screen.getByRole('button', { name: 'Pending' });
        expect(pending).not.toBeDisabled();

        fireEvent.click(pending);
        expect(handlers.onMarkDone).toHaveBeenCalledWith(11, '01JORDERPUBLIC00000000011', 'pending');
    });

    it('blocks Diproses in the status menu for pending QRIS awaiting acceptance', () => {
        const handlers = props(
            order({ status: 'pending', payment_method: 'qris', qris_status: null, payment_proof_url: null }),
        );

        render(<OrderCard {...handlers} />);
        expect(screen.getByRole('button', { name: 'Terima QRIS' })).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Opsi pesanan' }));

        const diproses = screen.getByRole('button', { name: 'Diproses' });
        expect(diproses).toBeDisabled();

        fireEvent.click(diproses);
        expect(handlers.onMarkDone).not.toHaveBeenCalled();
    });

    it('allows Diproses in the status menu for accepted pending QRIS', () => {
        const handlers = props(order({ status: 'pending', payment_method: 'qris', qris_status: 'accepted' }));

        render(<OrderCard {...handlers} />);
        expect(screen.queryByRole('button', { name: 'Terima QRIS' })).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Opsi pesanan' }));

        const diproses = screen.getByRole('button', { name: 'Diproses' });
        expect(diproses).not.toBeDisabled();

        fireEvent.click(diproses);
        expect(handlers.onMarkDone).toHaveBeenCalledWith(11, '01JORDERPUBLIC00000000011', 'processing');
    });

    it('does not offer generic pending in the status menu for submitted QRIS orders', () => {
        const handlers = props(order({ status: 'submitted', payment_method: 'qris' }));

        render(<OrderCard {...handlers} />);
        fireEvent.click(screen.getByRole('button', { name: 'Opsi pesanan' }));

        expect(screen.queryByRole('button', { name: 'Pending' })).not.toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Menunggu Kasir' })).toBeDisabled();
        expect(screen.getByRole('button', { name: 'Diproses' })).toBeDisabled();
        expect(screen.getByRole('button', { name: 'Selesai' })).toBeDisabled();
        expect(handlers.onMarkDone).not.toHaveBeenCalled();
    });

    it('opens the QRIS proof modal for submitted QRIS and hides it once pending is accepted', () => {
        const submittedHandlers = props(order({ status: 'submitted', payment_method: 'qris' }));
        const { rerender } = render(<OrderCard {...submittedHandlers} />);

        expect(screen.getByText('Menunggu Kasir')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Terima QRIS' }));
        expect(submittedHandlers.onOpenQrisModal).toHaveBeenCalledTimes(1);

        rerender(
            <OrderCard
                {...props(
                    order({
                        status: 'submitted',
                        payment_method: 'qris',
                        payment_proof_url: '/proof.webp',
                    }),
                )}
            />,
        );
        expect(screen.getByRole('button', { name: 'Lihat Bukti' })).toBeInTheDocument();

        rerender(
            <OrderCard
                {...props(
                    order({
                        status: 'pending',
                        payment_method: 'qris',
                        qris_status: 'accepted',
                        payment_proof_url: null,
                    }),
                )}
            />,
        );
        expect(screen.queryByRole('button', { name: 'Lihat Bukti' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Terima QRIS' })).not.toBeInTheDocument();
    });

    it('omits the payment method chip for pay-later orders and flags unpaid', () => {
        render(<OrderCard {...props(order({ payment_method: 'pay_later', status: 'processing' }))} />);

        expect(screen.queryByText('Bayar Nanti')).not.toBeInTheDocument();
        expect(screen.getByText('Belum Bayar')).toBeInTheDocument();
        expect(screen.getByText('Diproses')).toBeInTheDocument();
    });

    it('navigates to detail and only offers next-status transitions', () => {
        const handlers = props(order({ status: 'pending', payment_method: 'cash', is_paid: true }));
        render(<OrderCard {...handlers} />);

        fireEvent.click(screen.getByRole('button', { name: 'Detail' }));
        expect(handlers.onDetail).toHaveBeenCalledWith('01JORDERPUBLIC00000000011');

        fireEvent.click(screen.getByRole('button', { name: 'Opsi pesanan' }));

        const current = screen.getByRole('button', { name: 'Pending' });
        expect(current).toBeDisabled();

        const completed = screen.getByRole('button', { name: 'Selesai' });
        expect(completed).toBeDisabled();

        fireEvent.click(screen.getByRole('button', { name: 'Diproses' }));
        expect(handlers.onMarkDone).toHaveBeenCalledWith(11, '01JORDERPUBLIC00000000011', 'processing');
    });

    it('blocks completion while unpaid and exposes cancellation', () => {
        const handlers = props(order({ status: 'processing', is_paid: false }));
        render(<OrderCard {...handlers} />);

        fireEvent.click(screen.getByRole('button', { name: 'Opsi pesanan' }));

        expect(screen.getByRole('button', { name: 'Selesai' })).toBeDisabled();

        fireEvent.click(screen.getByRole('button', { name: 'Batalkan Pesanan' }));
        expect(handlers.onCancel).toHaveBeenCalledWith(expect.objectContaining({ id: 11 }));
    });

    it('confirms payment through the popover and closes it on an outside click', () => {
        const handlers = props(order({ status: 'processing', payment_method: 'cash' }));
        render(<OrderCard {...handlers} />);

        fireEvent.click(screen.getByRole('button', { name: 'Konfirmasi Lunas' }));
        expect(screen.getByText('Metode Pembayaran')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Tunai' }));
        expect(handlers.onConfirmPayment).toHaveBeenCalledWith(11, '01JORDERPUBLIC00000000011', 'cash');

        fireEvent.click(screen.getByRole('button', { name: 'Konfirmasi Lunas' }));
        fireEvent.mouseDown(document.body);
        expect(screen.queryByText('Metode Pembayaran')).not.toBeInTheDocument();
    });

    it('closes the status menu when clicking outside and hides actions for completed orders', () => {
        const handlers = props(order({ status: 'pending' }));
        const { rerender } = render(<OrderCard {...handlers} />);

        fireEvent.click(screen.getByRole('button', { name: 'Opsi pesanan' }));
        expect(screen.getByText('Ubah Status')).toBeInTheDocument();

        fireEvent.mouseDown(document.body);
        expect(screen.queryByText('Ubah Status')).not.toBeInTheDocument();

        rerender(<OrderCard {...props(order({ status: 'completed' }))} />);
        expect(screen.queryByRole('button', { name: 'Opsi pesanan' })).not.toBeInTheDocument();
    });

    it('shows the QRIS payment option in the confirm popover', () => {
        const handlers = props(order({ status: 'processing', payment_method: 'cash' }));
        render(<OrderCard {...handlers} />);

        fireEvent.click(screen.getByRole('button', { name: 'Konfirmasi Lunas' }));
        fireEvent.click(screen.getByRole('button', { name: 'QRIS' }));

        expect(handlers.onConfirmPayment).toHaveBeenCalledWith(11, '01JORDERPUBLIC00000000011', 'qris');
    });
});
