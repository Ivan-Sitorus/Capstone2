import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

const axiosMock = vi.hoisted(() => ({
    post: vi.fn(),
}));

vi.mock('axios', () => ({
    default: axiosMock,
}));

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
    vi.fn((name: string, params?: { meja?: string }) =>
        params?.meja ? `/route/${name}/${params.meja}` : `/route/${name}`,
    ),
);

import { router } from '@inertiajs/react';
import Identitas from '@/features/customer/pages/Identity';
import { CUSTOMER_SESSION_KEY } from '@/features/customer/lib/customerSession';
import useCartStore from '@/features/customer/store/cartStore';
import type { CustomerIdentity } from '@/types/shared';

const table = { short_code: 'T01', table_number: '5' };

const serverCustomer: CustomerIdentity = {
    name: 'Sari',
    phone: '081211112222',
    has_discount_access: true,
    has_identity: true,
    table_code: 'T01',
    table_number: '5',
};

const SYNC_CONFIG = expect.objectContaining({
    headers: expect.objectContaining({ Accept: 'application/json' }),
    withCredentials: true,
    withXSRFToken: true,
});

function storedSession(): Record<string, unknown> | null {
    const raw = window.sessionStorage.getItem(CUSTOMER_SESSION_KEY);
    return raw ? JSON.parse(raw) : null;
}

function seedCache(overrides: Record<string, unknown> = {}): void {
    window.sessionStorage.setItem(
        CUSTOMER_SESSION_KEY,
        JSON.stringify({
            name: 'Budi',
            phone: '081200000000',
            hasDiscountAccess: true,
            tableCode: 'T01',
            tableNumber: '5',
            ...overrides,
        }),
    );
}

describe('Customer Identity page', () => {
    beforeEach(() => {
        window.sessionStorage.clear();
        useCartStore.setState({ items: [], tableCode: null, hydrated: false });
        vi.mocked(router.visit).mockClear();
        routeMock.mockClear();
        axiosMock.post.mockReset();
        axiosMock.post.mockResolvedValue({ data: { message: 'Identitas tersimpan.' } });
        vi.stubGlobal('route', routeMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('shows the scan-QR state without a table', () => {
        render(<Identitas table={null} />);

        expect(screen.getByText('Scan QR Meja')).toBeInTheDocument();
        expect(screen.getByText(/Silakan scan QR code/)).toBeInTheDocument();
        expect(screen.queryByLabelText(/^Nama/)).not.toBeInTheDocument();
        expect(router.visit).not.toHaveBeenCalled();
        expect(axiosMock.post).not.toHaveBeenCalled();
    });

    it('skips the form when the server identity already matches the table', () => {
        render(<Identitas table={table} customer={serverCustomer} />);

        expect(routeMock).toHaveBeenCalledWith('customer.menu', { meja: 'T01' });
        expect(router.visit).toHaveBeenCalledWith('/route/customer.menu/T01', { replace: true });
        expect(axiosMock.post).not.toHaveBeenCalled();
    });

    it('shows the form when the server identity belongs to another table', () => {
        render(<Identitas table={table} customer={{ ...serverCustomer, table_code: 'T02' }} />);

        expect(screen.getByRole('heading', { name: 'Meja 5' })).toBeInTheDocument();
        expect(router.visit).not.toHaveBeenCalled();
        expect(axiosMock.post).not.toHaveBeenCalled();
    });

    it('keeps the table intro and form inside the same identity card', () => {
        const { container } = render(<Identitas table={table} />);

        const card = container.querySelector<HTMLElement>('.identity-card');
        const intros = container.querySelectorAll<HTMLElement>('.identity-intro');
        const heading = screen.getByRole('heading', { name: 'Meja 5' });
        const introText = screen.getByText('Selamat datang! Lengkapi data diri untuk mulai memesan.');

        expect(card).not.toBeNull();
        expect(intros).toHaveLength(1);
        expect(card).toContainElement(intros[0]);
        expect(intros[0]).toContainElement(heading);
        expect(intros[0]).toContainElement(introText);
        expect(intros[0].firstElementChild).toBe(heading);
        expect(screen.queryByText('Meja', { exact: true })).not.toBeInTheDocument();
        expect(card).toContainElement(screen.getByLabelText(/^Nama/));
        expect(card).toContainElement(screen.getByLabelText(/Nomor Telepon/));
        expect(card).toContainElement(screen.getByRole('checkbox'));
        expect(card).toContainElement(screen.getByRole('button', { name: 'Masuk' }));
    });

    it('auto-syncs a matching cached session to the server then navigates to the menu', async () => {
        seedCache();

        render(<Identitas table={table} />);

        await waitFor(() => {
            expect(router.visit).toHaveBeenCalledWith('/route/customer.menu/T01');
        });

        expect(axiosMock.post).toHaveBeenCalledWith(
            '/route/customer.identity.submit',
            {
                customer_name: 'Budi',
                phone: '081200000000',
                meja: 'T01',
                has_discount_access: true,
            },
            SYNC_CONFIG,
        );
        expect(storedSession()).toEqual({
            name: 'Budi',
            phone: '081200000000',
            hasDiscountAccess: true,
            tableCode: 'T01',
            tableNumber: '5',
        });
        expect(routeMock).toHaveBeenCalledWith('customer.menu', { meja: 'T01' });
    });

    it('disables the form while auto-sync is loading and navigates after it resolves', async () => {
        let resolvePost!: (value: { data: { message: string } }) => void;
        const pending = new Promise<{ data: { message: string } }>((resolve) => {
            resolvePost = resolve;
        });
        axiosMock.post.mockReturnValueOnce(pending);
        seedCache();

        render(<Identitas table={table} />);

        expect(screen.getByRole('button', { name: 'Memproses...' })).toBeDisabled();
        expect(screen.getByLabelText(/^Nama/)).toBeDisabled();
        expect(screen.getByLabelText(/Nomor Telepon/)).toBeDisabled();
        expect(router.visit).not.toHaveBeenCalled();

        await act(async () => {
            resolvePost({ data: { message: 'Identitas tersimpan.' } });
            await Promise.resolve();
        });

        await waitFor(() => {
            expect(router.visit).toHaveBeenCalledWith('/route/customer.menu/T01');
        });
    });

    it('falls back to the prefilled form with an error when auto-sync fails', async () => {
        axiosMock.post.mockRejectedValueOnce({ response: { data: { message: 'Server sibuk' } } });
        seedCache();

        render(<Identitas table={table} />);

        const alert = await screen.findByRole('alert');
        expect(alert).toHaveTextContent('Server sibuk');
        expect(router.visit).not.toHaveBeenCalled();
        expect(screen.getByLabelText(/^Nama/)).toHaveValue('Budi');
        expect(screen.getByLabelText(/Nomor Telepon/)).toHaveValue('081200000000');
        expect(screen.getByRole('checkbox')).toBeChecked();
        expect(screen.getByRole('button', { name: 'Masuk' })).toBeEnabled();

        axiosMock.post.mockResolvedValueOnce({ data: { message: 'Identitas tersimpan.' } });
        fireEvent.click(screen.getByRole('button', { name: 'Masuk' }));

        await waitFor(() => {
            expect(router.visit).toHaveBeenCalledWith('/route/customer.menu/T01');
        });
        expect(axiosMock.post).toHaveBeenCalledTimes(2);
    });

    it('uses the fallback message when auto-sync fails without a server message', async () => {
        axiosMock.post.mockRejectedValueOnce(new Error('network down'));
        seedCache();

        render(<Identitas table={table} />);

        const alert = await screen.findByRole('alert');
        expect(alert).toHaveTextContent('Gagal menyimpan identitas. Periksa koneksi lalu coba lagi.');
        expect(router.visit).not.toHaveBeenCalled();
    });

    it('does not auto-skip an old cache with an empty phone and prefills the required form', async () => {
        seedCache({ phone: '' });

        render(<Identitas table={table} />);

        expect(screen.getByRole('heading', { name: 'Meja 5' })).toBeInTheDocument();
        expect(screen.getByLabelText(/^Nama/)).toHaveValue('Budi');
        expect(screen.getByLabelText(/Nomor Telepon/)).toHaveValue('');
        expect(screen.getByRole('checkbox')).toBeChecked();
        expect(router.visit).not.toHaveBeenCalled();
        expect(axiosMock.post).not.toHaveBeenCalled();

        fireEvent.click(screen.getByRole('button', { name: 'Masuk' }));
        expect(screen.getByText(/Nomor telepon harus 10–15 digit/)).toBeInTheDocument();
        expect(axiosMock.post).not.toHaveBeenCalled();

        fireEvent.change(screen.getByLabelText(/Nomor Telepon/), { target: { value: '081234567890' } });
        fireEvent.click(screen.getByRole('button', { name: 'Masuk' }));

        await waitFor(() => {
            expect(router.visit).toHaveBeenCalledWith('/route/customer.menu/T01');
        });
    });

    it('auto-syncs a whitespace-padded cached session with trimmed payload', async () => {
        seedCache({ name: '  Budi  ', phone: ' 081200000000 ', tableCode: ' T01 ', tableNumber: ' 5 ' });

        render(<Identitas table={table} />);

        await waitFor(() => {
            expect(router.visit).toHaveBeenCalledWith('/route/customer.menu/T01');
        });

        expect(axiosMock.post).toHaveBeenCalledWith(
            '/route/customer.identity.submit',
            {
                customer_name: 'Budi',
                phone: '081200000000',
                meja: 'T01',
                has_discount_access: true,
            },
            SYNC_CONFIG,
        );
        expect(storedSession()).toEqual({
            name: 'Budi',
            phone: '081200000000',
            hasDiscountAccess: true,
            tableCode: 'T01',
            tableNumber: '5',
        });
    });

    it('does not auto-sync a cache with a whitespace-only name and prefills the form', () => {
        seedCache({ name: '   ' });

        render(<Identitas table={table} />);

        expect(router.visit).not.toHaveBeenCalled();
        expect(axiosMock.post).not.toHaveBeenCalled();
        expect(screen.getByRole('heading', { name: 'Meja 5' })).toBeInTheDocument();
        expect(screen.getByLabelText(/^Nama/)).toHaveValue('');
        expect(screen.getByLabelText(/Nomor Telepon/)).toHaveValue('081200000000');
    });

    it('does not skip when the stored session belongs to another table', () => {
        seedCache({ tableCode: 'T02' });

        render(<Identitas table={table} />);

        expect(router.visit).not.toHaveBeenCalled();
        expect(axiosMock.post).not.toHaveBeenCalled();
        expect(screen.getByRole('heading', { name: 'Meja 5' })).toBeInTheDocument();
        expect(screen.getByLabelText(/^Nama/)).toHaveValue('');
    });

    it('validates the name and phone before syncing and navigating', async () => {
        render(<Identitas table={table} />);

        fireEvent.change(screen.getByLabelText(/^Nama/), { target: { value: 'B' } });
        fireEvent.change(screen.getByLabelText(/Nomor Telepon/), { target: { value: '12345' } });
        fireEvent.click(screen.getByRole('button', { name: 'Masuk' }));

        expect(screen.getByText('Nama minimal 2 karakter')).toBeInTheDocument();
        expect(screen.getByText(/Nomor telepon harus 10–15 digit/)).toBeInTheDocument();
        expect(axiosMock.post).not.toHaveBeenCalled();
        expect(router.visit).not.toHaveBeenCalled();

        fireEvent.change(screen.getByLabelText(/^Nama/), { target: { value: 'Budi' } });
        fireEvent.change(screen.getByLabelText(/Nomor Telepon/), { target: { value: '081234567890' } });
        fireEvent.click(screen.getByRole('button', { name: 'Masuk' }));

        await waitFor(() => {
            expect(router.visit).toHaveBeenCalledWith('/route/customer.menu/T01');
        });
        expect(screen.queryByText('Nama minimal 2 karakter')).not.toBeInTheDocument();
        expect(screen.queryByText(/Nomor telepon harus 10–15 digit/)).not.toBeInTheDocument();
        expect(axiosMock.post).toHaveBeenCalledTimes(1);
    });

    it('requires a phone number before syncing', () => {
        render(<Identitas table={table} />);

        fireEvent.change(screen.getByLabelText(/^Nama/), { target: { value: 'Budi' } });
        fireEvent.click(screen.getByRole('button', { name: 'Masuk' }));

        expect(screen.getByText(/Nomor telepon harus 10–15 digit/)).toBeInTheDocument();
        expect(axiosMock.post).not.toHaveBeenCalled();
        expect(router.visit).not.toHaveBeenCalled();
        expect(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY)).toBeNull();
    });

    it('stores the trimmed session after sync and navigates to the menu', async () => {
        render(<Identitas table={table} />);

        fireEvent.change(screen.getByLabelText(/^Nama/), { target: { value: '  Budi Santoso  ' } });
        fireEvent.change(screen.getByLabelText(/Nomor Telepon/), { target: { value: '081234567890' } });
        fireEvent.click(screen.getByText('Punya akses diskon'));
        fireEvent.click(screen.getByRole('button', { name: 'Masuk' }));

        await waitFor(() => {
            expect(router.visit).toHaveBeenCalledWith('/route/customer.menu/T01');
        });

        expect(axiosMock.post).toHaveBeenCalledWith(
            '/route/customer.identity.submit',
            {
                customer_name: 'Budi Santoso',
                phone: '081234567890',
                meja: 'T01',
                has_discount_access: true,
            },
            SYNC_CONFIG,
        );
        expect(storedSession()).toEqual({
            name: 'Budi Santoso',
            phone: '081234567890',
            hasDiscountAccess: true,
            tableCode: 'T01',
            tableNumber: '5',
        });
        expect(routeMock).toHaveBeenCalledWith('customer.menu', { meja: 'T01' });
    });

    it('keeps the form disabled while a manual submit is in flight', async () => {
        let resolvePost!: (value: { data: { message: string } }) => void;
        const pending = new Promise<{ data: { message: string } }>((resolve) => {
            resolvePost = resolve;
        });
        axiosMock.post.mockReturnValueOnce(pending);

        render(<Identitas table={table} />);

        fireEvent.change(screen.getByLabelText(/^Nama/), { target: { value: 'Budi' } });
        fireEvent.change(screen.getByLabelText(/Nomor Telepon/), { target: { value: '081234567890' } });
        fireEvent.click(screen.getByRole('button', { name: 'Masuk' }));

        const loadingButton = screen.getByRole('button', { name: 'Memproses...' });
        expect(loadingButton).toBeDisabled();
        expect(screen.getByLabelText(/^Nama/)).toBeDisabled();
        expect(screen.getByLabelText(/Nomor Telepon/)).toBeDisabled();
        fireEvent.click(loadingButton);
        expect(axiosMock.post).toHaveBeenCalledTimes(1);

        await act(async () => {
            resolvePost({ data: { message: 'Identitas tersimpan.' } });
            await Promise.resolve();
        });

        await waitFor(() => {
            expect(router.visit).toHaveBeenCalledWith('/route/customer.menu/T01');
        });
    });

    it('shows a server error and re-enables the form when manual submit fails', async () => {
        axiosMock.post.mockRejectedValueOnce({ response: { data: { message: 'Nomor telepon sudah dipakai' } } });

        render(<Identitas table={table} />);

        fireEvent.change(screen.getByLabelText(/^Nama/), { target: { value: 'Budi' } });
        fireEvent.change(screen.getByLabelText(/Nomor Telepon/), { target: { value: '081234567890' } });
        fireEvent.click(screen.getByRole('button', { name: 'Masuk' }));

        const alert = await screen.findByRole('alert');
        expect(alert).toHaveTextContent('Nomor telepon sudah dipakai');
        expect(router.visit).not.toHaveBeenCalled();
        expect(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY)).toBeNull();
        expect(screen.getByRole('button', { name: 'Masuk' })).toBeEnabled();
    });

    it('submits from the keyboard after the phone is valid', async () => {
        render(<Identitas table={table} />);

        const name = screen.getByLabelText(/^Nama/);
        const phone = screen.getByLabelText(/Nomor Telepon/);
        fireEvent.change(name, { target: { value: 'Budi' } });
        fireEvent.change(phone, { target: { value: '081234567890' } });
        fireEvent.keyDown(name, { key: 'Enter' });

        await waitFor(() => {
            expect(router.visit).toHaveBeenCalledTimes(1);
        });
        expect(storedSession()).toMatchObject({ name: 'Budi', phone: '081234567890', tableCode: 'T01' });
    });

    it('rejects a phone longer than 15 digits', () => {
        render(<Identitas table={table} />);

        fireEvent.change(screen.getByLabelText(/^Nama/), { target: { value: 'Budi' } });
        fireEvent.change(screen.getByLabelText(/Nomor Telepon/), { target: { value: '0812345678901234' } });
        fireEvent.click(screen.getByRole('button', { name: 'Masuk' }));

        expect(screen.getByText(/Nomor telepon harus 10–15 digit/)).toBeInTheDocument();
        expect(axiosMock.post).not.toHaveBeenCalled();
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
