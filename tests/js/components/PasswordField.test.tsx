import { describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import PasswordField from '@/Components/Shared/PasswordField';

describe('PasswordField', () => {
    it('toggles visibility without remounting the input', async () => {
        const user = userEvent.setup();

        render(<PasswordField id="password" value="rahasia" onChange={vi.fn()} />);

        const input = screen.getByLabelText('Kata Sandi');
        const toggle = screen.getByRole('button', { name: 'Show password' });

        expect(input).toHaveAttribute('type', 'password');
        expect(input).toHaveValue('rahasia');
        expect(toggle).toHaveAttribute('aria-pressed', 'false');
        expect(toggle).toHaveAttribute('aria-controls', 'password');

        await user.click(toggle);

        expect(screen.getByLabelText('Kata Sandi')).toBe(input);
        expect(input).toHaveAttribute('type', 'text');
        expect(screen.getByRole('button', { name: 'Hide password' })).toHaveAttribute('aria-pressed', 'true');

        await user.click(screen.getByRole('button', { name: 'Hide password' }));

        expect(input).toHaveAttribute('type', 'password');
        expect(screen.getByRole('button', { name: 'Show password' })).toHaveAttribute('aria-pressed', 'false');
    });

    it('exposes semantic layout classes for the wrapper, input and toggle', () => {
        const { container } = render(<PasswordField id="password" value="" onChange={vi.fn()} />);

        const wrapper = container.querySelector('.password-field');
        const input = screen.getByLabelText('Kata Sandi');
        const toggle = screen.getByRole('button', { name: 'Show password' });

        expect(wrapper).not.toBeNull();
        expect(wrapper).toContainElement(input);
        expect(wrapper).toContainElement(toggle);
        expect(input).toHaveClass('password-field__input');
        expect(toggle).toHaveClass('password-field__toggle');
    });

    it('forwards value changes to the caller', () => {
        const onChange = vi.fn();
        render(<PasswordField id="password" value="" onChange={onChange} placeholder="Masukkan kata sandi" />);

        fireEvent.change(screen.getByPlaceholderText('Masukkan kata sandi'), {
            target: { value: 'kata-sandi-baru' },
        });

        expect(onChange).toHaveBeenCalledTimes(1);
    });

    it('wires the error message to the input', () => {
        render(<PasswordField id="password" value="" onChange={vi.fn()} error="Kata sandi salah" />);

        const input = screen.getByLabelText('Kata Sandi');
        const error = screen.getByText('Kata sandi salah');

        expect(input).toHaveAttribute('aria-invalid', 'true');
        expect(input).toHaveAttribute('aria-describedby', error.id);
        expect(error).toHaveClass('ds-error');
    });

    it('disables both the input and the visibility toggle', () => {
        render(<PasswordField id="password" value="" onChange={vi.fn()} disabled />);

        expect(screen.getByLabelText('Kata Sandi')).toBeDisabled();
        expect(screen.getByRole('button', { name: 'Show password' })).toBeDisabled();
    });
});
