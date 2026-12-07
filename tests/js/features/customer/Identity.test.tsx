import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    return {
        Head: ({ children }: { children?: import('react').ReactNode }) =>
            React.createElement(React.Fragment, null, children),
        router: { visit: vi.fn() },
    };
});

vi.mock('@/Layouts/CustomerLayout', async () => {
    const React = await import('react');

    return {
        default: ({ children }: { children?: import('react').ReactNode }) =>
            React.createElement('div', { 'data-testid': 'customer-layout' }, children),
    };
});

const routeMock = vi.hoisted(() =>
    vi.fn((name: string, params?: { meja?: string }) => (params?.meja ? `/route/${name}/${params.meja}` : `/route/${name}`)),
);

import { router } from '@inertiajs/react';
import Identitas from '@/features/customer/pages/Identity';
import { CUSTOMER_SESSION_KEY } from '@/features/customer/lib/customerSession';
import useCartStore from '@/features/customer/store/cartStore';

const table = { short_code: 'T01', table_number: '5' };

function storedSession(): Record<string, unknown> | null {
    const raw = window.sessionStorage.getItem(CUSTOMER_SESSION_KEY);
    return raw ? JSON.parse(raw) : null;
}

describe('Customer Identity page', () => {
    beforeEach(() => {
        window.sessionStorage.clear();
        useCartStore.setState({ items: [], tableCode: null, hydrated: false });
        vi.mocked(router.visit).mockClear();
        routeMock.mockClear();
        vi.stubGlobal('route', routeMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        vi.useRealTimers();
    });

    it('shows the scan-QR state without a table', () => {
        render(<Identitas table={null} />);

        expect(screen.getByText('Scan QR Meja')).toBeInTheDocument();
        expect(screen.getByText(/Silakan scan QR code/)).toBeInTheDocument();
        expect(screen.queryByLabelText(/Nama/)).not.toBeInTheDocument();
        expect(router.visit).not.toHaveBeenCalled();
    });

    it('skips the form when a matching customer session already exists', () => {
        window.sessionStorage.setItem(
            CUSTOMER_SESSION_KEY,
            JSON.stringify({ name: 'Budi', tableCode: 'T01', tableNumber: '5' }),
        );

        render(<Identitas table={table} />);

        expect(routeMock).toHaveBeenCalledWith('customer.menu', { meja: 'T01' });
        expect(router.visit).toHaveBeenCalledWith('/route/customer.menu/T01');
    });

    it('does not skip when the stored session belongs to another table', () => {
        window.sessionStorage.setItem(CUSTOMER_SESSION_KEY, JSON.stringify({ name: 'Budi', tableCode: 'T02' }));

        render(<Identitas table={table} />);

        expect(router.visit).not.toHaveBeenCalled();
        expect(screen.getByRole('heading', { name: 'Meja 5' })).toBeInTheDocument();
    });

    it('validates the name and phone before navigating', () => {
        render(<Identitas table={table} />);

        fireEvent.change(screen.getByLabelText(/^Nama/), { target: { value: 'B' } });
        fireEvent.change(screen.getByLabelText(/Nomor Telepon/), { target: { value: '12345' } });
        fireEvent.click(screen.getByRole('button', { name: 'Masuk' }));

        expect(screen.getByText('Nama minimal 2 karakter')).toBeInTheDocument();
        expect(screen.getByText(/Nomor telepon harus 10–15 digit/)).toBeInTheDocument();
        expect(router.visit).not.toHaveBeenCalled();

        fireEvent.change(screen.getByLabelText(/^Nama/), { target: { value: 'Budi' } });
        fireEvent.change(screen.getByLabelText(/Nomor Telepon/), { target: { value: '081234567890' } });
        fireEvent.click(screen.getByRole('button', { name: 'Masuk' }));

        expect(screen.queryByText('Nama minimal 2 karakter')).not.toBeInTheDocument();
        expect(screen.queryByText(/Nomor telepon harus 10–15 digit/)).not.toBeInTheDocument();
        expect(router.visit).toHaveBeenCalledWith('/route/customer.menu/T01');
    });

    it('stores the trimmed session and navigates to the menu', () => {
        render(<Identitas table={table} />);

        fireEvent.change(screen.getByLabelText(/^Nama/), { target: { value: '  Budi Santoso  ' } });
        fireEvent.change(screen.getByLabelText(/Nomor Telepon/), { target: { value: '081234567890' } });
        fireEvent.click(screen.getByText('Punya akses diskon'));
        fireEvent.click(screen.getByRole('button', { name: 'Masuk' }));

        expect(storedSession()).toEqual({
            name: 'Budi Santoso',
            phone: '081234567890',
            hasDiscountAccess: true,
            tableCode: 'T01',
            tableNumber: '5',
        });
        expect(routeMock).toHaveBeenCalledWith('customer.menu', { meja: 'T01' });
        expect(router.visit).toHaveBeenCalledWith('/route/customer.menu/T01');
    });

    it('accepts an optional empty phone and submits from the keyboard', () => {
        render(<Identitas table={table} />);

        const name = screen.getByLabelText(/^Nama/);
        fireEvent.change(name, { target: { value: 'Budi' } });
        fireEvent.keyDown(name, { key: 'Enter' });

        expect(storedSession()).toMatchObject({ name: 'Budi', phone: '', tableCode: 'T01' });
        expect(router.visit).toHaveBeenCalledTimes(1);
    });

    it('rejects a phone longer than 15 digits', () => {
        render(<Identitas table={table} />);

        fireEvent.change(screen.getByLabelText(/^Nama/), { target: { value: 'Budi' } });
        fireEvent.change(screen.getByLabelText(/Nomor Telepon/), { target: { value: '0812345678901234' } });
        fireEvent.click(screen.getByRole('button', { name: 'Masuk' }));

        expect(screen.getByText(/Nomor telepon harus 10–15 digit/)).toBeInTheDocument();
        expect(router.visit).not.toHaveBeenCalled();
        expect(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY)).toBeNull();
    });

    it('strips non-digits as the phone is typed', () => {
        render(<Identitas table={table} />);

        const phone = screen.getByLabelText(/Nomor Telepon/);
        fireEvent.change(phone, { target: { value: '0812-abc-345' } });

        expect(phone).toHaveValue('0812345');
    });
});
