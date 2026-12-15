import { describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';
import { Badge, Button, Card, IconButton, Input, MoneyText, QuantityStepper } from '@/Components/ui/ds';

describe('Button', () => {
    it('renders a native button with the default variant and type', () => {
        render(<Button>Simpan</Button>);

        const button = screen.getByRole('button', { name: 'Simpan' });
        expect(button).toHaveAttribute('type', 'button');
        expect(button).toHaveAttribute('data-variant', 'primary');
        expect(button).toHaveAttribute('data-size', 'md');
        expect(button).not.toHaveAttribute('data-block');
    });

    it('passes variant, size, block, and submit type through', () => {
        render(
            <Button type="submit" variant="danger" size="lg" block>
                Hapus
            </Button>,
        );

        const button = screen.getByRole('button', { name: 'Hapus' });
        expect(button).toHaveAttribute('type', 'submit');
        expect(button).toHaveAttribute('data-variant', 'danger');
        expect(button).toHaveAttribute('data-size', 'lg');
        expect(button).toHaveAttribute('data-block', 'true');
    });

    it('renders polymorphically as a link without a button type', () => {
        render(
            <Button as="a" href="/kasir" variant="secondary">
                Buka kasir
            </Button>,
        );

        const link = screen.getByRole('link', { name: 'Buka kasir' });
        expect(link).toHaveAttribute('href', '/kasir');
        expect(link).not.toHaveAttribute('type');
        expect(link).toHaveAttribute('data-variant', 'secondary');
    });
});

describe('Card', () => {
    it('renders tone and padding attributes', () => {
        render(
            <Card as="section" aria-label="Ringkasan" tone="glass" padding="lg">
                Isi
            </Card>,
        );

        const card = screen.getByRole('region', { name: 'Ringkasan' });
        expect(card.tagName).toBe('SECTION');
        expect(card).toHaveClass('ds-card');
        expect(card).toHaveAttribute('data-tone', 'glass');
        expect(card).toHaveAttribute('data-padding', 'lg');
    });

    it('omits data-padding when padding is none', () => {
        const { container } = render(<Card>Isi</Card>);

        const card = container.querySelector('.ds-card');
        expect(card).toHaveAttribute('data-tone', 'raised');
        expect(card).not.toHaveAttribute('data-padding');
    });
});

describe('Input', () => {
    it('links the label, error, and aria attributes', () => {
        render(<Input label="Email" error="Email wajib diisi" hint="Pakai email aktif" required />);

        const input = screen.getByLabelText(/Email/);
        const error = screen.getByText('Email wajib diisi');

        expect(input).toBeRequired();
        expect(input).toHaveAttribute('aria-invalid', 'true');
        expect(input.getAttribute('aria-describedby')?.split(' ')).toContain(error.id);
        expect(error).toHaveClass('ds-error');
        expect(screen.queryByText('Pakai email aktif')).not.toBeInTheDocument();
    });

    it('links a hint when there is no error', () => {
        render(<Input label="Nama" hint="Nama tampilan" />);

        const input = screen.getByLabelText('Nama');
        const hint = screen.getByText('Nama tampilan');

        expect(input).not.toHaveAttribute('aria-invalid');
        expect(input).toHaveAttribute('aria-describedby', hint.id);
        expect(hint).toHaveClass('ds-hint');
    });

    it('keeps a caller-supplied id', () => {
        render(<Input id="email" label="Email" />);

        expect(screen.getByLabelText('Email')).toHaveAttribute('id', 'email');
    });
});

describe('Badge', () => {
    it('maps order status to a tone and shows the status dot by default', () => {
        const { container } = render(<Badge status="ready">Siap</Badge>);

        const badge = screen.getByText('Siap');
        expect(badge).toHaveAttribute('data-tone', 'success');
        expect(badge).toHaveAttribute('data-variant', 'soft');
        expect(container.querySelector('.ds-badge__dot')).toBeInTheDocument();
    });

    it('maps submitted to warning', () => {
        render(<Badge status="submitted">Menunggu Kasir</Badge>);

        expect(screen.getByText('Menunggu Kasir')).toHaveAttribute('data-tone', 'warning');
    });

    it('lets an explicit tone override the status mapping', () => {
        render(
            <Badge status="cancelled" tone="brand" variant="solid" dot={false}>
                Dibatalkan
            </Badge>,
        );

        const badge = screen.getByText('Dibatalkan');
        expect(badge).toHaveAttribute('data-tone', 'brand');
        expect(badge).toHaveAttribute('data-variant', 'solid');
        expect(badge.querySelector('.ds-badge__dot')).not.toBeInTheDocument();
    });

    it('falls back to neutral without a status or tone', () => {
        render(<Badge>Umum</Badge>);

        expect(screen.getByText('Umum')).toHaveAttribute('data-tone', 'neutral');
    });
});

describe('MoneyText', () => {
    it('formats numeric and string amounts as rupiah', () => {
        render(
            <>
                <MoneyText value={45000} />
                <MoneyText value="-1500" />
            </>,
        );

        expect(screen.getByText('Rp45.000')).toHaveClass('ds-money');
        expect(screen.getByText('-Rp1.500')).toBeInTheDocument();
    });
});

describe('IconButton', () => {
    it('exposes the required accessible label', () => {
        render(<IconButton label="Tutup dialog">×</IconButton>);

        const button = screen.getByRole('button', { name: 'Tutup dialog' });
        expect(button).toHaveAttribute('type', 'button');
        expect(button).toHaveAttribute('title', 'Tutup dialog');
    });
});

describe('QuantityStepper', () => {
    it('renders the current value and fires the increment/decrement handlers', () => {
        const onIncrement = vi.fn();
        const onDecrement = vi.fn();
        render(<QuantityStepper value={2} onIncrement={onIncrement} onDecrement={onDecrement} min={1} max={3} />);

        expect(screen.getByRole('group', { name: 'Jumlah: 2' })).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Tambah Jumlah' }));
        fireEvent.click(screen.getByRole('button', { name: 'Kurangi Jumlah' }));

        expect(onIncrement).toHaveBeenCalledTimes(1);
        expect(onDecrement).toHaveBeenCalledTimes(1);
    });

    it('disables increment at the maximum and decrement at the minimum', () => {
        const { rerender } = render(<QuantityStepper value={3} onIncrement={vi.fn()} onDecrement={vi.fn()} max={3} />);

        expect(screen.getByRole('button', { name: 'Tambah Jumlah' })).toBeDisabled();

        rerender(<QuantityStepper value={1} onIncrement={vi.fn()} onDecrement={vi.fn()} min={1} />);

        expect(screen.getByRole('button', { name: 'Kurangi Jumlah' })).toBeDisabled();
    });
});
