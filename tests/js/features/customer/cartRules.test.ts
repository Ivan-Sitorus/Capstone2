import { describe, expect, it } from 'vitest';
import {
    DEFAULT_CUSTOMER_MAX_ITEM_QUANTITY,
    effectiveUnitPrice,
    hasQuantityBlockers,
    maxQuantityForItem,
    maxQuantityForMenu,
    normalizeMaxItemQuantity,
    quantityIssue,
    quantityLimitReason,
    stockSnapshotForMenu,
} from '@/features/customer/lib/cartRules';
import type { Menu } from '@/types/models';

function menu(overrides: Partial<Menu> = {}): Menu {
    return {
        id: 1,
        category_id: 1,
        name: 'Kopi Susu',
        price: 18000,
        discounted_price: null,
        status: 'active',
        available_servings: 5,
        is_available: true,
        ...overrides,
    };
}

describe('normalizeMaxItemQuantity', () => {
    it('floors valid ceilings and falls back to the default', () => {
        expect(normalizeMaxItemQuantity(12.9)).toBe(12);
        expect(normalizeMaxItemQuantity('8')).toBe(8);
        expect(normalizeMaxItemQuantity(0)).toBe(DEFAULT_CUSTOMER_MAX_ITEM_QUANTITY);
        expect(normalizeMaxItemQuantity(-3)).toBe(DEFAULT_CUSTOMER_MAX_ITEM_QUANTITY);
        expect(normalizeMaxItemQuantity(null)).toBe(DEFAULT_CUSTOMER_MAX_ITEM_QUANTITY);
        expect(normalizeMaxItemQuantity('rusak')).toBe(DEFAULT_CUSTOMER_MAX_ITEM_QUANTITY);
    });
});

describe('stock snapshots', () => {
    it('reads servings and availability from the menu payload', () => {
        expect(stockSnapshotForMenu(menu({ available_servings: 5 }))).toEqual({
            availableServings: 5,
            isAvailable: true,
        });

        expect(stockSnapshotForMenu(menu({ available_servings: null }))).toEqual({
            availableServings: null,
            isAvailable: true,
        });

        expect(stockSnapshotForMenu(menu({ available_servings: 0 }))).toEqual({
            availableServings: 0,
            isAvailable: false,
        });

        expect(stockSnapshotForMenu(menu({ available_servings: 5, is_available: false }))).toEqual({
            availableServings: 5,
            isAvailable: false,
        });
    });
});

describe('maxQuantityForItem', () => {
    it('uses the tighter of tracked stock and the global ceiling', () => {
        expect(maxQuantityForItem({ availableServings: 5 }, 100)).toBe(5);
        expect(maxQuantityForItem({ availableServings: 25 }, 10)).toBe(10);
        expect(maxQuantityForItem({ availableServings: null }, 10)).toBe(10);
    });

    it('returns zero for unavailable items or an exhausted stock', () => {
        expect(maxQuantityForItem({ isAvailable: false, availableServings: 5 }, 10)).toBe(0);
        expect(maxQuantityForItem({ availableServings: 0 }, 10)).toBe(0);
        expect(maxQuantityForItem(null, 10)).toBe(0);
    });

    it('reads the server-shaped available_servings fallback', () => {
        expect(maxQuantityForItem({ available_servings: 3 }, '999999')).toBe(3);
    });
});

describe('maxQuantityForMenu', () => {
    it('derives the limit from fresh menu props', () => {
        expect(maxQuantityForMenu(menu({ available_servings: 4 }), 10)).toBe(4);
        expect(maxQuantityForMenu(menu({ available_servings: 40 }), 10)).toBe(10);
        expect(maxQuantityForMenu(menu({ available_servings: null }), 10)).toBe(10);
        expect(maxQuantityForMenu(menu({ available_servings: 4, is_available: false }), 10)).toBe(0);
    });
});

describe('effectiveUnitPrice', () => {
    it('uses a discount only when the session has access and it is cheaper', () => {
        const item = { price: 18000, discountedPrice: 15000 };

        expect(effectiveUnitPrice(item, true)).toBe(15000);
        expect(effectiveUnitPrice(item, false)).toBe(18000);
        expect(effectiveUnitPrice({ price: 18000, discountedPrice: 18000 }, true)).toBe(18000);
        expect(effectiveUnitPrice({ price: 18000, discountedPrice: 20000 }, true)).toBe(18000);
        expect(effectiveUnitPrice({ price: 18000, discountedPrice: null }, true)).toBe(18000);
        expect(effectiveUnitPrice({ price: 18000, discountedPrice: 0 }, true)).toBe(18000);
    });
});

describe('quantityLimitReason', () => {
    it('prefers the stock reason when stock is at or below the ceiling', () => {
        expect(quantityLimitReason({ availableServings: 4 }, 10)).toBe('Stok tersisa 4');
        expect(quantityLimitReason({ availableServings: 10 }, 10)).toBe('Stok tersisa 10');
    });

    it('falls back to the global ceiling when stock is looser or untracked', () => {
        expect(quantityLimitReason({ availableServings: 50 }, 10)).toBe('Maksimal 10 porsi');
        expect(quantityLimitReason({ availableServings: null }, 10)).toBe('Maksimal 10 porsi');
        expect(quantityLimitReason({ availableServings: null }, 999999)).toBe('Maksimal 999.999 porsi');
    });
});

describe('quantityIssue', () => {
    it('returns null while quantity is below the limit', () => {
        expect(quantityIssue({ availableServings: 5 }, 4, 10)).toBeNull();
        expect(quantityIssue({ availableServings: 5 }, 0, 10)).toBeNull();
    });

    it('reports a muted at-max state when quantity equals the limit', () => {
        expect(quantityIssue({ availableServings: 2 }, 2, 10)).toEqual({
            tone: 'muted',
            overLimit: false,
            atMax: true,
            message: 'Stok tersisa 2',
        });
    });

    it('blocks checkout when stock dropped below the quantity', () => {
        expect(quantityIssue({ availableServings: 2 }, 3, 10)).toEqual({
            tone: 'danger',
            overLimit: true,
            atMax: false,
            message: 'Stok tersisa 2. Kurangi jumlah untuk melanjutkan.',
        });
    });

    it('explains an untracked menu that was removed from availability', () => {
        expect(quantityIssue({ isAvailable: false, availableServings: null }, 1, 10)).toEqual({
            tone: 'danger',
            overLimit: true,
            atMax: true,
            message: 'Menu tidak tersedia. Hapus item untuk melanjutkan.',
        });
    });

    it('explains a tracked menu that is sold out', () => {
        expect(quantityIssue({ availableServings: 0 }, 1, 10)).toEqual({
            tone: 'danger',
            overLimit: true,
            atMax: true,
            message: 'Stok tersisa 0. Hapus item untuk melanjutkan.',
        });
    });

    it('uses the ceiling reason when no stock is tracked', () => {
        expect(quantityIssue({ availableServings: null }, 6, 5)).toEqual({
            tone: 'danger',
            overLimit: true,
            atMax: false,
            message: 'Maksimal 5 porsi. Kurangi jumlah untuk melanjutkan.',
        });
    });
});

describe('hasQuantityBlockers', () => {
    it('is true when any cart line is over its limit', () => {
        expect(
            hasQuantityBlockers(
                [
                    { availableServings: 5, quantity: 4 },
                    { availableServings: 2, quantity: 3 },
                ],
                10,
            ),
        ).toBe(true);
    });

    it('is false when every line fits', () => {
        expect(
            hasQuantityBlockers(
                [
                    { availableServings: 5, quantity: 5 },
                    { availableServings: null, quantity: 2 },
                ],
                10,
            ),
        ).toBe(false);
    });
});
