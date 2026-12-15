import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
}));

import ReceiptShow from '@/features/receipt/pages/Show';
import type { ReceiptPageProps } from '@/types/pages';

function receiptProps(status: ReceiptPageProps['order']['status'] = 'submitted'): ReceiptPageProps {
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
        whatsapp_number: '',
        email: '',
        receipt_title: 'Struk MinePOS',
        receipt_header: '',
        receipt_footer: '',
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
            order_code: 'ORD-42',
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
});
