/**
 * Identitas pelanggan anonim yang disimpan di sessionStorage.
 *
 * Data: sessionStorage `minepos_customer`.
 * Side effects: membaca sessionStorage; fungsi ini tidak menulis.
 *
 * Semua field opsional karena data berasal dari storage yang dapat rusak atau
 * ditulis versi lama. Halaman tetap memvalidasi field yang dibutuhkannya
 * (mis. `name` wajib sebelum masuk menu).
 */
import { isRecord } from './guards';

export const CUSTOMER_SESSION_KEY = 'minepos_customer';

export interface CustomerSession {
    name?: string;
    phone?: string;
    hasDiscountAccess?: boolean;
    tableCode?: string | null;
    tableNumber?: string | null;
}

/** Persempit payload `JSON.parse()` menjadi sesi pelanggan yang aman dibaca. */
export function parseCustomerSession(raw: unknown): CustomerSession | null {
    if (!isRecord(raw)) return null;

    const session: CustomerSession = {};

    if (typeof raw.name === 'string') session.name = raw.name;
    if (typeof raw.phone === 'string') session.phone = raw.phone;
    if (typeof raw.hasDiscountAccess === 'boolean') session.hasDiscountAccess = raw.hasDiscountAccess;
    if (typeof raw.tableCode === 'string') session.tableCode = raw.tableCode;
    if (raw.tableCode === null) session.tableCode = null;
    if (typeof raw.tableNumber === 'string') session.tableNumber = raw.tableNumber;
    if (raw.tableNumber === null) session.tableNumber = null;

    return session;
}

/** Baca sesi pelanggan; null saat SSR, storage diblokir, atau data rusak. */
export function readCustomerSession(): CustomerSession | null {
    if (typeof window === 'undefined') return null;

    try {
        const raw = window.sessionStorage.getItem(CUSTOMER_SESSION_KEY);
        if (!raw) return null;

        const parsed: unknown = JSON.parse(raw);

        return parseCustomerSession(parsed);
    } catch (_) {
        return null;
    }
}
