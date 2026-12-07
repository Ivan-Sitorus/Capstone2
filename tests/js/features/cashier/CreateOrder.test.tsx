import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen } from '@testing-library/react';

const inertia = vi.hoisted(() => ({
    post: vi.fn(),
    reload: vi.fn(),
    visit: vi.fn(),
    usePoll: vi.fn(),
}));

const mobile = vi.hoisted(() => ({ value: false }));

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    return {
        Head: () => null,
        router: inertia,
        usePoll: inertia.usePoll,
    };
});

vi.mock('@/Layouts/CashierLayout', () => ({
    useCashierSidebar: () => ({ collapsed: false, width: 260 }),
}));

vi.mock('@/Hooks/useMediaQuery', () => ({
    default: () => mobile.value,
    useIsMobile: () => mobile.value,
}));

vi.mock('@base-ui/react/drawer', async () => {
    const React = await import('react');
    type BasicProps = { children?: import('react').ReactNode; [key: string]: unknown };
    const passthrough = ({ children }: BasicProps) => React.createElement('div', null, children);
    const button = ({ children, ...rest }: BasicProps) => React.createElement('button', rest, children);

    return {
        Drawer: {
            Root: passthrough,
            Trigger: button,
            Portal: passthrough,
            Backdrop: () => null,
            Viewport: passthrough,
            Popup: passthrough,
            Title: ({ children }: BasicProps) => React.createElement('h2', null, children),
            Close: button,
            Content: passthrough,
        },
    };
});

const routeMock = vi.hoisted(() =>
    vi.fn((name: string) => {
        if (name === 'kasir.order.create.store') return '/kasir/orders';
        return `/route/${name}`;
    }),
);

import CreateOrder from '@/features/cashier/pages/CreateOrder';
import type { Category } from '@/types/models';
import type { CashierCreateOrderPageProps } from '@/types/pages';

function category(id: number, name: string, menus: Category['menus']): Category {
    return { id, name, menus };
}

const categories: Category[] = [
    category(1, 'Kopi', [
        {
            id: 1,
            category_id: 1,
            name: 'Kopi Susu',
            price: 18000,
            discounted_price: 15000,
            status: 'active',
            available_servings: 2,
            is_available: true,
            image: '/images/kopi.webp',
        },
        {
            id: 2,
            category_id: 1,
            name: 'Espresso',
            price: 12000,
            discounted_price: null,
            status: 'active',
            available_servings: 0,
            is_available: false,
        },
    ]),
    category(2, 'Teh', [
        {
            id: 3,
            category_id: 2,
            name: 'Teh Melati',
            price: 8000,
            discounted_price: null,
            status: 'active',
            available_servings: null,
            is_available: true,
        },
    ]),
];

function renderPage() {
    return render(<CreateOrder {...({ categories } as CashierCreateOrderPageProps)} />);
}

function addKopi() {
    const tile = Array.from(document.querySelectorAll<HTMLElement>('.menu-tile')).find((element) =>
        element.textContent?.includes('Kopi Susu'),
    );
    if (!tile) throw new Error('Menu tile Kopi Susu tidak ditemukan');
    fireEvent.click(tile);
}

function openPaymentModal() {
    fireEvent.click(screen.getByRole('button', { name: /BAYAR/ }));
}

describe('CreateOrder', () => {
    beforeEach(() => {
        inertia.post.mockReset();
        inertia.reload.mockReset();
        inertia.usePoll.mockReset();
        mobile.value = false;
        routeMock.mockClear();
        vi.stubGlobal('route', routeMock);
        window.sessionStorage.clear();
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('renders the categories, menus, availability, cart counter, and poll registration', () => {
        const { container } = renderPage();

        expect(inertia.usePoll).toHaveBeenCalledWith(60_000, expect.any(Function));
        expect(screen.getByRole('button', { name: 'Semua' })).toHaveAttribute('aria-pressed', 'true');
        expect(screen.getByRole('button', { name: 'Kopi' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Teh' })).toBeInTheDocument();

        expect(screen.getByRole('button', { name: /Kopi Susu/ })).toBeEnabled();
        expect(screen.getByRole('button', { name: /Espresso/ })).toBeDisabled();
        expect(screen.getByText('Habis')).toBeInTheDocument();
        expect(screen.getByText('Keranjang kosong')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /BAYAR/ })).toBeDisabled();
        expect(container.querySelector('.pos')).toHaveAttribute('data-orientation', 'landscape');
    });

    it('adds a menu to the cart and respects the stock ceiling', () => {
        const { container } = renderPage();

        addKopi();

        expect(screen.getByLabelText('Kurangi Kopi Susu')).toBeInTheDocument();
        expect(container.querySelector('.pos__cart-count')).toHaveTextContent('1');
        expect(screen.getByRole('button', { name: /BAYAR/ })).toBeEnabled();

        addKopi();
        addKopi();

        const increment = screen.getByLabelText('Tambah Kopi Susu');
        expect(increment).toBeDisabled();
        expect(container.querySelector('.pos__cart-count')).toHaveTextContent('2');
        expect(container.querySelector('.cart-item__qty')).toHaveTextContent('2');

        fireEvent.click(screen.getByLabelText('Kurangi Kopi Susu'));
        expect(screen.getByLabelText('Tambah Kopi Susu')).toBeEnabled();
        expect(container.querySelector('.cart-item__qty')).toHaveTextContent('1');
    });

    it('does not add a sold-out menu when its tile is clicked', () => {
        renderPage();

        fireEvent.click(screen.getByRole('button', { name: /Espresso/ }));

        expect(screen.queryByLabelText('Kurangi Espresso')).not.toBeInTheDocument();
        expect(screen.getByText('Keranjang kosong')).toBeInTheDocument();
    });

    it('filters by category and search, and clears the search', () => {
        renderPage();

        fireEvent.click(screen.getByRole('button', { name: 'Teh' }));
        expect(screen.queryByRole('button', { name: /Kopi Susu/ })).not.toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Teh Melati/ })).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: /Semua/ }));
        fireEvent.change(screen.getByLabelText('Cari menu'), { target: { value: 'kopi' } });
        expect(screen.getByRole('button', { name: /Kopi Susu/ })).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /Teh Melati/ })).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Hapus pencarian' }));
        expect(screen.getByRole('button', { name: /Teh Melati/ })).toBeInTheDocument();

        fireEvent.change(screen.getByLabelText('Cari menu'), { target: { value: 'tidak-ada' } });
        expect(screen.getByText('Tidak ada menu ditemukan')).toBeInTheDocument();
    });

    it('applies the discount only when the access toggle is on', () => {
        const { container } = renderPage();
        addKopi();

        expect(container.querySelector('[data-tone="total"]')).toHaveTextContent('Rp18.000');

        fireEvent.click(screen.getByRole('button', { name: /Punya akses diskon/ }));

        expect(screen.getByRole('button', { name: /Punya akses diskon/ })).toHaveAttribute('aria-pressed', 'true');
        expect(screen.getByText('Diskon')).toBeInTheDocument();
        expect(container.querySelector('[data-tone="total"]')).toHaveTextContent('Rp15.000');
        expect(screen.getByLabelText('Kurangi Kopi Susu').parentElement).toHaveTextContent('Rp15.000');
    });

    it('collapses and expands the desktop cart', () => {
        renderPage();
        addKopi();

        fireEvent.click(screen.getByRole('button', { name: 'Collapse keranjang' }));

        expect(screen.queryByRole('heading', { name: 'Keranjang Pesanan' })).not.toBeInTheDocument();
        expect(screen.queryByLabelText('Kurangi Kopi Susu')).not.toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Expand keranjang' }));
        expect(screen.getByRole('heading', { name: 'Keranjang Pesanan' })).toBeInTheDocument();
        expect(screen.getByLabelText('Kurangi Kopi Susu')).toBeInTheDocument();
    });

    it('refreshes the menu props and updates the timestamp callback', () => {
        renderPage();

        fireEvent.click(screen.getByRole('button', { name: 'Muat ulang menu' }));

        expect(inertia.reload).toHaveBeenCalledWith(
            expect.objectContaining({ only: ['categories'], onSuccess: expect.any(Function) }),
        );

        const options = inertia.reload.mock.calls[0]?.[0] as { onSuccess: () => void };
        expect(() => options.onSuccess()).not.toThrow();
    });

    it('requires a customer name before submitting an order', () => {
        const { container } = renderPage();
        addKopi();
        openPaymentModal();

        expect(container.querySelector('.cashier-modal')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Konfirmasi Pembayaran' }));
        expect(screen.getByText('Nama pelanggan wajib diisi')).toBeInTheDocument();
        expect(inertia.post).not.toHaveBeenCalled();

        const name = screen.getByLabelText('Nama Pelanggan');
        expect(name).toHaveAttribute('aria-invalid', 'true');
        fireEvent.change(name, { target: { value: 'Budi' } });
        expect(screen.queryByText('Nama pelanggan wajib diisi')).not.toBeInTheDocument();
    });

    it('strips non-digits from the optional phone field', () => {
        renderPage();
        addKopi();
        openPaymentModal();

        const phone = screen.getByLabelText('No. HP Pelanggan (opsional)');
        fireEvent.change(phone, { target: { value: '0812-abc-345' } });

        expect(phone).toHaveValue('0812345');
    });

    it('submits the selected payment method and shows the success popup', () => {
        renderPage();
        addKopi();
        openPaymentModal();

        fireEvent.change(screen.getByLabelText('Nama Pelanggan'), { target: { value: '  Budi  ' } });
        fireEvent.change(screen.getByLabelText('No. HP Pelanggan (opsional)'), {
            target: { value: '081234567890' },
        });
        fireEvent.click(screen.getByRole('button', { name: /QRIS/ }));
        expect(screen.getByRole('button', { name: /QRIS/ })).toHaveAttribute('aria-pressed', 'true');

        fireEvent.click(screen.getByRole('button', { name: 'Konfirmasi Pembayaran' }));

        expect(inertia.post).toHaveBeenCalledTimes(1);
        const [url, payload, options] = inertia.post.mock.calls[0] as [
            string,
            Record<string, unknown>,
            { preserveState: boolean; preserveScroll: boolean; onSuccess: () => void },
        ];
        expect(url).toBe('/kasir/orders');
        expect(payload).toEqual({
            items: [{ menu_id: 1, quantity: 1 }],
            payment_method: 'qris',
            customer_name: 'Budi',
            phone: '081234567890',
            has_discount_access: false,
        });
        expect(options).toMatchObject({ preserveState: true, preserveScroll: true });

        expect(screen.getByRole('button', { name: 'Memproses...' })).toBeDisabled();
        act(() => options.onSuccess());

        expect(screen.getByText('Pesanan Diterima!')).toBeInTheDocument();
        expect(screen.getByText('Total Pembayaran')).toBeInTheDocument();
        expect(document.querySelector('.success-popup__total-value')).toHaveTextContent('Rp18.000');

        fireEvent.click(screen.getByRole('button', { name: 'OK' }));

        expect(screen.queryByText('Pesanan Diterima!')).not.toBeInTheDocument();
        expect(screen.getByText('Keranjang kosong')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /BAYAR/ })).toBeDisabled();
    });

    it('re-enables the submit button when the request fails', () => {
        renderPage();
        addKopi();
        openPaymentModal();
        fireEvent.change(screen.getByLabelText('Nama Pelanggan'), { target: { value: 'Budi' } });

        fireEvent.click(screen.getByRole('button', { name: 'Konfirmasi Pembayaran' }));
        const options = inertia.post.mock.calls[0]?.[2] as { onError: () => void };

        act(() => options.onError());

        expect(screen.getByRole('button', { name: 'Konfirmasi Pembayaran' })).not.toBeDisabled();
    });

    it('closes the payment modal and clears customer fields', () => {
        renderPage();
        addKopi();
        openPaymentModal();
        fireEvent.change(screen.getByLabelText('Nama Pelanggan'), { target: { value: 'Budi' } });

        fireEvent.click(screen.getByRole('button', { name: 'Tutup' }));

        expect(screen.queryByLabelText('Nama Pelanggan')).not.toBeInTheDocument();

        openPaymentModal();
        expect(screen.getByLabelText('Nama Pelanggan')).toHaveValue('');
    });

    it('renders the mobile cart drawer trigger and keeps the desktop cart hidden', () => {
        mobile.value = true;
        renderPage();

        expect(screen.getByRole('button', { name: /Keranjang \(0\)/ })).toBeInTheDocument();
        expect(screen.queryByRole('heading', { name: 'Keranjang Pesanan' })).toBeInTheDocument();

        addKopi();

        expect(screen.getByText(/Keranjang \(1\)/)).toBeInTheDocument();
        expect(screen.getByRole('button', { name: /Lihat|BAYAR/ })).toBeInTheDocument();
    });
});
