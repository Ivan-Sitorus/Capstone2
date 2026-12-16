import { describe, expect, it, vi } from 'vitest';
import { fireEvent, render, screen, within } from '@testing-library/react';
import CartItemRow from '@/features/customer/components/CartItemRow';
import type { CartItem } from '@/features/customer/types';

function item(overrides: Partial<CartItem> = {}): CartItem {
    return {
        menuId: 7,
        name: 'Kopi Susu',
        price: 18000,
        discountedPrice: 15000,
        quantity: 1,
        image: '/images/kopi-susu.webp',
        availableServings: 5,
        isAvailable: true,
        ...overrides,
    };
}

function renderRow(
    row: CartItem,
    options: {
        discountAccess?: boolean;
        maxItemQuantity?: number;
        loading?: boolean;
    } = {},
) {
    const onIncrement = vi.fn();
    const onDecrement = vi.fn();

    const utils = render(
        <CartItemRow
            item={row}
            discountAccess={options.discountAccess ?? true}
            maxItemQuantity={options.maxItemQuantity ?? 10}
            loading={options.loading ?? false}
            onIncrement={onIncrement}
            onDecrement={onDecrement}
        />,
    );

    return { ...utils, onIncrement, onDecrement, article: utils.container.querySelector('.cart-item') as HTMLElement };
}

function pricingOrder(article: HTMLElement): string[] {
    return Array.from(article.querySelectorAll('.cart-item__pricing > *')).map((node) => {
        if (node.classList.contains('cart-item__subtotal')) return 'subtotal';
        if (node.classList.contains('cart-item__meta')) return 'meta';
        if (node.classList.contains('cart-item__original')) return 'original';
        return 'other';
    });
}

describe('CartItemRow', () => {
    it('shows the bold effective price before the struck original price once at quantity 1', () => {
        const { article } = renderRow(item());

        const original = article.querySelector('.cart-item__original');
        expect(original).toHaveTextContent('Rp18.000');

        expect(article.querySelector('.cart-item__meta')).toBeNull();
        expect(article.querySelectorAll('.cart-item__subtotal')).toHaveLength(1);
        expect(pricingOrder(article)).toEqual(['subtotal', 'original']);

        const subtotal = article.querySelector('.cart-item__subtotal') as HTMLElement;
        expect(subtotal).toHaveTextContent('Rp15.000');
        expect(subtotal).toHaveClass('type-price', 'type-price--strong');
        expect(subtotal.querySelector('.ds-money')).toBeInTheDocument();
        expect(within(article).getAllByText('Rp15.000')).toHaveLength(1);
        expect(article).not.toHaveTextContent('× 1');
    });

    it('shows subtotal, unit × quantity meta, then the struck original price at quantity 2', () => {
        const { article } = renderRow(item({ quantity: 2 }));

        expect(article.querySelector('.cart-item__original')).toHaveTextContent('Rp18.000');
        expect(article.querySelector('.cart-item__meta')).toHaveTextContent('Rp15.000 × 2');
        expect(article.querySelector('.cart-item__subtotal')).toHaveTextContent('Rp30.000');
        expect(pricingOrder(article)).toEqual(['subtotal', 'meta', 'original']);
        expect(within(article).getAllByText('Rp30.000')).toHaveLength(1);
    });

    it('shows a single bold price for a non-discounted quantity 1 item', () => {
        const { article } = renderRow(item({ discountedPrice: null }), { discountAccess: false });

        expect(article.querySelector('.cart-item__original')).toBeNull();
        expect(article.querySelector('.cart-item__meta')).toBeNull();
        expect(article.querySelectorAll('.cart-item__subtotal')).toHaveLength(1);
        expect(article.querySelector('.cart-item__subtotal')).toHaveTextContent('Rp18.000');
        expect(pricingOrder(article)).toEqual(['subtotal']);
        expect(within(article).getAllByText('Rp18.000')).toHaveLength(1);
        expect(article).not.toHaveTextContent('× 1');
    });

    it('shows subtotal then unit × quantity meta for a non-discounted quantity 2 item', () => {
        const { article } = renderRow(item({ discountedPrice: null, quantity: 2 }), { discountAccess: false });

        expect(article.querySelector('.cart-item__original')).toBeNull();
        expect(article.querySelector('.cart-item__meta')).toHaveTextContent('Rp18.000 × 2');
        expect(article.querySelector('.cart-item__subtotal')).toHaveTextContent('Rp36.000');
        expect(pricingOrder(article)).toEqual(['subtotal', 'meta']);
    });

    it('keeps stepper labels, quantity, hint, and increment/decrement actions', () => {
        const { article, onIncrement, onDecrement, rerender } = renderRow(item({ quantity: 1 }));

        const group = screen.getByRole('group', { name: 'Jumlah Kopi Susu: 1' });
        expect(within(group).getByText('1')).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Tambah Kopi Susu' }));
        expect(onIncrement).toHaveBeenCalledWith(expect.objectContaining({ menuId: 7, quantity: 1 }));

        fireEvent.click(screen.getByRole('button', { name: 'Hapus Kopi Susu' }));
        expect(onDecrement).toHaveBeenCalledWith(expect.objectContaining({ menuId: 7, quantity: 1 }));
        expect(within(article).queryByRole('button', { name: 'Kurangi Kopi Susu' })).not.toBeInTheDocument();

        rerender(
            <CartItemRow
                item={item({
                    quantity: 5,
                    availableServings: 2,
                    isAvailable: true,
                })}
                discountAccess
                maxItemQuantity={10}
                loading={false}
                onIncrement={onIncrement}
                onDecrement={onDecrement}
            />,
        );

        expect(screen.getByRole('group', { name: 'Jumlah Kopi Susu: 5' })).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Kurangi Kopi Susu' })).toBeInTheDocument();

        fireEvent.click(screen.getByRole('button', { name: 'Kurangi Kopi Susu' }));
        expect(onDecrement).toHaveBeenLastCalledWith(expect.objectContaining({ quantity: 5 }));

        const hint = screen.getByRole('status');
        expect(hint).toHaveClass('cart-item__hint');
        expect(hint).toHaveAttribute('data-tone', 'danger');
        expect(hint).toHaveTextContent(/Stok tersisa 2/);
    });
});
