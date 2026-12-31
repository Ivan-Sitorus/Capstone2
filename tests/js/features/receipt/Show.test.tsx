import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';

const PUBLIC_ID = '01JRECEIPTPUBLIC00000000';

const inertia = vi.hoisted(() => ({
    visit: vi.fn(),
}));

const poll = vi.hoisted(() => ({
    start: vi.fn(),
    stop: vi.fn(),
}));

const usePollMock = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    router: inertia,
    usePoll: (...args: unknown[]) => {
        usePollMock(...args);
        return poll;
    },
}));

const routeMock = vi.hoisted(() =>
    vi.fn((name: string, params?: Record<string, unknown>) =>
        params?.order == null ? `/route/${name}` : `/route/${name}/${String(params.order)}`,
    ),
);

import ReceiptShow from '@/features/receipt/pages/Show';
import { rememberPendingOrder } from '@/features/customer/lib/pendingOrder';
import useCartStore from '@/features/customer/store/cartStore';
import type { ReceiptPageProps } from '@/types/pages';

const STATUS_LABELS: Record<string, string> = {
    submitted: 'Menunggu Kasir',
    pending: 'Pending',
    processing: 'Diproses',
    completed: 'Selesai',
    cancelled: 'Dibatalkan',
    unpaid: 'Belum Bayar',
};

function receiptProps(
    status: ReceiptPageProps['order']['status'] = 'submitted',
    overrides: Partial<ReceiptPageProps['order']> & {
        whatsappNumber?: string;
        isOwner?: boolean;
        orderCode?: string;
        qrisProofEnabled?: boolean;
        whatsappShareEnabled?: boolean;
    } = {},
): ReceiptPageProps {
    const {
        whatsappNumber,
        isOwner,
        orderCode,
        qrisProofEnabled = true,
        whatsappShareEnabled = true,
        ...orderOverrides
    } = overrides;

    const cafe = {
        name: 'MinePOS',
        logo_path: null,
        logo_url: null,
        hero_path: null,
        hero_url: null,
        address: 'Jl. Contoh',
        phone: '081200000000',
        instagram: '',
        whatsapp: '',
        whatsapp_number: whatsappNumber ?? '',
        email: '',
        receipt_title: 'Struk MinePOS',
        receipt_header: '',
    };

    return {
        auth: { user: null },
        flash: { success: null, error: null, order_id: null, order_total: null },
        cafe,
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
        isOwner: isOwner ?? false,
        qrisProofEnabled,
        whatsappShareEnabled,
        order: {
            id: 42,
            public_id: PUBLIC_ID,
            order_code: orderCode ?? 'ORD-42',
            status,
            status_label: status ? (STATUS_LABELS[status] ?? status) : null,
            payment_method: 'cash',
            payment_label: 'Tunai',
            total_amount: 18000,
            paid_amount: 18000,
            remaining_amount: 0,
            subtotal: 18000,
            discount: 0,
            customer_name: 'Budi',
            created_at: '2026-12-07T10:30:00+07:00',
            cashier_name: null,
            table_number: 5,
            qris_status: null,
            rejection_note: null,
            items: [{ name: 'Kopi Susu', unit_price: 18000, quantity: 1, subtotal: 18000 }],
            payments: [],
            ...orderOverrides,
        },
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

function expectNoTopBack(container: HTMLElement): void {
    expect(container.querySelector('.receipt-page__top')).toBeNull();
    expect(container.querySelector('.receipt-page__back')).toBeNull();
    expect(screen.queryByRole('link', { name: 'Kembali' })).not.toBeInTheDocument();
}

describe('ReceiptShow unified receipt page', () => {
    it('renders a submitted order status with the warning tone', () => {
        render(<ReceiptShow {...receiptProps('submitted')} />);

        expect(screen.getByText('Menunggu Kasir')).toHaveAttribute('data-tone', 'warning');
    });

    it('keeps the success tone for completed orders', () => {
        render(<ReceiptShow {...receiptProps('completed')} />);

        expect(screen.getByText('Selesai')).toHaveAttribute('data-tone', 'success');
    });

    it('omits the WhatsApp notice and section when no number is configured', () => {
        const { container } = render(<ReceiptShow {...receiptProps('completed')} />);

        expect(screen.queryByText(/Nomor WhatsApp cafe belum diatur/)).not.toBeInTheDocument();
        expect(screen.queryByRole('link', { name: /Bagikan Struk via WhatsApp/ })).not.toBeInTheDocument();
        expect(container.querySelectorAll('.receipt__section')).toHaveLength(4);
        expect(
            screen.getByText('Struk digital ini dapat dibuka kapan saja melalui tautan yang sama.'),
        ).toBeInTheDocument();
        expect(container.querySelector('.receipt')?.lastElementChild).toHaveClass('receipt__section');
        expect(screen.queryByText(/MinePOS · ORD-42/)).not.toBeInTheDocument();
    });

    it('renders the WhatsApp button section when a number is configured', () => {
        const { container } = render(
            <ReceiptShow
                {...receiptProps('completed', {
                    whatsappNumber: '628123456789',
                    orderCode: 'ORD-99',
                })}
            />,
        );

        const link = screen.getByRole('link', { name: /Bagikan Struk via WhatsApp/ });
        expect(link).toHaveAttribute('href', expect.stringContaining('https://wa.me/628123456789?text='));
        expect(link.className).toContain('ds-btn');
        expect(link).toHaveAttribute('target', '_blank');
        expect(link.getAttribute('href')).toContain(encodeURIComponent('ORD-99'));
        expect(container.querySelectorAll('.receipt__section')).toHaveLength(5);
    });

    it('hides the WhatsApp section when sharing is disabled even if a number is configured', () => {
        const { container } = render(
            <ReceiptShow
                {...receiptProps('completed', {
                    whatsappNumber: '628123456789',
                    whatsappShareEnabled: false,
                })}
            />,
        );

        expect(screen.queryByRole('link', { name: /Bagikan Struk via WhatsApp/ })).not.toBeInTheDocument();
        expect(container.querySelectorAll('.receipt__section')).toHaveLength(4);
    });

    it('renders No. Pesanan like a regular row while keeping the Total row strong', () => {
        render(<ReceiptShow {...receiptProps('completed', { orderCode: 'ORD-42' })} />);

        const codeRow = screen.getByText('ORD-42').closest('.receipt-row');
        expect(codeRow).not.toBeNull();
        expect(codeRow).not.toHaveAttribute('data-strong');

        const totalRow = screen.getByText('Total').closest('.receipt-row');
        expect(totalRow).not.toBeNull();
        expect(totalRow).toHaveAttribute('data-strong', 'true');
    });

    it('renders public active status read-only without back, buttons, hint, or polling', () => {
        const { container } = render(<ReceiptShow {...receiptProps('submitted')} />);

        expect(screen.getByRole('heading', { name: 'Menunggu Konfirmasi Kasir' })).toBeInTheDocument();
        expect(screen.getByText(/Silakan tunjukkan pesanan ini ke kasir/)).toBeInTheDocument();

        expectNoTopBack(container);
        expect(container.querySelector('.receipt-page__actions')).toBeNull();
        expect(screen.queryByRole('button', { name: 'Oke' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Kembali ke Riwayat' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Upload Bukti Pembayaran/ })).not.toBeInTheDocument();
        expect(screen.queryByText('Halaman ini otomatis update setiap 15 detik')).not.toBeInTheDocument();
        expect(poll.start).not.toHaveBeenCalled();
        expect(poll.stop).toHaveBeenCalled();
    });

    it('renders owner submitted cash state with bottom Kembali ke Riwayat CTA and 15s polling without top back', () => {
        const { container } = render(
            <ReceiptShow {...receiptProps('submitted', { isOwner: true, table_number: 7 })} />,
        );

        expectNoTopBack(container);
        expect(container.querySelector('.receipt-page__actions')).not.toBeNull();
        expect(screen.getByRole('heading', { name: 'Menunggu Konfirmasi Kasir' })).toBeInTheDocument();
        expect(screen.getByText(/Silakan tunjukkan pesanan ini ke kasir/)).toBeInTheDocument();
        expect(screen.getByText('Meja 7')).toBeInTheDocument();
        expect(screen.getByText('Tunai')).toBeInTheDocument();
        expect(screen.getByText('Halaman ini otomatis update setiap 15 detik')).toBeInTheDocument();

        expect(usePollMock).toHaveBeenCalledWith(15_000, { only: ['order'] }, { autoStart: false, keepAlive: false });
        expect(poll.start).toHaveBeenCalledTimes(1);
        expect(poll.stop).not.toHaveBeenCalled();

        expect(screen.queryByRole('button', { name: 'Oke' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Upload Bukti Pembayaran/ })).not.toBeInTheDocument();
        expect(screen.getAllByRole('button', { name: 'Kembali ke Riwayat' })).toHaveLength(1);

        const actionButtons = Array.from(container.querySelectorAll('.receipt-page__actions button'));
        expect(actionButtons.map((button) => button.textContent?.trim())).toEqual(['Kembali ke Riwayat']);

        fireEvent.click(screen.getByRole('button', { name: 'Kembali ke Riwayat' }));

        expect(routeMock).toHaveBeenCalledWith('customer.history');
        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.history');
    });

    it('renders accepted pending QRIS orders as Menunggu Diproses with Lihat Riwayat', () => {
        const { container } = render(
            <ReceiptShow
                {...receiptProps('pending', {
                    isOwner: true,
                    payment_method: 'qris',
                    payment_label: 'QRIS',
                    qris_status: 'accepted',
                })}
            />,
        );

        expectNoTopBack(container);
        expect(screen.getByRole('heading', { name: 'Menunggu Diproses' })).toBeInTheDocument();
        expect(screen.getByText(/telah diterima kasir/)).toBeInTheDocument();
        expect(screen.getByText('QRIS')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Oke' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Kembali ke Riwayat' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Upload Bukti Pembayaran/ })).not.toBeInTheDocument();
        expect(poll.start).toHaveBeenCalledTimes(1);

        fireEvent.click(screen.getByRole('button', { name: 'Lihat Riwayat' }));

        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.history');
    });

    it('renders processing with Bayar Nanti method label and Lihat Riwayat CTA', () => {
        const { container } = render(
            <ReceiptShow
                {...receiptProps('processing', {
                    isOwner: true,
                    payment_method: 'pay_later',
                    payment_label: 'Bayar Nanti',
                    table_number: null,
                })}
            />,
        );

        expectNoTopBack(container);
        expect(screen.getByRole('heading', { name: 'Pembayaran Dikonfirmasi!' })).toBeInTheDocument();
        expect(screen.getByText('Bayar Nanti')).toBeInTheDocument();
        expect(screen.getByText('Halaman ini otomatis update setiap 15 detik')).toBeInTheDocument();
        expect(poll.start).toHaveBeenCalledTimes(1);

        fireEvent.click(screen.getByRole('button', { name: 'Lihat Riwayat' }));

        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.history');
    });

    it('renders completed without a waiting banner and with bottom Pesan Lagi and Kembali ke Riwayat, stopping polling', () => {
        const { container } = render(<ReceiptShow {...receiptProps('completed', { isOwner: true })} />);

        expectNoTopBack(container);
        expect(screen.queryByRole('heading', { name: 'Pesanan Selesai!' })).not.toBeInTheDocument();
        expect(screen.queryByText('Silakan ambil pesanan Anda di kasir.')).not.toBeInTheDocument();
        expect(screen.queryByText('Halaman ini otomatis update setiap 15 detik')).not.toBeInTheDocument();
        expect(poll.start).not.toHaveBeenCalled();
        expect(poll.stop).toHaveBeenCalled();
        expect(screen.getByText('Selesai')).toBeInTheDocument();

        const actionButtons = Array.from(container.querySelectorAll('.receipt-page__actions button'));
        expect(actionButtons.map((button) => button.textContent?.trim())).toEqual(['Pesan Lagi', 'Kembali ke Riwayat']);

        const historyButton = screen.getByRole('button', { name: 'Kembali ke Riwayat' });
        expect(historyButton).toHaveAttribute('data-variant', 'secondary');
        expect(historyButton).toHaveAttribute('data-size', 'lg');
        expect(historyButton).toHaveAttribute('data-block', 'true');

        fireEvent.click(screen.getByRole('button', { name: 'Pesan Lagi' }));
        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.menu');

        inertia.visit.mockClear();
        fireEvent.click(historyButton);
        expect(routeMock).toHaveBeenCalledWith('customer.history');
        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.history');
    });

    it('renders completed public receipt read-only without banner, polling, or actions', () => {
        const { container } = render(<ReceiptShow {...receiptProps('completed')} />);

        expectNoTopBack(container);
        expect(container.querySelector('.receipt-page__actions')).toBeNull();
        expect(screen.queryByRole('heading', { name: 'Pesanan Selesai!' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Pesan Lagi' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Kembali ke Riwayat' })).not.toBeInTheDocument();
        expect(screen.queryByText('Halaman ini otomatis update setiap 15 detik')).not.toBeInTheDocument();
        expect(poll.start).not.toHaveBeenCalled();
    });

    it('renders cancelled with its rejection/expiry note and a single Kembali ke Riwayat without polling', () => {
        const { container } = render(
            <ReceiptShow
                {...receiptProps('cancelled', {
                    isOwner: true,
                    rejection_note: 'Tidak diterima kasir (kedaluwarsa)',
                })}
            />,
        );

        expectNoTopBack(container);
        expect(screen.queryByRole('heading', { name: 'Pesanan Dibatalkan' })).not.toBeInTheDocument();
        expect(screen.getByText('Alasan:')).toBeInTheDocument();
        expect(screen.getByText('Tidak diterima kasir (kedaluwarsa)')).toBeInTheDocument();
        expect(screen.getAllByRole('button', { name: 'Kembali ke Riwayat' })).toHaveLength(1);
        expect(poll.start).not.toHaveBeenCalled();
        expect(poll.stop).toHaveBeenCalled();

        fireEvent.click(screen.getByRole('button', { name: 'Kembali ke Riwayat' }));

        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.history');
    });

    it('renders cancelled without a note and still stops polling', () => {
        render(<ReceiptShow {...receiptProps('cancelled', { isOwner: true, rejection_note: null })} />);

        expect(screen.queryByRole('heading', { name: 'Pesanan Dibatalkan' })).not.toBeInTheDocument();
        expect(screen.queryByText('Alasan:')).not.toBeInTheDocument();
        expect(poll.start).not.toHaveBeenCalled();
        expect(poll.stop).toHaveBeenCalled();
    });

    it('keeps cancelled public notice visible without buttons or polling', () => {
        const { container } = render(
            <ReceiptShow
                {...receiptProps('cancelled', {
                    rejection_note: 'Pesanan dibatalkan otomatis',
                })}
            />,
        );

        expectNoTopBack(container);
        expect(container.querySelector('.receipt-page__actions')).toBeNull();
        expect(screen.getByText('Alasan:')).toBeInTheDocument();
        expect(screen.getByText('Pesanan dibatalkan otomatis')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Kembali ke Riwayat' })).not.toBeInTheDocument();
        expect(poll.start).not.toHaveBeenCalled();
    });

    it('renders rejected QRIS proof with reason, owner-only Upload Ulang Bukti, and Kembali ke Riwayat', () => {
        const { container } = render(
            <ReceiptShow
                {...receiptProps('submitted', {
                    isOwner: true,
                    payment_method: 'qris',
                    payment_label: 'QRIS',
                    qris_status: 'rejected',
                    rejection_note: 'Bukti buram.',
                })}
            />,
        );

        expectNoTopBack(container);
        expect(screen.getByRole('heading', { name: 'Bukti Pembayaran Ditolak' })).toBeInTheDocument();
        expect(screen.getByText('Alasan:')).toBeInTheDocument();
        expect(screen.getByText('Bukti buram.')).toBeInTheDocument();
        expect(screen.getByText(/Silakan upload ulang bukti pembayaran yang valid/)).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Oke' })).not.toBeInTheDocument();
        expect(screen.queryByText('Halaman ini otomatis update setiap 15 detik')).not.toBeInTheDocument();
        expect(poll.start).not.toHaveBeenCalled();
        expect(poll.stop).toHaveBeenCalled();

        const actionButtons = Array.from(container.querySelectorAll('.receipt-page__actions button'));
        expect(actionButtons.map((button) => button.textContent?.trim())).toEqual([
            'Upload Ulang Bukti',
            'Kembali ke Riwayat',
        ]);

        const historyButton = screen.getByRole('button', { name: 'Kembali ke Riwayat' });
        expect(historyButton).toHaveAttribute('data-variant', 'secondary');
        expect(historyButton).toHaveAttribute('data-size', 'lg');
        expect(historyButton).toHaveAttribute('data-block', 'true');

        fireEvent.click(screen.getByRole('button', { name: 'Upload Ulang Bukti' }));

        expect(routeMock).toHaveBeenCalledWith('customer.payment.qris', { order: PUBLIC_ID });
        expect(inertia.visit).toHaveBeenCalledWith(`/route/customer.payment.qris/${PUBLIC_ID}`);

        inertia.visit.mockClear();
        fireEvent.click(historyButton);

        expect(routeMock).toHaveBeenCalledWith('customer.history');
        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.history');
    });

    it('keeps rejection visible but replaces upload actions with a history fallback when proof upload is disabled', () => {
        const { container } = render(
            <ReceiptShow
                {...receiptProps('submitted', {
                    isOwner: true,
                    payment_method: 'qris',
                    payment_label: 'QRIS',
                    qris_status: 'rejected',
                    rejection_note: 'Bukti buram.',
                    qrisProofEnabled: false,
                })}
            />,
        );

        expectNoTopBack(container);
        expect(screen.getByRole('heading', { name: 'Bukti Pembayaran Ditolak' })).toBeInTheDocument();
        expect(screen.getByText('Alasan:')).toBeInTheDocument();
        expect(screen.getByText('Bukti buram.')).toBeInTheDocument();
        expect(screen.getByText('Hubungi kasir untuk bantuan lebih lanjut.')).toBeInTheDocument();
        expect(screen.queryByText(/Silakan upload ulang bukti pembayaran yang valid/)).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Upload Ulang Bukti' })).not.toBeInTheDocument();
        expect(screen.getAllByRole('button', { name: 'Kembali ke Riwayat' })).toHaveLength(1);
        expect(poll.start).not.toHaveBeenCalled();

        fireEvent.click(screen.getByRole('button', { name: 'Kembali ke Riwayat' }));

        expect(routeMock).toHaveBeenCalledWith('customer.history');
        expect(inertia.visit).toHaveBeenCalledWith('/route/customer.history');
    });

    it('shows the rejection notice to public viewers but hides the upload and history actions', () => {
        const { container } = render(
            <ReceiptShow
                {...receiptProps('submitted', {
                    payment_method: 'qris',
                    payment_label: 'QRIS',
                    qris_status: 'rejected',
                    rejection_note: 'Bukti buram.',
                })}
            />,
        );

        expectNoTopBack(container);
        expect(container.querySelector('.receipt-page__actions')).toBeNull();
        expect(screen.getByRole('heading', { name: 'Bukti Pembayaran Ditolak' })).toBeInTheDocument();
        expect(screen.getByText('Alasan:')).toBeInTheDocument();
        expect(screen.getByText('Bukti buram.')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Upload Ulang Bukti' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Kembali ke Riwayat' })).not.toBeInTheDocument();
        expect(poll.start).not.toHaveBeenCalled();
    });

    it('offers optional proof upload for unaccepted QRIS and shows a waiting note after proof submission', () => {
        const { rerender } = render(
            <ReceiptShow
                {...receiptProps('submitted', {
                    isOwner: true,
                    payment_method: 'qris',
                    payment_label: 'QRIS',
                    qris_status: null,
                })}
            />,
        );

        expect(screen.getByText('QRIS')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Kembali ke Riwayat' })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Oke' })).not.toBeInTheDocument();
        expect(screen.getAllByRole('button', { name: 'Kembali ke Riwayat' })).toHaveLength(1);
        const upload = screen.getByRole('button', { name: 'Upload Bukti Pembayaran (opsional)' });
        expect(screen.queryByText(/Bukti pembayaran sudah dikirim/)).not.toBeInTheDocument();

        fireEvent.click(upload);
        expect(routeMock).toHaveBeenCalledWith('customer.payment.qris', { order: PUBLIC_ID });
        expect(inertia.visit).toHaveBeenCalledWith(`/route/customer.payment.qris/${PUBLIC_ID}`);

        rerender(
            <ReceiptShow
                {...receiptProps('submitted', {
                    isOwner: true,
                    payment_method: 'qris',
                    payment_label: 'QRIS',
                    qris_status: 'proof_submitted',
                })}
            />,
        );

        expect(screen.getByText('Bukti pembayaran sudah dikirim. Menunggu verifikasi kasir.')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Upload Bukti Pembayaran (opsional)' })).not.toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Kembali ke Riwayat' })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Oke' })).not.toBeInTheDocument();

        rerender(
            <ReceiptShow
                {...receiptProps('pending', {
                    isOwner: true,
                    payment_method: 'qris',
                    payment_label: 'QRIS',
                    qris_status: null,
                })}
            />,
        );

        expect(screen.getByRole('heading', { name: 'Menunggu Konfirmasi Kasir' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Kembali ke Riwayat' })).toBeInTheDocument();
        expect(screen.getAllByRole('button', { name: 'Kembali ke Riwayat' })).toHaveLength(1);
        expect(screen.getByRole('button', { name: 'Upload Bukti Pembayaran (opsional)' })).toBeInTheDocument();
    });

    it('hides the optional proof upload action when proof upload is disabled', () => {
        render(
            <ReceiptShow
                {...receiptProps('submitted', {
                    isOwner: true,
                    payment_method: 'qris',
                    payment_label: 'QRIS',
                    qris_status: null,
                    qrisProofEnabled: false,
                })}
            />,
        );

        expect(screen.getByText('QRIS')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Kembali ke Riwayat' })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Oke' })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Upload Bukti Pembayaran/ })).not.toBeInTheDocument();
        expect(screen.queryByRole('button', { name: 'Upload Ulang Bukti' })).not.toBeInTheDocument();
    });

    it('renders payment history rows with the payment_method contract field', () => {
        const { container } = render(
            <ReceiptShow
                {...receiptProps('completed', {
                    payments: [
                        {
                            payment_method: 'cash',
                            payment_label: 'Tunai',
                            payment_date: '2026-12-07T10:30:00+07:00',
                            amount: 18000,
                        },
                    ],
                })}
            />,
        );

        expect(screen.getByText('Riwayat Pembayaran')).toBeInTheDocument();
        expect(container.querySelector('.receipt-payment__label')?.textContent).toContain('Tunai');
    });

    it('stops polling when the order transitions to completed or rejected', () => {
        const { rerender } = render(
            <ReceiptShow
                {...receiptProps('submitted', {
                    isOwner: true,
                    payment_method: 'qris',
                    qris_status: null,
                })}
            />,
        );
        expect(poll.start).toHaveBeenCalledTimes(1);

        poll.start.mockClear();
        poll.stop.mockClear();

        rerender(<ReceiptShow {...receiptProps('completed', { isOwner: true })} />);
        expect(screen.getByRole('button', { name: 'Pesan Lagi' })).toBeInTheDocument();
        expect(poll.start).not.toHaveBeenCalled();
        expect(poll.stop).toHaveBeenCalled();

        poll.start.mockClear();
        poll.stop.mockClear();

        rerender(
            <ReceiptShow
                {...receiptProps('submitted', {
                    isOwner: true,
                    payment_method: 'qris',
                    qris_status: 'proof_submitted',
                })}
            />,
        );
        expect(poll.start).toHaveBeenCalledTimes(1);

        poll.start.mockClear();
        poll.stop.mockClear();

        rerender(
            <ReceiptShow
                {...receiptProps('pending', {
                    isOwner: true,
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

    it('reconciles a settled pending order by clearing the cart for the owner only', () => {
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

        const { rerender } = render(<ReceiptShow {...receiptProps('processing')} />);
        expect(useCartStore.getState().items).toHaveLength(1);

        rerender(<ReceiptShow {...receiptProps('processing', { isOwner: true })} />);

        expect(useCartStore.getState().items).toEqual([]);
    });
});
