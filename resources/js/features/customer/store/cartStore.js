/**
 * Store Zustand keranjang pelanggan: item, meja, dan total.
 *
 * Data: in-memory state only (no persistence).
 * Side effects: none beyond in-memory state updates.
 */
import { create } from 'zustand';

const useCartStore = create((set, get) => ({
    items: [],
    tableCode: null,

    setTable: (tableCode) => set({ tableCode }),

    addItem: (menu) => set(state => {
        const existing = state.items.find(i => i.menuId === menu.id);
        if (existing) return {
            items: state.items.map(i =>
                i.menuId === menu.id ? { ...i, quantity: i.quantity + 1 } : i
            ),
        };
        return {
            items: [...state.items, {
                menuId:          menu.id,
                name:            menu.name,
                price:           Number(menu.price),
                discountedPrice: menu.discounted_price != null ? Number(menu.discounted_price) : null,
                quantity:        1,
                image:           menu.image ?? null,
            }],
        };
    }),

    removeItem: (menuId) => set(state => ({
        items: state.items.filter(i => i.menuId !== menuId),
    })),

    updateQty: (menuId, qty) => set(state => ({
        items: qty <= 0
            ? state.items.filter(i => i.menuId !== menuId)
            : state.items.map(i => i.menuId === menuId ? { ...i, quantity: qty } : i),
    })),

    clearCart: () => set({ items: [], tableCode: null }),

    total:    () => get().items.reduce((s, i) => s + i.price * i.quantity, 0),
    count:    () => get().items.reduce((s, i) => s + i.quantity, 0),
}));

export default useCartStore;
