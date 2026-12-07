import { describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen } from '@testing-library/react';
import CafeLogo from '@/Components/Common/CafeLogo';
import CurrencyInput from '@/Components/Common/CurrencyInput';
import Money from '@/Components/Common/Money';
import NavCountBadge from '@/Components/Common/NavCountBadge';
import SearchBox from '@/Components/Common/SearchBox';
import StatusText from '@/Components/Common/StatusText';
import { BLUE_DARK, SLATE_700 } from '@/theme';

describe('CafeLogo', () => {
    it('renders an uploaded logo directly with its dimensions and class', () => {
        const { container } = render(
            <CafeLogo src="https://cdn.example.test/logo.webp" alt="Kopi Kita" size={40} className="brand-logo" />,
        );

        const img = screen.getByRole('img', { name: 'Kopi Kita' });
        expect(img).toHaveAttribute('src', 'https://cdn.example.test/logo.webp');
        expect(img).toHaveAttribute('width', '40');
        expect(img).toHaveAttribute('height', '40');
        expect(img).toHaveClass('brand-logo');
        expect(container.querySelector('picture')).not.toBeInTheDocument();
    });

    it('falls back to the responsive bundled logo when no upload exists', () => {
        const { container } = render(<CafeLogo />);

        const picture = container.querySelector('picture');
        expect(picture).toBeInTheDocument();
        expect(picture?.style.display).toBe('contents');

        const sources = container.querySelectorAll('source');
        expect(Array.from(sources).map((source) => source.getAttribute('type'))).toEqual(['image/avif', 'image/webp']);
        expect(sources[0]).toHaveAttribute('sizes', '96px');
        expect(sources[0]?.getAttribute('srcset')).toContain('/images/logo-96.avif 96w');

        const img = screen.getByRole('img', { name: 'MinePOS' });
        expect(img).toHaveAttribute('src', '/images/logo.jpg');
        expect(img.getAttribute('srcset')).toContain('/images/logo-288.jpg 288w');
    });

    it('rejects a non-positive size in favour of the 96px default', () => {
        render(<CafeLogo src="/custom.png" size={0} />);

        const img = screen.getByRole('img', { name: 'MinePOS' });
        expect(img).toHaveAttribute('width', '96');
        expect(img).toHaveAttribute('height', '96');
    });
});

describe('NavCountBadge', () => {
    it('renders the real count and caps it at the maximum', () => {
        const { rerender } = render(<NavCountBadge count={3} />);
        expect(screen.getByText('3')).toHaveAttribute('aria-hidden', 'true');

        rerender(<NavCountBadge count={12} />);
        expect(screen.getByText('9+')).toBeInTheDocument();

        rerender(<NavCountBadge count={12} max={99} />);
        expect(screen.getByText('12')).toBeInTheDocument();
    });

    it('coerces unusable counts to zero and merges the caller class', () => {
        const { rerender } = render(<NavCountBadge count={Number.NaN} className="nav-badge" />);
        const badge = screen.getByText('0');
        expect(badge).toHaveClass('nav-count-badge', 'nav-badge');

        rerender(<NavCountBadge count={4} max={0} />);
        expect(screen.getByText('4')).toBeInTheDocument();
    });
});

describe('SearchBox', () => {
    it('emits every change and clears through the same handler', () => {
        const onChange = vi.fn();
        const { rerender } = render(<SearchBox value="kopi" onChange={onChange} label="Cari menu" />);

        const input = screen.getByLabelText('Cari menu');
        expect(input).toHaveValue('kopi');

        fireEvent.change(input, { target: { value: 'teh' } });
        expect(onChange).toHaveBeenCalledWith('teh');

        fireEvent.click(screen.getByRole('button', { name: 'Hapus pencarian' }));
        expect(onChange).toHaveBeenLastCalledWith('');

        rerender(<SearchBox value="" onChange={onChange} label="Cari menu" />);
        expect(screen.queryByRole('button', { name: 'Hapus pencarian' })).not.toBeInTheDocument();
    });

    it('uses the brand skin and can hide the clear control', () => {
        const { container } = render(
            <SearchBox
                variant="brand"
                value="kopi"
                onChange={vi.fn()}
                placeholder="Cari menu favoritmu..."
                label="Cari menu"
                clearable={false}
                className="hero-search"
            />,
        );

        const wrapper = container.querySelector('.ds-searchbox');
        expect(wrapper).toHaveClass('hero-search');
        expect(wrapper?.querySelector('.ds-sr-only')).toHaveTextContent('Cari menu');
        expect(container.querySelector('input')).toHaveAttribute('placeholder', 'Cari menu favoritmu...');
        expect(screen.queryByRole('button', { name: 'Hapus pencarian' })).not.toBeInTheDocument();
    });

    it('defaults the accessible label to the placeholder and keeps a caller id', () => {
        render(<SearchBox value="" onChange={vi.fn()} id="menu-search" placeholder="Cari..." />);

        expect(screen.getByLabelText('Cari...')).toHaveAttribute('id', 'menu-search');
    });
});

describe('CurrencyInput', () => {
    it('renders a grouped value and parses typed digits into an integer', () => {
        const onChange = vi.fn();
        render(<CurrencyInput value={45000} onChange={onChange} aria-label="Nominal" />);

        const input = screen.getByLabelText('Nominal');
        expect(input).toHaveValue('45.000');
        expect(input).toHaveAttribute('inputmode', 'numeric');

        fireEvent.change(input, { target: { value: 'Rp 12.345' } });
        expect(onChange).toHaveBeenLastCalledWith(12345);

        fireEvent.change(input, { target: { value: '12abc3' } });
        expect(onChange).toHaveBeenLastCalledWith(123);
    });

    it('keeps blank and non-positive values blank and works without a handler', () => {
        const { rerender } = render(<CurrencyInput value="" aria-label="Nominal" />);
        expect(screen.getByLabelText('Nominal')).toHaveValue('');

        rerender(<CurrencyInput value={-500} aria-label="Nominal" />);
        expect(screen.getByLabelText('Nominal')).toHaveValue('');
    });
});

describe('Money', () => {
    it('formats rupiah and forwards the className', () => {
        render(<Money value={125000} className="total" />);

        expect(screen.getByText('Rp125.000')).toHaveClass('total');
    });
});

function cssColor(value: string): string {
    const probe = document.createElement('span');
    probe.style.color = value;
    return probe.style.color;
}

describe('StatusText', () => {
    it('maps a tone to the palette colour and keeps the caller style last', () => {
        render(
            <StatusText tone="info" className="status" style={{ fontWeight: 700 }}>
                Diproses
            </StatusText>,
        );

        const label = screen.getByText('Diproses');
        expect(label).toHaveClass('status');
        expect(label.style.color).toBe(cssColor(BLUE_DARK));
        expect(label.style.fontWeight).toBe('700');
    });

    it('falls back to the neutral slate colour', () => {
        render(<StatusText tone={'tidak-ada' as never}>Umum</StatusText>);

        expect(screen.getByText('Umum').style.color).toBe(cssColor(SLATE_700));
    });
});
