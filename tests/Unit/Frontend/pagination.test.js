import assert from 'node:assert/strict';
import test from 'node:test';
import { ELLIPSIS, pageHref, pageItems, withPreservedQuery } from '../../../resources/js/lib/pagination.js';

test('pageItems keeps first, last, and a window around the current page', () => {
    assert.deepEqual(pageItems(1, 10), [1, 2, 3, 4, ELLIPSIS, 10]);
    assert.deepEqual(pageItems(5, 10), [1, ELLIPSIS, 4, 5, 6, ELLIPSIS, 10]);
    assert.deepEqual(pageItems(10, 10), [1, ELLIPSIS, 7, 8, 9, 10]);
});

test('pageItems lists every page when the list is short', () => {
    assert.deepEqual(pageItems(3, 5), [1, 2, 3, 4, 5]);
    assert.deepEqual(pageItems(1, 1), []);
});

test('pageHref changes only the page parameter and keeps filters', () => {
    assert.equal(
        pageHref('/kasir/order-history?search=budi&page=2', 3),
        '/kasir/order-history?search=budi&page=3',
    );
    assert.equal(
        pageHref('/kasir/order-history?search=budi&page=3', 1),
        '/kasir/order-history?search=budi',
    );
});

test('withPreservedQuery appends missing current parameters to a cursor link', () => {
    const merged = withPreservedQuery(
        'http://localhost/kasir?cursor=abc&search=target',
        '/kasir?cursor=old&search=current&method=cash',
    );
    const url = new URL(merged);

    assert.equal(url.pathname, '/kasir');
    assert.equal(url.searchParams.get('cursor'), 'abc');
    assert.equal(url.searchParams.get('search'), 'target');
    assert.equal(url.searchParams.get('method'), 'cash');
});

test('withPreservedQuery returns null without a target URL', () => {
    assert.equal(withPreservedQuery(null, '/kasir?search=budi'), null);
});
