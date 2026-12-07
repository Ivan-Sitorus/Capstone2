import type { Menu } from '@/types/models';

/** Dua permukaan keranjang pelanggan: halaman mobile dan aside desktop. */
export type CartPanelVariant = 'page' | 'aside';

/**
 * Satu baris keranjang pelanggan.
 *
 * Ini snapshot lokal dari menu saat ditambahkan; `availableServings` dan
 * `isAvailable` disegarkan dari payload menu terbaru lewat `refreshItems()`.
 * Harga dalam rupiah utuh dan `discountedPrice` null berarti tanpa diskon.
 */
export interface CartItem {
    menuId: number;
    name: string;
    price: number;
    discountedPrice: number | null;
    quantity: number;
    image: string | null;
    availableServings: number | null;
    isAvailable: boolean;
}

/** State dan aksi Zustand store keranjang pelanggan. */
export interface CartStoreState {
    items: CartItem[];
    tableCode: string | null;
    hydrated: boolean;
    setTable: (tableCode: string | null) => void;
    addItem: (menu: Menu) => void;
    updateQty: (menuId: number, quantity: number) => void;
    refreshItems: (menus: Menu[]) => void;
    clearCart: () => void;
    total: () => number;
    count: () => number;
}

/**
 * Nilai yang dikembalikan hook `useCart()`.
 *
 * Aksi sama dengan store, tetapi `total`/`count` sudah berupa angka supaya
 * komponen tidak memanggil selector fungsi saat render.
 */
export type UseCartResult = Omit<CartStoreState, 'total' | 'count'> & {
    total: number;
    count: number;
};

/** Menu katalog pelanggan yang sudah ditempeli nama kategori untuk filter. */
export interface MenuWithCategory extends Menu {
    categoryName: string;
}

/**
 * Hasil normalisasi `getMenuAvailability()`.
 *
 * `servings === null` berarti stok tidak dilacak (selalu tersedia); `0` berarti
 * habis. `label` null saat menu tersedia tanpa batas stok.
 */
export interface MenuAvailability {
    available: boolean;
    servings: number | null;
    label: string | null;
}
