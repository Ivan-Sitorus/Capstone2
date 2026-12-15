import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';

const formState = vi.hoisted(() => ({
    data: { email: '', password: '' },
    setData: vi.fn(),
    post: vi.fn(),
    processing: false,
    errors: {} as { email?: string; password?: string },
}));

const routeMock = vi.hoisted(() =>
    vi.fn((name: string) => (name === 'kasir.login.attempt' ? '/kasir/login' : '/tidak-dikenal')),
);

vi.mock('@inertiajs/react', () => ({
    useForm: () => formState,
}));

import Login from '@/Pages/Auth/Login';

describe('Login route wrapper', () => {
    beforeEach(() => {
        formState.data = { email: '', password: '' };
        formState.processing = false;
        formState.errors = {};
        routeMock.mockImplementation((name: string) =>
            name === 'kasir.login.attempt' ? '/kasir/login' : '/tidak-dikenal',
        );
        vi.stubGlobal('route', routeMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('resolves the cashier login route and passes it to the shared page', () => {
        const { container } = render(<Login />);

        expect(routeMock).toHaveBeenCalledWith('kasir.login.attempt');
        expect(screen.getByRole('heading', { name: 'MinePOS' })).toBeInTheDocument();
        expect(screen.getByText('Masuk ke sistem Point of Sale')).toBeInTheDocument();
        expect(container.querySelector('[data-interface="cashier"]')).toBeInTheDocument();
        expect(container.querySelector('.app-shell__backdrop')).not.toBeInTheDocument();

        fireEvent.submit(container.querySelector('form') as HTMLFormElement);

        expect(formState.post).toHaveBeenCalledWith('/kasir/login');
    });

    it('posts to whatever the route helper resolves', () => {
        routeMock.mockReturnValue('/kasir/login-alt');
        const { container } = render(<Login />);

        fireEvent.submit(container.querySelector('form') as HTMLFormElement);

        expect(formState.post).toHaveBeenCalledWith('/kasir/login-alt');
    });
});
