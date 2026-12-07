import { describe, expect, it } from 'vitest';
import { ELLIPSIS, pageHref, pageItems, withPreservedQuery } from '../../../resources/js/lib/pagination';

describe('pageItems', () => {
    it('keeps first, last, and a window around the current page', () => {
        expect(pageItems(1, 10)).toEqual([1, 2, 3, 4, ELLIPSIS, 10]);
        expect(pageItems(5, 10)).toEqual([1, ELLIPSIS, 4, 5, 6, ELLIPSIS, 10]);
        expect(pageItems(10, 10)).toEqual([1, ELLIPSIS, 7, 8, 9, 10]);
    });

    it('lists every page when the list is short', () => {
        expect(pageItems(3, 5)).toEqual([1, 2, 3, 4, 5]);
        expect(pageItems(1, 1)).toEqual([]);
        expect(pageItems(1, 7)).toEqual([1, 2, 3, 4, 5, 6, 7]);
    });
});

describe('pageHref', () => {
    it('changes only the page parameter and keeps filters', () => {
        expect(pageHref('/kasir/order-history?search=budi&page=2', 3)).toBe('/kasir/order-history?search=budi&page=3');
        expect(pageHref('/kasir/order-history?search=budi&page=3', 1)).toBe('/kasir/order-history?search=budi');
    });

    it('preserves the hash fragment', () => {
        expect(pageHref('/kasir?search=budi#hasil', 2)).toBe('/kasir?search=budi&page=2#hasil');
    });
});

describe('withPreservedQuery', () => {
    it('appends missing current parameters to a cursor link', () => {
        const merged = withPreservedQuery(
            'http://localhost/kasir?cursor=abc&search=target',
            '/kasir?cursor=old&search=current&method=cash',
        );
        const url = new URL(merged as string);

        expect(url.pathname).toBe('/kasir');
        expect(url.searchParams.get('cursor')).toBe('abc');
        expect(url.searchParams.get('search')).toBe('target');
        expect(url.searchParams.get('method')).toBe('cash');
    });

    it('returns null without a target URL', () => {
        expect(withPreservedQuery(null, '/kasir?search=budi')).toBeNull();
        expect(withPreservedQuery(undefined, '/kasir?search=budi')).toBeNull();
    });

    it('keeps relative target URLs relative', () => {
        expect(withPreservedQuery('/kasir?cursor=next', '/kasir?search=budi&method=cash')).toBe(
            '/kasir?cursor=next&search=budi&method=cash',
        );
    });
});
