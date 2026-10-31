/**
 * Store Zustand keranjang pelanggan: item, meja, total, dan persistensi sesi.
 *
 * Data: in-memory state + sessionStorage (tanpa TTL).
 * Side effects: sessionStorage write/remove; tidak ada request jaringan.
 *
 * Rehidrasi hanya dilakukan saat `tableCode` tersimpan sama dengan meja aktif.
 * Meja berubah, keranjang kosong, atau checkout sukses menghapus simpanan.
 */
import { create } from 'zustand';
import { stockSnapshotForMenu } from '@/features/customer/lib/cartRules';

export const CART_STORAGE_KEY = 'minepos_customer_cart';

const CART_STORAGE_VERSION = 1;

function getSessionStorage() {
    if (typeof window === 'undefined') return null;

    try {
        return window.sessionStorage;
    } catch (_) {
        return null;
    }
}

function normalizeItem(raw) {
    if (!raw || typeof raw !== 'object') return null;

    const menuId = Number(raw.menuId);
    const quantity = Number(raw.quantity);
    const price = Number(raw.price);

    if (!Number.isInteger(menuId) || menuId <= 0) return null;
    if (!Number.isInteger(quantity) || quantity <= 0) return null;
    if (!Number.isFinite(price) || price < 0) return null;

    const discounted = raw.discountedPrice == null ? null : Number(raw.discountedPrice);
    const rawStock = raw.availableServings;
    const stockNumber = rawStock == null || rawStock === '' ? null : Number(rawStock);
    const availableServings =
        stockNumber === null
            ? null
            : Number.isFinite(stockNumber)
              ? Math.max(0, Math.floor(stockNumber))
              : 0;

    return {
        menuId,
        name: typeof raw.name === 'string' && raw.name.trim() !== '' ? raw.name : 'Menu',
        price,
        discountedPrice: discounted !== null && Number.isFinite(discounted) ? discounted : null,
        quantity,
        image: typeof raw.image === 'string' ? raw.image : null,
        availableServings,
        isAvailable: raw.isAvailable !== false,
    };
}

function readPersistedCart() {
    const storage = getSessionStorage();
    if (!storage) return null;

    try {
        const raw = storage.getItem(CART_STORAGE_KEY);
        if (!raw) return null;

        const parsed = JSON.parse(raw);
        if (parsed?.version !== CART_STORAGE_VERSION) return null;

        const items = (Array.isArray(parsed.items) ? parsed.items : [])
            .map(normalizeItem)
            .filter(Boolean);

        if (items.length === 0) return null;

        const tableCode =
            typeof parsed.tableCode === 'string' && parsed.tableCode !== ''
                ? parsed.tableCode
                : null;

        return { tableCode, items };
    } catch (_) {
        return null;
    }
}

function persistCart(state) {
    const storage = getSessionStorage();
    if (!storage) return;

    try {
        const items = state.items.map(normalizeItem).filter(Boolean);

        if (items.length === 0) {
            storage.removeItem(CART_STORAGE_KEY);
            return;
        }

        storage.setItem(
            CART_STORAGE_KEY,
            JSON.stringify({
                version: CART_STORAGE_VERSION,
                tableCode: state.tableCode ?? null,
                items,
            }),
        );
    } catch (_) {
        /* storage penuh/diblokir: keranjang tetap jalan in-memory */
    }
}

function itemFromMenu(menu, quantity = 1) {
    const snapshot = stockSnapshotForMenu(menu);
    const discounted = menu.discounted_price != null ? Number(menu.discounted_price) : null;

    return {
        menuId: menu.id,
        name: menu.name,
        price: Number(menu.price),
        discountedPrice: discounted !== null && Number.isFinite(discounted) ? discounted : null,
        quantity,
        image: menu.image ?? null,
        availableServings: snapshot.availableServings,
        isAvailable: snapshot.isAvailable,
    };
}

const useCartStore = create((set, get) => ({
    items: [],
    tableCode: null,
    hydrated: false,

    /**
     * Pilih meja aktif. Simpanan hanya dipakai bila kode mejanya sama;
     * perpindahan meja mengosongkan keranjang, bukan mencampurnya.
     */
    setTable: (tableCode) =>
        set((state) => {
            const nextTableCode = tableCode ?? null;

            if (state.hydrated && state.tableCode === nextTableCode) {
                return state;
            }

            const saved = readPersistedCart();

            if (saved && saved.tableCode === nextTableCode) {
                return {
                    tableCode: nextTableCode,
                    items: saved.items,
                    hydrated: true,
                };
            }

            return {
                tableCode: nextTableCode,
                items: [],
                hydrated: true,
            };
        }),

    addItem: (menu) =>
        set((state) => {
            const existing = state.items.find((item) => item.menuId === menu.id);

            if (existing) {
                return {
                    items: state.items.map((item) =>
                        item.menuId === menu.id
                            ? { ...item, quantity: item.quantity + 1 }
                            : item,
                    ),
                };
            }

            return { items: [...state.items, itemFromMenu(menu)] };
        }),

    removeItem: (menuId) =>
        set((state) => ({
            items: state.items.filter((item) => item.menuId !== menuId),
        })),

    updateQty: (menuId, quantity) =>
        set((state) => ({
            items:
                quantity <= 0
                    ? state.items.filter((item) => item.menuId !== menuId)
                    : state.items.map((item) =>
                          item.menuId === menuId ? { ...item, quantity } : item,
                      ),
        })),

    /**
     * Segarkan snapshot stok/harga item dari payload menu terbaru.
     * Menu yang hilang dari payload ditandai tidak tersedia, bukan dihapus
     * diam-diam, supaya pelanggan melihat alasan checkout tertahan.
     */
    refreshItems: (menus) =>
        set((state) => {
            if (state.items.length === 0 || !Array.isArray(menus)) {
                return state;
            }

            const byId = new Map(menus.map((menu) => [String(menu.id), menu]));
            let changed = false;

            const items = state.items.map((item) => {
                const menu = byId.get(String(item.menuId));

                if (!menu) {
                    if (item.isAvailable === false) return item;

                    changed = true;
                    return { ...item, isAvailable: false, availableServings: null };
                }

                const snapshot = stockSnapshotForMenu(menu);
                const price = Number(menu.price);
                const discounted =
                    menu.discounted_price != null ? Number(menu.discounted_price) : null;

                const next = {
                    ...item,
                    name: menu.name,
                    price: Number.isFinite(price) ? price : item.price,
                    discountedPrice:
                        discounted !== null && Number.isFinite(discounted)
                            ? discounted
                            : null,
                    image: menu.image ?? item.image ?? null,
                    availableServings: snapshot.availableServings,
                    isAvailable: snapshot.isAvailable,
                };

                if (
                    next.name !== item.name ||
                    next.price !== item.price ||
                    next.discountedPrice !== item.discountedPrice ||
                    next.image !== item.image ||
                    next.availableServings !== item.availableServings ||
                    next.isAvailable !== item.isAvailable
                ) {
                    changed = true;
                }

                return next;
            });

            return changed ? { items } : state;
        }),

    clearCart: () => set({ items: [], tableCode: null, hydrated: true }),

    total: () => get().items.reduce((sum, item) => sum + item.price * item.quantity, 0),
    count: () => get().items.reduce((sum, item) => sum + item.quantity, 0),
}));

useCartStore.subscribe((state) => persistCart(state));

export default useCartStore;
