import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

const axiosMock = vi.hoisted(() => ({
    post: vi.fn(),
}));

const routeMock = vi.hoisted(() => vi.fn((name: string) => `/route/${name}`));

vi.mock('axios', () => ({
    default: axiosMock,
}));

import {
    CUSTOMER_SESSION_KEY,
    clearCustomerSession,
    hasCachedTableMismatch,
    hasServerCustomerIdentity,
    hasValidCustomerIdentity,
    hydrateFromServerCustomer,
    isValidCustomerPhone,
    parseCustomerSession,
    readCustomerSession,
    syncIdentityToServer,
    writeCustomerSession,
} from '@/features/customer/lib/customerSession';
import type { CustomerIdentity } from '@/types/shared';

const serverCustomer: CustomerIdentity = {
    name: 'Sari',
    phone: '081211112222',
    has_discount_access: true,
    has_identity: true,
    table_code: 'T02',
    table_number: 7,
};

describe('customerSession helpers', () => {
    beforeEach(() => {
        window.sessionStorage.clear();
        routeMock.mockClear();
        axiosMock.post.mockReset();
        axiosMock.post.mockResolvedValue({ data: { message: 'Identitas tersimpan.' } });
        vi.stubGlobal('route', routeMock);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('validates phones as 10-15 digits only', () => {
        expect(isValidCustomerPhone('0812000000')).toBe(true);
        expect(isValidCustomerPhone('081200000000000')).toBe(true);
        expect(isValidCustomerPhone('081200000')).toBe(false);
        expect(isValidCustomerPhone('0812000000000000')).toBe(false);
        expect(isValidCustomerPhone('0812-0000-0000')).toBe(false);
        expect(isValidCustomerPhone('')).toBe(false);
        expect(isValidCustomerPhone(null)).toBe(false);
        expect(isValidCustomerPhone(undefined)).toBe(false);
    });

    it('validates complete cached identity with trimmed name and phone', () => {
        expect(hasValidCustomerIdentity({ name: 'Budi', phone: '081200000000' })).toBe(true);
        expect(hasValidCustomerIdentity({ name: '  Budi  ', phone: ' 081200000000 ' })).toBe(true);
        expect(hasValidCustomerIdentity({ name: '', phone: '081200000000' })).toBe(false);
        expect(hasValidCustomerIdentity({ name: '   ', phone: '081200000000' })).toBe(false);
        expect(hasValidCustomerIdentity({ name: 'Budi', phone: '' })).toBe(false);
        expect(hasValidCustomerIdentity({ name: 'Budi', phone: '123' })).toBe(false);
        expect(hasValidCustomerIdentity({ name: 'Budi' })).toBe(false);
        expect(hasValidCustomerIdentity(null)).toBe(false);
    });

    it('detects cached table mismatch only when both server and cache tables are present and different', () => {
        const cached = { name: 'Budi', phone: '081200000000', tableCode: 'T01' };

        expect(hasCachedTableMismatch({ ...serverCustomer, has_identity: false, table_code: 'T02' }, cached)).toBe(
            true,
        );
        expect(
            hasCachedTableMismatch({ ...serverCustomer, table_code: ' T02 ' }, { ...cached, tableCode: ' T01 ' }),
        ).toBe(true);
        expect(hasCachedTableMismatch({ ...serverCustomer, table_code: 'T01' }, cached)).toBe(false);
        expect(hasCachedTableMismatch({ ...serverCustomer, table_code: null }, cached)).toBe(false);
        expect(hasCachedTableMismatch({ ...serverCustomer, table_code: '' }, cached)).toBe(false);
        expect(hasCachedTableMismatch({ ...serverCustomer, table_code: '   ' }, cached)).toBe(false);
        expect(hasCachedTableMismatch(serverCustomer, { ...cached, tableCode: null })).toBe(false);
        expect(hasCachedTableMismatch(serverCustomer, { ...cached, tableCode: '  ' })).toBe(false);
        expect(hasCachedTableMismatch(null, cached)).toBe(false);
    });

    it('trims whitespace when parsing cached session fields and preserves nulls', () => {
        expect(
            parseCustomerSession({
                name: '  Budi  ',
                phone: ' 081200000000 ',
                tableCode: ' T01 ',
                tableNumber: ' 5 ',
            }),
        ).toEqual({
            name: 'Budi',
            phone: '081200000000',
            tableCode: 'T01',
            tableNumber: '5',
        });
        expect(
            parseCustomerSession({ name: 'Budi', phone: '081200000000', tableCode: null, tableNumber: null }),
        ).toEqual({ name: 'Budi', phone: '081200000000', tableCode: null, tableNumber: null });
    });

    it('writes, reads, and clears the cached session', () => {
        writeCustomerSession({ name: 'Budi', phone: '081200000000', tableCode: 'T01' });

        expect(readCustomerSession()).toEqual({ name: 'Budi', phone: '081200000000', tableCode: 'T01' });

        clearCustomerSession();
        expect(readCustomerSession()).toBeNull();
        expect(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY)).toBeNull();
    });

    it('parses only known session fields', () => {
        expect(parseCustomerSession({ name: 'Budi', phone: 42, unknown: true })).toEqual({ name: 'Budi' });
        expect(parseCustomerSession('bukan objek')).toBeNull();
    });

    it('recognizes only complete server identity as canonical', () => {
        expect(hasServerCustomerIdentity(serverCustomer)).toBe(true);
        expect(hasServerCustomerIdentity({ ...serverCustomer, has_identity: false })).toBe(false);
        expect(hasServerCustomerIdentity({ ...serverCustomer, name: null })).toBe(false);
        expect(hasServerCustomerIdentity({ ...serverCustomer, phone: '123' })).toBe(false);
        expect(hasServerCustomerIdentity(null)).toBe(false);
    });

    it('hydrates and writes canonical server identity over cached values', () => {
        writeCustomerSession({ name: 'Lama', phone: '089999999999', tableCode: 'T09', tableNumber: '9' });

        const hydrated = hydrateFromServerCustomer(serverCustomer, readCustomerSession());

        expect(hydrated).toEqual({
            name: 'Sari',
            phone: '081211112222',
            hasDiscountAccess: true,
            tableCode: 'T02',
            tableNumber: '7',
        });
        expect(readCustomerSession()).toEqual(hydrated);
    });

    it('falls back to the cached session when server has no identity', () => {
        const cached = { name: 'Budi', phone: '081200000000', tableCode: 'T01' };

        expect(hydrateFromServerCustomer(null, cached)).toBe(cached);
        expect(hydrateFromServerCustomer({ ...serverCustomer, has_identity: false }, cached)).toBe(cached);
        expect(hydrateFromServerCustomer({ ...serverCustomer, phone: null }, cached)).toBe(cached);
        expect(window.sessionStorage.getItem(CUSTOMER_SESSION_KEY)).toBeNull();
    });

    it('merges missing server table fields with cached table fields', () => {
        const cached = { name: 'Lama', phone: '089999999999', tableCode: 'T01', tableNumber: '5' };

        const hydrated = hydrateFromServerCustomer({ ...serverCustomer, table_code: null, table_number: null }, cached);

        expect(hydrated).toMatchObject({ tableCode: 'T01', tableNumber: '5' });
    });

    it('trims identity fields before posting the sync payload', async () => {
        await syncIdentityToServer({
            name: '  Budi  ',
            phone: ' 081200000000 ',
            hasDiscountAccess: true,
            tableCode: ' T01 ',
        });

        expect(axiosMock.post).toHaveBeenCalledWith(
            '/route/customer.identity.submit',
            {
                customer_name: 'Budi',
                phone: '081200000000',
                meja: 'T01',
                has_discount_access: true,
            },
            expect.objectContaining({ withCredentials: true, withXSRFToken: true }),
        );
    });

    it('accepts and syncs a whitespace-padded raw session cache with trimmed payload', async () => {
        window.sessionStorage.setItem(
            CUSTOMER_SESSION_KEY,
            JSON.stringify({
                name: '  Budi  ',
                phone: ' 081200000000 ',
                hasDiscountAccess: true,
                tableCode: ' T01 ',
                tableNumber: ' 5 ',
            }),
        );

        const cached = readCustomerSession();

        expect(hasValidCustomerIdentity(cached)).toBe(true);
        expect(cached).toEqual({
            name: 'Budi',
            phone: '081200000000',
            hasDiscountAccess: true,
            tableCode: 'T01',
            tableNumber: '5',
        });

        await syncIdentityToServer(cached!);

        expect(axiosMock.post).toHaveBeenCalledWith(
            '/route/customer.identity.submit',
            {
                customer_name: 'Budi',
                phone: '081200000000',
                meja: 'T01',
                has_discount_access: true,
            },
            expect.objectContaining({ withCredentials: true, withXSRFToken: true }),
        );
    });

    it('posts identity JSON with CSRF-safe config to the identity endpoint', async () => {
        await syncIdentityToServer({
            name: 'Budi',
            phone: '081200000000',
            hasDiscountAccess: true,
            tableCode: 'T01',
        });

        expect(routeMock).toHaveBeenCalledWith('customer.identity.submit');
        expect(axiosMock.post).toHaveBeenCalledWith(
            '/route/customer.identity.submit',
            {
                customer_name: 'Budi',
                phone: '081200000000',
                meja: 'T01',
                has_discount_access: true,
            },
            {
                headers: { Accept: 'application/json' },
                withCredentials: true,
                withXSRFToken: true,
            },
        );
    });

    it('sends null meja and false discount for a session without those fields', async () => {
        await syncIdentityToServer({ name: 'Budi', phone: '081200000000' });

        expect(axiosMock.post).toHaveBeenCalledWith(
            '/route/customer.identity.submit',
            {
                customer_name: 'Budi',
                phone: '081200000000',
                meja: null,
                has_discount_access: false,
            },
            expect.any(Object),
        );
    });
});
