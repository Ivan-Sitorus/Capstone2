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

describe('menuSnapshot helper', () => {
    beforeEach(() => {
        axiosMock.get.mockReset();
        vi.stubGlobal('route', vi.fn((name: string) => `/route/${name}`));
    });

    it('deduplicates and validates positive integer ids', () => {
        expect(normalizeSnapshotIds([3, 1, 3, 0, -2, 2.5, 2])).toEqual([3, 1, 2]);
        expect(chunkMenuIds([1, 2, 3, 4, 5], 2)).toEqual([[1, 2], [3, 4], [5]]);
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

    it('recognizes aborted or canceled requests', () => {
        expect(isRequestCanceled({ code: 'ERR_CANCELED' })).toBe(true);
        expect(isRequestCanceled({ name: 'AbortError' })).toBe(true);
        expect(isRequestCanceled(new Error('network'))).toBe(false);
    });
});
