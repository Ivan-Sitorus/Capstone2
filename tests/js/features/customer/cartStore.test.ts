import { beforeEach, describe, expect, it } from 'vitest';
import useCartStore, { CART_STORAGE_KEY } from '@/features/customer/store/cartStore';
import type { Menu } from '@/types/models';

function menu(overrides: Partial<Menu> = {}): Menu {
    return {
        id: 1,
        category_id: 1,
        name: 'Kopi Susu',
        price: 18000,
        discounted_price: null,
        status: 'active',
        available_servings: 10,
        is_available: true,
        image: '/images/kopi-susu.webp',
        ...overrides,
    };
}

function persistedCart(tableCode: string | null) {
    return {
        version: 1,
        tableCode,
        items: [
            {
                menuId: 7,
                name: 'Teh Melati',
                price: 5000,
                discountedPrice: null,
                quantity: 2,
                image: null,
                availableServings: 4,
                isAvailable: true,
            },
        ],
    };
}

function storedCart(): { version: number; tableCode: string | null; items: Array<Record<string, unknown>> } | null {
    const raw = window.sessionStorage.getItem(CART_STORAGE_KEY);
    return raw ? JSON.parse(raw) : null;
}

describe('cartStore', () => {
    beforeEach(() => {
        window.sessionStorage.clear();
        useCartStore.setState({ items: [], tableCode: null, hydrated: false });
    });

    it('hydrates a persisted cart when the table code matches', () => {
        window.sessionStorage.setItem(CART_STORAGE_KEY, JSON.stringify(persistedCart('T01')));

        useCartStore.getState().setTable('T01');

        const state = useCartStore.getState();
        expect(state.hydrated).toBe(true);
        expect(state.tableCode).toBe('T01');
        expect(state.items).toHaveLength(1);
        expect(state.items[0]).toMatchObject({ menuId: 7, name: 'Teh Melati', quantity: 2 });
        expect(state.count()).toBe(2);
        expect(state.total()).toBe(10000);
    });

    it('drops a persisted cart when the active table changes', () => {
        window.sessionStorage.setItem(CART_STORAGE_KEY, JSON.stringify(persistedCart('T01')));

        useCartStore.getState().setTable('T02');

        const state = useCartStore.getState();
        expect(state.tableCode).toBe('T02');
        expect(state.items).toEqual([]);
        expect(state.hydrated).toBe(true);
        expect(window.sessionStorage.getItem(CART_STORAGE_KEY)).toBeNull();
    });

    it('ignores persisted carts with an unknown storage version', () => {
        window.sessionStorage.setItem(CART_STORAGE_KEY, JSON.stringify({ ...persistedCart('T01'), version: 0 }));

        useCartStore.getState().setTable('T01');

        expect(useCartStore.getState().items).toEqual([]);
    });

    it('merges a repeated menu into one line and keeps the stock snapshot', () => {
        const kopi = menu({ id: 1, name: 'Kopi Susu', price: 18000, available_servings: 5 });

        useCartStore.getState().addItem(kopi);
        useCartStore.getState().addItem(kopi);

        const state = useCartStore.getState();
        expect(state.items).toHaveLength(1);
        expect(state.items[0]).toMatchObject({
            menuId: 1,
            name: 'Kopi Susu',
            price: 18000,
            quantity: 2,
            availableServings: 5,
            isAvailable: true,
        });
        expect(state.count()).toBe(2);
        expect(state.total()).toBe(36000);

        const stored = storedCart();
        expect(stored?.items).toHaveLength(1);
        expect(stored?.items[0]).toMatchObject({ menuId: 1, quantity: 2 });
    });

    it('keeps distinct menus on separate lines', () => {
        useCartStore.getState().addItem(menu({ id: 1, name: 'Kopi', price: 18000 }));
        useCartStore.getState().addItem(menu({ id: 2, name: 'Teh', price: 5000 }));

        const state = useCartStore.getState();
        expect(state.items.map((item) => item.name)).toEqual(['Kopi', 'Teh']);
        expect(state.total()).toBe(23000);
        expect(state.count()).toBe(2);
    });

    it('updates quantity and removes a line when quantity reaches zero', () => {
        useCartStore.getState().addItem(menu({ id: 1 }));

        useCartStore.getState().updateQty(1, 3);
        expect(useCartStore.getState().count()).toBe(3);

        useCartStore.getState().updateQty(1, 0);
        expect(useCartStore.getState().items).toEqual([]);
    });

    it('clears items, the table code, and the persisted cart', () => {
        window.sessionStorage.setItem(CART_STORAGE_KEY, JSON.stringify(persistedCart('T01')));
        useCartStore.getState().setTable('T01');

        useCartStore.getState().clearCart();

        const state = useCartStore.getState();
        expect(state.items).toEqual([]);
        expect(state.tableCode).toBeNull();
        expect(window.sessionStorage.getItem(CART_STORAGE_KEY)).toBeNull();
    });

    it('refreshes price and stock snapshots from the latest menus', () => {
        useCartStore.getState().addItem(menu({ id: 1, price: 18000, available_servings: 5 }));

        useCartStore
            .getState()
            .refreshItems([menu({ id: 1, price: 20000, discounted_price: 15000, available_servings: 0 })]);

        expect(useCartStore.getState().items[0]).toMatchObject({
            price: 20000,
            discountedPrice: 15000,
            availableServings: 0,
            isAvailable: false,
        });
    });

    it('flags a menu missing from the latest payload as unavailable', () => {
        useCartStore.getState().addItem(menu({ id: 1, available_servings: 5 }));

        useCartStore.getState().refreshItems([]);

        expect(useCartStore.getState().items[0]).toMatchObject({
            isAvailable: false,
            availableServings: null,
        });
    });
});
