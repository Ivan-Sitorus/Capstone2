/**
 * Aturan kuantitas keranjang pelanggan.
 *
 * Satu sumber untuk batas ulang (ceiling dari `limits.customer_max_item_quantity`)
 * dan sisa stok menu. Fungsi murni: tidak menyentuh store maupun DOM.
 */
import { getMenuAvailability } from '@/lib/menuAvailability';
import { formatNumber } from '@/helpers';

export const DEFAULT_CUSTOMER_MAX_ITEM_QUANTITY = 999999;

/** Batas ulang global yang valid; nilai kosong/rusak jatuh ke default. */
export function normalizeMaxItemQuantity(value) {
    const numeric = Number(value);

    if (!Number.isFinite(numeric) || numeric < 1) {
        return DEFAULT_CUSTOMER_MAX_ITEM_QUANTITY;
    }

    return Math.floor(numeric);
}

/** Snapshot stok dari menu server untuk disimpan di item keranjang. */
export function stockSnapshotForMenu(menu) {
    const availability = getMenuAvailability(menu);

    return {
        availableServings: availability.servings,
        isAvailable: availability.available,
    };
}

/** Harga satuan setelah diskon sesi (bila ada dan lebih murah). */
export function effectiveUnitPrice(item, hasDiscountAccess) {
    const discounted = item?.discountedPrice;

    return hasDiscountAccess &&
        discounted != null &&
        discounted > 0 &&
        discounted < item.price
        ? discounted
        : item.price;
}

function stockLimitOf(item) {
    if (!item) return null;

    const raw = item.availableServings ?? item.available_servings;

    if (raw === null || raw === undefined || raw === '') {
        return null;
    }

    const numeric = Number(raw);

    return Number.isFinite(numeric) ? Math.max(0, Math.floor(numeric)) : 0;
}

/**
 * Batas kuantitas efektif: `min(stok, ceiling)` bila stok dilacak, selain itu
 * `ceiling`. Menu yang tidak tersedia selalu 0.
 */
export function maxQuantityForItem(item, ceiling) {
    const ceilingMax = normalizeMaxItemQuantity(ceiling);

    if (!item || item.isAvailable === false) {
        return 0;
    }

    const stock = stockLimitOf(item);

    return stock === null ? ceilingMax : Math.min(stock, ceilingMax);
}

/** Batas kuantitas untuk menu segar dari props Inertia. */
export function maxQuantityForMenu(menu, ceiling) {
    const snapshot = stockSnapshotForMenu(menu);

    return maxQuantityForItem(snapshot, ceiling);
}

/**
 * Alasan batas yang ditampilkan inline saat kuantitas mencapai maksimum.
 * Stok yang lebih ketat dari ceiling memakai "Stok tersisa n"; sebaliknya
 * ceiling global memakai "Maksimal n porsi".
 */
export function quantityLimitReason(item, ceiling) {
    const ceilingMax = normalizeMaxItemQuantity(ceiling);
    const stock = stockLimitOf(item);

    if (stock !== null && stock <= ceilingMax) {
        return `Stok tersisa ${formatNumber(stock)}`;
    }

    return `Maksimal ${formatNumber(ceilingMax)} porsi`;
}

/**
 * Masalah kuantitas untuk satu item keranjang:
 * - `overLimit`: stok/ceiling turun di bawah jumlah saat ini, checkout ditahan;
 * - `atMax`: jumlah tepat di batas, tombol tambah memakai aria-disabled.
 */
export function quantityIssue(item, quantity, ceiling) {
    const max = maxQuantityForItem(item, ceiling);
    const ceilingMax = normalizeMaxItemQuantity(ceiling);
    const current = Number(quantity);

    if (!Number.isFinite(current) || current <= 0) {
        return null;
    }

    if (max <= 0) {
        const stock = stockLimitOf(item);
        const reason = stock === null ? 'Menu tidak tersedia' : 'Stok tersisa 0';

        return {
            tone: 'danger',
            overLimit: true,
            atMax: true,
            message: `${reason}. Hapus item untuk melanjutkan.`,
        };
    }

    if (current > max) {
        const stock = stockLimitOf(item);
        const reason =
            stock !== null && stock <= ceilingMax
                ? `Stok tersisa ${formatNumber(stock)}`
                : `Maksimal ${formatNumber(max)} porsi`;

        return {
            tone: 'danger',
            overLimit: true,
            atMax: false,
            message: `${reason}. Kurangi jumlah untuk melanjutkan.`,
        };
    }

    if (current === max) {
        return {
            tone: 'muted',
            overLimit: false,
            atMax: true,
            message: quantityLimitReason(item, ceiling),
        };
    }

    return null;
}

/** Apakah ada item yang menahan checkout sampai jumlahnya disesuaikan. */
export function hasQuantityBlockers(items, ceiling) {
    return items.some((item) => quantityIssue(item, item.quantity, ceiling)?.overLimit === true);
}
