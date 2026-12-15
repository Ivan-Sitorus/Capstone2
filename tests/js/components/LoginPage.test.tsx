import type { ComponentType } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';

const formState = vi.hoisted(() => ({
    data: { email: '', password: '' },
    setData: vi.fn(),
    post: vi.fn(),
    processing: false,
    errors: {} as { email?: string; password?: string },
}));

vi.mock('@inertiajs/react', () => ({
    useForm: () => formState,
}));

import LoginPage, { type LoginPageProps } from '@/Components/Shared/LoginPage';

const Icon: ComponentType<{ className?: string; size?: number | string }> = () => <svg data-testid="login-icon" />;

function renderLoginPage(overrides: Partial<LoginPageProps> = {}) {
    return render(
        <LoginPage
            action="/kasir/login"
            icon={Icon}
            title="MinePOS"
            subtitle="Masuk ke sistem Point of Sale"
            dataInterface="cashier"
            {...overrides}
        />,
    );
}

describe('LoginPage', () => {
    beforeEach(() => {
        formState.data = { email: '', password: '' };
        formState.processing = false;
        formState.errors = {};
    });

    it('renders the shared login shell and posts to the provided action', () => {
        const { container } = renderLoginPage();

        expect(screen.getByRole('heading', { name: 'MinePOS' })).toBeInTheDocument();
        expect(screen.getByText('Masuk ke sistem Point of Sale')).toBeInTheDocument();
        expect(screen.getByLabelText('Email')).toBeInTheDocument();
        expect(screen.getByLabelText('Kata Sandi')).toBeInTheDocument();
        expect(container.querySelector('[data-interface="cashier"]')).toBeInTheDocument();
        expect(container.querySelector('.app-shell__backdrop')).not.toBeInTheDocument();
        expect(screen.getByTestId('login-icon')).toBeInTheDocument();

        fireEvent.submit(container.querySelector('form') as HTMLFormElement);

        expect(formState.post).toHaveBeenCalledWith('/kasir/login');
    });

    it('renders the customer backdrop for non-cashier interfaces', () => {
        const { container, unmount } = renderLoginPage({ dataInterface: 'customer' });

        expect(container.querySelector('.app-shell__backdrop')).toBeInTheDocument();

        unmount();

        const { container: withoutInterface } = renderLoginPage({ dataInterface: undefined });

        expect(withoutInterface.querySelector('.app-shell__backdrop')).toBeInTheDocument();
        expect(withoutInterface.querySelector('[data-interface]')).not.toBeInTheDocument();
    });

    it('forwards field edits through setData', () => {
        renderLoginPage();

        fireEvent.change(screen.getByLabelText('Email'), { target: { value: 'kasir@minepos.com' } });
        fireEvent.change(screen.getByLabelText('Kata Sandi'), { target: { value: 'rahasia' } });

        expect(formState.setData).toHaveBeenNthCalledWith(1, 'email', 'kasir@minepos.com');
        expect(formState.setData).toHaveBeenNthCalledWith(2, 'password', 'rahasia');
    });

    it('renders server validation errors next to their fields', () => {
        formState.errors = { email: 'Email tidak valid', password: 'Kata sandi salah' };
        renderLoginPage();

        expect(screen.getByText('Email tidak valid')).toHaveAttribute('role', 'alert');
        expect(screen.getByText('Kata sandi salah')).toHaveAttribute('role', 'alert');
        expect(screen.getByLabelText('Email')).toHaveAttribute('aria-invalid', 'true');
        expect(screen.getByLabelText('Kata Sandi')).toHaveAttribute('aria-invalid', 'true');
    });

    it('disables submit and shows progress while processing', () => {
        formState.processing = true;
        renderLoginPage();

        const button = screen.getByRole('button', { name: 'Memproses...' });
        expect(button).toBeDisabled();
        expect(screen.queryByRole('button', { name: 'Masuk' })).not.toBeInTheDocument();
    });
});
