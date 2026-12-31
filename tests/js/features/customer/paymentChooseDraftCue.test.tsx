import type { ReactNode } from 'react';
import { describe, expect, it, vi } from 'vitest';
import { render, screen } from '@testing-library/react';

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    return {
        Head: () => null,
        router: { visit: vi.fn() },
    };
});

vi.mock('@/Layouts/CustomerLayout', async () => {
    const React = await import('react');

    return {
        default: ({ children }: { children?: ReactNode }) => React.createElement('div', null, children),
    };
});

vi.mock('axios', () => ({
    default: { post: vi.fn() },
}));

vi.stubGlobal(
    'route',
    vi.fn((name: string) => `/route/${name}`),
);

import PaymentChoose from '@/features/customer/pages/Payment/Choose';

describe('customer payment choose draft cue', () => {
    it('shows helper text under the disabled confirm button without an unconfirmed badge', () => {
        render(
            <PaymentChoose
                order={{
                    id: 42,
                    public_id: '01JCUSTOMERPUBLICID0000000',
                    order_code: 'ORD-42',
                    total_amount: 25000,
                    customer_name: 'Budi',
                }}
                items={[{ name: 'Espresso', qty: 1, subtotal: 25000 }]}
                table_number={2}
                qrisProofEnabled={true}
            />,
        );

        expect(screen.queryByText('Belum dikonfirmasi')).not.toBeInTheDocument();

        const button = screen.getByRole('button', { name: 'Konfirmasi Pembayaran' });
        expect(button).toBeDisabled();

        expect(
            screen.getByText('Pesanan dikirim ke kasir setelah Anda menyelesaikan langkah pembayaran.'),
        ).toBeInTheDocument();
    });
});
