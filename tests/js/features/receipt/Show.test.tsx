import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
}));

import ReceiptShow from '@/features/receipt/pages/Show';
import type { ReceiptPageProps } from '@/types/pages';

function receiptProps(
    status: ReceiptPageProps['order']['status'] = 'submitted',
    overrides: { whatsappNumber?: string; receiptFooter?: string; orderCode?: string } = {},
): ReceiptPageProps {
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
        whatsapp_number: overrides.whatsappNumber ?? '',
        email: '',
        receipt_title: 'Struk MinePOS',
        receipt_header: '',
        receipt_footer: overrides.receiptFooter ?? '',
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
        receiptUrl: 'https://example.test/struk/token',
        order: {
            id: 42,
            public_id: '01JRECEIPTPUBLIC00000000',
            receipt_token: 'token',
            order_code: overrides.orderCode ?? 'ORD-42',
            status,
            status_label: status === 'submitted' ? 'Menunggu Kasir' : 'Selesai',
            payment_method: 'cash',
            payment_label: 'Tunai',
            total_amount: 18000,
            paid_amount: 18000,
            remaining_amount: 0,
            subtotal: 18000,
            discount: 0,
            customer_name: 'Budi',
            phone: '081200000000',
            created_at: '2026-12-07T10:30:00+07:00',
            cashier_name: null,
            table_number: '5',
            items: [{ name: 'Kopi Susu', unit_price: 18000, quantity: 1, subtotal: 18000 }],
            payments: [],
        },
    };
}

describe('ReceiptShow', () => {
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
        expect(screen.getByText('Struk digital ini dapat dibuka kapan saja melalui tautan yang sama.')).toBeInTheDocument();
        expect(screen.getByText(/MinePOS · ORD-42/)).toBeInTheDocument();
    });

    it('renders the WhatsApp button section when a number is configured', () => {
        const { container } = render(
            <ReceiptShow
                {...receiptProps('completed', {
                    whatsappNumber: '628123456789',
                    orderCode: 'ORD-99',
                    receiptFooter: 'Terima kasih sudah berkunjung',
                })}
            />,
        );

        const link = screen.getByRole('link', { name: /Bagikan Struk via WhatsApp/ });
        expect(link).toHaveAttribute('href', expect.stringContaining('https://wa.me/628123456789?text='));
        expect(link.className).toContain('ds-btn');
        expect(link).toHaveAttribute('target', '_blank');
        expect(link.getAttribute('href')).toContain(encodeURIComponent('ORD-99'));
        expect(container.querySelectorAll('.receipt__section')).toHaveLength(5);
        expect(screen.getByText('Terima kasih sudah berkunjung')).toBeInTheDocument();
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
});
