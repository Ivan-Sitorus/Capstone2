import type { Menu } from '@/types/models';

/**
 * Menu katalog kasir yang sudah diperkaya nama kategori.
 *
 * `CashierOrderCreateController` mengirim kategori beserta `menus`; halaman
 * meratakan daftar itu dan menempelkan `category.name` untuk chip filter serta
 * grid menu. Tipe ini hanya ada di lane kasir, bukan kontrak backend.
 */
export interface CashierMenu extends Menu {
    category: { name: string };
}

/** Satu baris keranjang kasir; `price`/`discountedPrice` adalah rupiah utuh. */
export interface CartItemData {
    menuId: number;
    name: string;
    price: number;
    discountedPrice: number | null;
    quantity: number;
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
