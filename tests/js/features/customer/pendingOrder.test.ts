import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    PENDING_ORDER_STORAGE_KEY,
    forgetPendingOrder,
    readPendingOrder,
    reconcilePendingOrder,
    rememberPendingOrder,
} from '@/features/customer/lib/pendingOrder';

function stored(): unknown {
    const raw = window.sessionStorage.getItem(PENDING_ORDER_STORAGE_KEY);
    return raw ? JSON.parse(raw) : null;
}

describe('pendingOrder storage', () => {
    beforeEach(() => {
        window.sessionStorage.clear();
    });

    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('prefers the route-safe public_id and order_code', () => {
        rememberPendingOrder({
            id: 99,
            public_id: '01JPUBLIC0000000000000000',
            order_id: '01JALIAS0000000000000000',
            order_code: 'ORD-99',
            code: 'LEGACY',
        });

        expect(stored()).toEqual({ id: '01JPUBLIC0000000000000000', code: 'ORD-99' });
        expect(readPendingOrder()).toEqual({ id: '01JPUBLIC0000000000000000', code: 'ORD-99' });
    });

    it('falls back to the order_id alias, numeric id, and code alias', () => {
        rememberPendingOrder({ order_id: '01JALIAS0000000000000000', code: 'LEGACY' });
        expect(readPendingOrder()).toEqual({ id: '01JALIAS0000000000000000', code: 'LEGACY' });

        rememberPendingOrder({ id: 42, order_code: 'ORD-42' });
        expect(readPendingOrder()).toEqual({ id: '42', code: 'ORD-42' });
    });

    it('ignores payloads without any usable id or code', () => {
        rememberPendingOrder({});
        expect(stored()).toBeNull();

        rememberPendingOrder(null as never);
        expect(stored()).toBeNull();

        rememberPendingOrder({ id: null, public_id: null, order_code: null });
        expect(stored()).toBeNull();
    });

    it('returns null for missing, malformed, or non-object storage', () => {
        expect(readPendingOrder()).toBeNull();

        window.sessionStorage.setItem(PENDING_ORDER_STORAGE_KEY, 'bukan json');
        expect(readPendingOrder()).toBeNull();

        window.sessionStorage.setItem(PENDING_ORDER_STORAGE_KEY, '"string"');
        expect(readPendingOrder()).toBeNull();

        window.sessionStorage.setItem(PENDING_ORDER_STORAGE_KEY, '{}');
        expect(readPendingOrder()).toBeNull();
    });

    it('forgets the marker', () => {
        rememberPendingOrder({ public_id: '01JX', order_code: 'ORD-X' });
        expect(stored()).not.toBeNull();

        forgetPendingOrder();
        expect(stored()).toBeNull();
    });

    it('survives storage write/read/remove failures', () => {
        vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
            throw new Error('quota');
        });
        expect(() => rememberPendingOrder({ public_id: '01JX' })).not.toThrow();

        vi.restoreAllMocks();
        window.sessionStorage.setItem(PENDING_ORDER_STORAGE_KEY, JSON.stringify({ id: '01JX', code: 'X' }));

        vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
            throw new Error('blocked');
        });
        expect(readPendingOrder()).toBeNull();

        vi.restoreAllMocks();
        vi.spyOn(Storage.prototype, 'removeItem').mockImplementation(() => {
            throw new Error('blocked');
        });
        expect(() => forgetPendingOrder()).not.toThrow();
    });
});

describe('reconcilePendingOrder', () => {
    const clearCart = vi.fn();

    beforeEach(() => {
        window.sessionStorage.clear();
        clearCart.mockClear();
    });

    afterEach(() => {
        vi.restoreAllMocks();
    });

    it('does nothing without a marker or a matching order', () => {
        reconcilePendingOrder([{ public_id: '01JOTHER', status: 'processing' }], clearCart);
        expect(clearCart).not.toHaveBeenCalled();

        rememberPendingOrder({ public_id: '01JMINE', order_code: 'ORD-MINE' });
        reconcilePendingOrder([{ public_id: '01JOTHER', status: 'processing' }], clearCart);
        expect(clearCart).not.toHaveBeenCalled();
        expect(readPendingOrder()).not.toBeNull();

        reconcilePendingOrder('bukan array' as never, clearCart);
        expect(clearCart).not.toHaveBeenCalled();
    });

    it.each(['processing', 'completed'])('clears the cart and marker when the order is %s', (status) => {
        rememberPendingOrder({ public_id: '01JMINE', order_code: 'ORD-MINE' });

        reconcilePendingOrder([{ public_id: '01JOTHER', status: 'pending' }, { public_id: '01JMINE', status }], clearCart);

        expect(clearCart).toHaveBeenCalledTimes(1);
        expect(readPendingOrder()).toBeNull();
    });

    it.each(['cancelled', 'unpaid'])('forgets the marker but keeps the cart when the order is %s', (status) => {
        rememberPendingOrder({ public_id: '01JMINE' });

        reconcilePendingOrder([{ public_id: '01JMINE', status }], clearCart);

        expect(clearCart).not.toHaveBeenCalled();
        expect(readPendingOrder()).toBeNull();
    });

    it('matches by order code when the ids differ and keeps pending orders pending', () => {
        rememberPendingOrder({ order_code: 'ORD-MINE' });

        reconcilePendingOrder([{ public_id: '01JNEW', order_code: 'ORD-MINE', status: 'pending' }], clearCart);
        expect(clearCart).not.toHaveBeenCalled();
        expect(readPendingOrder()).not.toBeNull();

        reconcilePendingOrder([{ public_id: '01JNEW', order_code: 'ORD-MINE', status: 'PROCESSING' }], clearCart);
        expect(clearCart).toHaveBeenCalledTimes(1);
        expect(readPendingOrder()).toBeNull();
    });

    it('ignores malformed rows while searching for a match', () => {
        rememberPendingOrder({ public_id: '01JMINE' });

        reconcilePendingOrder([null, 'row', { public_id: '01JOTHER', status: null }], clearCart);
        expect(clearCart).not.toHaveBeenCalled();
    });
});
