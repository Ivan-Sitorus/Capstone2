import { beforeEach, describe, expect, it, vi } from 'vitest';

const axiosMock = vi.hoisted(() => ({
    get: vi.fn(),
}));

vi.mock('axios', () => ({
    default: axiosMock,
}));

import {
    chunkMenuIds,
    fetchMenuSnapshot,
    isRequestCanceled,
    normalizeSnapshotIds,
} from '@/features/customer/lib/menuSnapshot';

const fullMenu = {
    id: 1,
    category_id: 1,
    name: 'Kopi Susu',
    price: 18000,
    discounted_price: 15000,
    image: '/images/kopi-susu.webp',
    status: 'active',
    available_servings: 5,
    is_available: true,
    availability_status: 'remaining',
};

describe('menuSnapshot helper', () => {
    beforeEach(() => {
        axiosMock.get.mockReset();
        vi.stubGlobal('route', vi.fn((name: string) => `/route/${name}`));
    });

    it('deduplicates and validates positive integer ids', () => {
        expect(normalizeSnapshotIds([3, 1, 3, 0, -2, 2.5, 2])).toEqual([3, 1, 2]);
        expect(chunkMenuIds([1, 2, 3, 4, 5], 2)).toEqual([[1, 2], [3, 4], [5]]);
    });

    it('accepts full menu objects from the snapshot endpoint', async () => {
        axiosMock.get.mockResolvedValue({ data: { menus: [fullMenu] } });

        await expect(fetchMenuSnapshot([1])).resolves.toEqual([fullMenu]);
    });

    it('chunks snapshot requests at 200 ids', async () => {
        const ids = Array.from({ length: 201 }, (_, index) => index + 1);
        axiosMock.get.mockResolvedValue({ data: { menus: [] } });

        await fetchMenuSnapshot(ids);

        expect(axiosMock.get).toHaveBeenCalledTimes(2);
        expect(axiosMock.get).toHaveBeenNthCalledWith(
            1,
            '/route/customer.menu.snapshot',
            expect.objectContaining({ params: { ids: ids.slice(0, 200).join(',') } }),
        );
        expect(axiosMock.get).toHaveBeenNthCalledWith(
            2,
            '/route/customer.menu.snapshot',
            expect.objectContaining({ params: { ids: '201' } }),
        );
    });

    it('throws on malformed responses so callers keep their last snapshot', async () => {
        axiosMock.get.mockResolvedValue({ data: { unexpected: true } });

        await expect(fetchMenuSnapshot([1])).rejects.toThrow('Respons snapshot menu tidak valid.');
    });

    it.each([
        ['missing id', { ...fullMenu, id: undefined }],
        ['zero id', { ...fullMenu, id: 0 }],
        ['string category_id', { ...fullMenu, category_id: '1' }],
        ['non-string name', { ...fullMenu, name: null }],
        ['string price', { ...fullMenu, price: '18000' }],
        ['undefined discounted_price', { ...fullMenu, discounted_price: undefined }],
        ['number image', { ...fullMenu, image: 123 }],
        ['non-string status', { ...fullMenu, status: 1 }],
        ['string available_servings', { ...fullMenu, available_servings: '5' }],
        ['non-boolean is_available', { ...fullMenu, is_available: 'true' }],
        ['null availability_status', { ...fullMenu, availability_status: null }],
    ])('rejects a snapshot entry with %s instead of filtering it out', async (_label, entry) => {
        axiosMock.get.mockResolvedValue({ data: { menus: [fullMenu, entry] } });

        await expect(fetchMenuSnapshot([1, 2])).rejects.toThrow('Respons snapshot menu tidak valid.');
    });

    it('recognizes aborted or canceled requests', () => {
        expect(isRequestCanceled({ code: 'ERR_CANCELED' })).toBe(true);
        expect(isRequestCanceled({ name: 'AbortError' })).toBe(true);
        expect(isRequestCanceled(new Error('network'))).toBe(false);
    });
});
