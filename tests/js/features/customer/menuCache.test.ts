import { describe, expect, it } from 'vitest';
import {
    appendUniqueMenus,
    applySnapshotToCache,
    applySnapshotToPool,
    buildMenuResult,
    countPoolMenusForScope,
    createMenuCache,
    createMenuPool,
    emptyMenuResult,
    getMenuScopeCompleteness,
    menuFilterKey,
    mergeSnapshotMenus,
    refreshCachedResult,
    upsertPoolMenus,
} from '@/features/customer/lib/menuCache';
import type { Menu, MenuCategorySummary } from '@/types/models';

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
        availability_status: 'remaining',
        image: '/images/kopi-susu.webp',
        ...overrides,
    };
}

const categories: MenuCategorySummary[] = [
    { id: 1, name: 'Kopi', menu_count: 2 },
    { id: 2, name: 'Teh', menu_count: 1 },
];

describe('menuCache helper', () => {
    it('normalizes filter keys and maintains a deduped menu pool', () => {
        expect(menuFilterKey(null, '  teh ')).toBe('all|teh');
        expect(menuFilterKey(2, '')).toBe('2|');

        const pool = createMenuPool([menu(), menu({ id: 2, name: 'Espresso' })]);
        expect(pool.size).toBe(2);

        const updated = menu({ id: 1, name: 'Kopi Susu Baru', price: 20000 });
        upsertPoolMenus(pool, [updated]);
        expect(pool.size).toBe(2);
        expect(pool.get(1)).toMatchObject({ name: 'Kopi Susu Baru', price: 20000 });
    });

    it('builds a filtered sorted page locally with deterministic ordering', () => {
        const pool = createMenuPool([
            menu({ id: 3, name: 'Teh Melati', category_id: 2 }),
            menu({ id: 2, name: 'Espresso' }),
            menu({ id: 1, name: 'Kopi Susu' }),
            menu({ id: 4, name: 'Espresso', category_id: 1 }),
        ]);

        const result = buildMenuResult(pool, 1, '  ESPRESSO  ', 1);

        expect(result.filters).toEqual({ category: 1, search: 'ESPRESSO' });
        expect(result.menus.map((item) => item.id)).toEqual([2]);
        expect(result.pagination).toEqual({ page: 1, per_page: 1, total: 2, has_more: true });

        const all = buildMenuResult(pool, null, '', 10);
        expect(all.menus.map((item) => item.id)).toEqual([2, 4, 1, 3]);
        expect(all.pagination).toEqual({ page: 1, per_page: 10, total: 4, has_more: false });

        expect(buildMenuResult(pool, 2, 'teh', 30).menus.map((item) => item.id)).toEqual([3]);
        expect(emptyMenuResult(null, '  ', 30)).toEqual({
            menus: [],
            filters: { category: null, search: '' },
            pagination: { page: 1, per_page: 30, total: 0, has_more: false },
        });
    });

    it('seeds the cache under the normalized filter key', () => {
        const filters = { category: null, search: ' teh ' };
        const pagination = { page: 1, per_page: 30, total: 1, has_more: false };
        const cache = createMenuCache([menu({ id: 3, name: 'Teh Melati', category_id: 2 })], filters, pagination);

        expect(Array.from(cache.keys())).toEqual(['all|teh']);
        const entry = cache.get('all|teh');
        expect(entry?.filters).toEqual({ category: null, search: 'teh' });
        expect(entry?.pagination).toEqual(pagination);
    });

    it('dedupes appended menu pages while keeping previous order', () => {
        const first = [menu({ id: 1 }), menu({ id: 2, name: 'Espresso' })];
        const merged = appendUniqueMenus(first, [menu({ id: 2, name: 'Espresso' }), menu({ id: 3, name: 'Teh' })]);

        expect(merged.map((item) => item.id)).toEqual([1, 2, 3]);
        expect(merged[1]).toBe(first[1]);
    });

    it('resolves scope completeness from catalog total, category metadata, and exhaust signals', () => {
        const pool = createMenuPool([
            menu({ id: 1, category_id: 1 }),
            menu({ id: 2, category_id: 1 }),
            menu({ id: 3, category_id: 2 }),
        ]);
        const emptyScopes = new Set<string>();

        expect(countPoolMenusForScope(pool, null)).toBe(3);
        expect(countPoolMenusForScope(pool, 1)).toBe(2);

        expect(
            getMenuScopeCompleteness(null, {
                pool,
                catalogTotal: null,
                categories,
                exhaustedScopes: emptyScopes,
            }),
        ).toEqual({ complete: false, expected: 0 });

        expect(
            getMenuScopeCompleteness(null, {
                pool,
                catalogTotal: 3,
                categories,
                exhaustedScopes: emptyScopes,
            }),
        ).toEqual({ complete: true, expected: 3 });

        expect(
            getMenuScopeCompleteness(1, {
                pool,
                catalogTotal: 3,
                categories,
                exhaustedScopes: emptyScopes,
            }),
        ).toEqual({ complete: true, expected: 2 });

        expect(
            getMenuScopeCompleteness(2, {
                pool,
                catalogTotal: 3,
                categories,
                exhaustedScopes: emptyScopes,
            }),
        ).toEqual({ complete: true, expected: 1 });

        expect(
            getMenuScopeCompleteness(9, {
                pool,
                catalogTotal: 3,
                categories,
                exhaustedScopes: emptyScopes,
            }),
        ).toEqual({ complete: false, expected: 0 });

        expect(
            getMenuScopeCompleteness(1, {
                pool: createMenuPool([menu({ id: 1, category_id: 1 })]),
                catalogTotal: 3,
                categories,
                exhaustedScopes: emptyScopes,
            }),
        ).toEqual({ complete: false, expected: 2 });

        expect(
            getMenuScopeCompleteness(2, {
                pool,
                catalogTotal: 3,
                categories: [{ id: 2, name: 'Teh', menu_count: 0 }],
                exhaustedScopes: emptyScopes,
            }),
        ).toEqual({ complete: true, expected: 0 });

        expect(
            getMenuScopeCompleteness(2, {
                pool: createMenuPool([]),
                catalogTotal: null,
                categories: [],
                exhaustedScopes: new Set(['2']),
            }),
        ).toEqual({ complete: true, expected: 0 });
    });

    it('merges snapshots into visible lists, the pool, and cached results', () => {
        const available = menu({ id: 1 });
        const missing = menu({ id: 2, name: 'Espresso' });
        const fresh = menu({ id: 1, price: 21000, is_available: false, availability_status: 'sold_out' });
        const requested = new Set([1, 2]);

        const merged = mergeSnapshotMenus([available, missing], [fresh], requested);
        expect(merged[0]).toMatchObject({ price: 21000, is_available: false, availability_status: 'sold_out' });
        expect(merged[1]).toMatchObject({ is_available: false, availability_status: 'sold_out' });

        const pool = createMenuPool([available, missing]);
        applySnapshotToPool(pool, [fresh], requested);
        expect(pool.get(1)).toMatchObject({ price: 21000, availability_status: 'sold_out' });
        expect(pool.get(2)).toMatchObject({ availability_status: 'sold_out' });

        const cache = new Map([
            [
                'all|',
                {
                    menus: [available, missing],
                    filters: { category: null, search: '' },
                    pagination: { page: 1, per_page: 30, total: 2, has_more: false },
                },
            ],
        ]);
        applySnapshotToCache(cache, [fresh], requested);
        expect(cache.get('all|')?.menus[0]).toMatchObject({ price: 21000, availability_status: 'sold_out' });
        expect(cache.get('all|')?.menus[1]).toMatchObject({ availability_status: 'sold_out' });

        const refreshed = refreshCachedResult(
            {
                menus: [menu({ id: 1, price: 1000 })],
                filters: { category: null, search: '' },
                pagination: { page: 1, per_page: 30, total: 1, has_more: false },
            },
            createMenuPool([menu({ id: 1, price: 25000 })]),
        );
        expect(refreshed.menus[0]?.price).toBe(25000);
    });
});
