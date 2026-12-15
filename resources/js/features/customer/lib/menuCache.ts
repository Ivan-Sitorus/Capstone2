/**
 * Cache hasil halaman menu pelanggan dan fast path scope lengkap.
 *
 * Semua state disimpan in-memory per instance komponen (Map milik pemanggil);
 * tidak pernah ditulis ke localStorage/sessionStorage. Helper di sini murni
 * untuk operasi pool, cache hasil filter, pengurutan lokal, dan merge snapshot
 * agar mudah diuji tanpa React.
 */
import type { CustomerMenuDataResponse, CustomerMenuFilters, CustomerMenuPagination } from '@/types/api';
import type { Menu, MenuCategorySummary } from '@/types/models';

export type MenuPool = Map<number, Menu>;
export type MenuResultCache = Map<string, CustomerMenuDataResponse>;

export interface MenuScopeCompleteness {
    complete: boolean;
    /** Total menu yang diharapkan untuk scope; 0 berarti hasil lokal kosong. */
    expected: number;
}

export interface MenuScopeContext {
    pool: MenuPool;
    catalogTotal: number | null;
    categories: readonly MenuCategorySummary[];
    exhaustedScopes: ReadonlySet<string>;
}

export function menuFilterKey(category: number | null, search: string): string {
    return `${category ?? 'all'}|${search.trim()}`;
}

export function menuScopeKey(category: number | null): string {
    return category === null ? 'all' : String(category);
}

export function createMenuPool(menus: readonly Menu[]): MenuPool {
    return new Map(menus.map((menu) => [menu.id, menu]));
}

export function createMenuCache(
    menus: readonly Menu[],
    filters: CustomerMenuFilters,
    pagination: CustomerMenuPagination,
): MenuResultCache {
    return new Map([
        [
            menuFilterKey(filters.category, filters.search),
            {
                menus: [...menus],
                filters: { category: filters.category, search: filters.search.trim() },
                pagination,
            },
        ],
    ]);
}

export function upsertPoolMenus(pool: MenuPool, menus: readonly Menu[]): void {
    menus.forEach((menu) => {
        const existing = pool.get(menu.id);
        pool.set(menu.id, existing ? { ...existing, ...menu } : menu);
    });
}

export function appendUniqueMenus(previous: readonly Menu[], incoming: readonly Menu[]): Menu[] {
    const seen = new Set(previous.map((menu) => menu.id));
    const merged = [...previous];

    incoming.forEach((menu) => {
        if (!seen.has(menu.id)) {
            seen.add(menu.id);
            merged.push(menu);
        }
    });

    return merged;
}

export function compareMenuOrder(first: Menu, second: Menu): number {
    if (first.name < second.name) return -1;
    if (first.name > second.name) return 1;
    return first.id - second.id;
}

export function emptyMenuResult(
    category: number | null,
    search: string,
    perPage: number,
): CustomerMenuDataResponse {
    const normalizedSearch = search.trim();
    const safePerPage = Math.max(1, Math.floor(perPage));

    return {
        menus: [],
        filters: { category, search: normalizedSearch },
        pagination: {
            page: 1,
            per_page: safePerPage,
            total: 0,
            has_more: false,
        },
    };
}

export function buildMenuResult(
    pool: MenuPool,
    category: number | null,
    search: string,
    perPage: number,
): CustomerMenuDataResponse {
    const normalizedSearch = search.trim();
    const needle = normalizedSearch.toLowerCase();
    const safePerPage = Math.max(1, Math.floor(perPage));

    const menus = Array.from(pool.values())
        .filter((menu) => category === null || menu.category_id === category)
        .filter((menu) => needle === '' || menu.name.toLowerCase().includes(needle))
        .sort(compareMenuOrder);

    const total = menus.length;

    return {
        menus: menus.slice(0, safePerPage),
        filters: { category, search: normalizedSearch },
        pagination: {
            page: 1,
            per_page: safePerPage,
            total,
            has_more: total > safePerPage,
        },
    };
}

export function countPoolMenusForScope(pool: MenuPool, category: number | null): number {
    if (category === null) return pool.size;

    let count = 0;
    pool.forEach((menu) => {
        if (menu.category_id === category) count += 1;
    });
    return count;
}

export function getMenuScopeCompleteness(
    category: number | null,
    context: MenuScopeContext,
): MenuScopeCompleteness {
    const exhausted = context.exhaustedScopes.has(menuScopeKey(category));
    const availableCount = countPoolMenusForScope(context.pool, category);

    if (category === null) {
        const expected = context.catalogTotal;
        if (expected === null) {
            return exhausted ? { complete: true, expected: availableCount } : { complete: false, expected: 0 };
        }
        if (expected <= 0) return { complete: true, expected: 0 };
        if (availableCount >= expected || exhausted) return { complete: true, expected };
        return { complete: false, expected };
    }

    const metadata = context.categories.find((item) => item.id === category);
    if (metadata) {
        if (metadata.menu_count <= 0) return { complete: true, expected: 0 };
        if (availableCount >= metadata.menu_count || exhausted) {
            return { complete: true, expected: metadata.menu_count };
        }
        return { complete: false, expected: metadata.menu_count };
    }

    return exhausted ? { complete: true, expected: availableCount } : { complete: false, expected: 0 };
}

export function refreshCachedResult(result: CustomerMenuDataResponse, pool: MenuPool): CustomerMenuDataResponse {
    let changed = false;
    const menus = result.menus.map((menu) => {
        const fresh = pool.get(menu.id);
        if (!fresh || fresh === menu) return menu;
        changed = true;
        return fresh;
    });

    return changed ? { ...result, menus } : result;
}

const SNAPSHOT_MENU_FIELDS: Array<keyof Menu> = [
    'category_id',
    'name',
    'price',
    'discounted_price',
    'image',
    'status',
    'available_servings',
    'is_available',
    'availability_status',
];

function menuSnapshotDiffers(before: Menu, after: Menu): boolean {
    return SNAPSHOT_MENU_FIELDS.some((field) => before[field] !== after[field]);
}

export function mergeSnapshotMenus(
    previous: Menu[],
    fresh: readonly Menu[],
    requestedIds: ReadonlySet<number>,
): Menu[] {
    if (previous.length === 0) return previous;

    const freshById = new Map(fresh.map((menu) => [menu.id, menu]));
    let changed = false;

    const next = previous.map((menu) => {
        if (!requestedIds.has(menu.id)) return menu;

        const updated = freshById.get(menu.id);

        if (!updated) {
            if (menu.is_available === false && menu.availability_status === 'sold_out') return menu;

            changed = true;
            return {
                ...menu,
                available_servings: 0,
                is_available: false,
                availability_status: 'sold_out' as const,
            };
        }

        const merged = { ...menu, ...updated };

        if (!menuSnapshotDiffers(menu, merged)) return menu;

        changed = true;
        return merged;
    });

    return changed ? next : previous;
}

export function applySnapshotToPool(
    pool: MenuPool,
    fresh: readonly Menu[],
    requestedIds: ReadonlySet<number>,
): void {
    const freshById = new Map(fresh.map((menu) => [menu.id, menu]));

    freshById.forEach((updated, id) => {
        const existing = pool.get(id);
        pool.set(id, existing ? { ...existing, ...updated } : updated);
    });

    requestedIds.forEach((id) => {
        if (freshById.has(id)) return;

        const existing = pool.get(id);
        if (!existing) return;
        if (existing.is_available === false && existing.availability_status === 'sold_out') return;

        pool.set(id, {
            ...existing,
            available_servings: 0,
            is_available: false,
            availability_status: 'sold_out' as const,
        });
    });
}

export function applySnapshotToCache(
    cache: MenuResultCache,
    fresh: readonly Menu[],
    requestedIds: ReadonlySet<number>,
): void {
    cache.forEach((entry, key) => {
        const menus = mergeSnapshotMenus(entry.menus, fresh, requestedIds);
        if (menus !== entry.menus) {
            cache.set(key, { ...entry, menus });
        }
    });
}
