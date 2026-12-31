/**
 * Identitas pelanggan anonim: cache sessionStorage untuk prefill/offline UI,
 * bukan sumber kebenaran. Sesi Laravel (props Inertia `customer`) yang
 * menentukan identitas, telepon, diskon, dan meja pelanggan.
 *
 * Data: sessionStorage `minepos_customer`.
 * Side effects: membaca/menulis sessionStorage dan POST sinkronisasi identitas.
 *
 * Semua field opsional karena data berasal dari storage yang dapat rusak atau
 * ditulis versi lama. Halaman tetap memvalidasi field yang dibutuhkannya
 * (nama minimal 2 karakter dan telepon 10–15 digit).
 */
import axios from 'axios';
import type { CustomerIdentity } from '@/types/shared';
import { isRecord } from './guards';

export const CUSTOMER_SESSION_KEY = 'minepos_customer';

export interface CustomerSession {
    name?: string;
    phone?: string;
    hasDiscountAccess?: boolean;
    tableCode?: string | null;
    tableNumber?: string | null;
}

/** Telepon pelanggan wajib berupa 10–15 digit angka (selaras validasi server). */
export function isValidCustomerPhone(phone: string | null | undefined): boolean {
    return typeof phone === 'string' && /^\d{10,15}$/.test(phone.trim());
}

/** Identitas cache dianggap lengkap bila nama terisi dan telepon valid. */
export function hasValidCustomerIdentity(
    session: CustomerSession | null | undefined,
): session is CustomerSession & { name: string; phone: string } {
    return (
        typeof session?.name === 'string' &&
        session.name.trim() !== '' &&
        typeof session.phone === 'string' &&
        isValidCustomerPhone(session.phone)
    );
}

/**
 * Server dianggap punya identitas lengkap bila `has_identity` true dan field
 * wajibnya valid; hanya dalam kondisi ini props server menimpa cache.
 */
export function hasServerCustomerIdentity(
    customer: CustomerIdentity | null | undefined,
): customer is CustomerIdentity & { name: string; phone: string } {
    return (
        customer?.has_identity === true &&
        typeof customer.name === 'string' &&
        customer.name.trim() !== '' &&
        isValidCustomerPhone(customer.phone)
    );
}

/**
 * Cache valid tetapi terikat ke meja lain daripada meja yang sudah diikat
 * server (props `customer.table_code`). Meja kosong pada salah satu sisi
 * tidak dianggap konflik.
 */
export function hasCachedTableMismatch(
    serverCustomer: CustomerIdentity | null | undefined,
    cached: CustomerSession | null | undefined,
): boolean {
    const serverTable = typeof serverCustomer?.table_code === 'string' ? serverCustomer.table_code.trim() : '';
    const cachedTable = typeof cached?.tableCode === 'string' ? cached.tableCode.trim() : '';

    return serverTable !== '' && cachedTable !== '' && serverTable !== cachedTable;
}

/** Persempit payload `JSON.parse()` menjadi sesi pelanggan yang aman dibaca. */
export function parseCustomerSession(raw: unknown): CustomerSession | null {
    if (!isRecord(raw)) return null;

    const session: CustomerSession = {};

    if (typeof raw.name === 'string') session.name = raw.name.trim();
    if (typeof raw.phone === 'string') session.phone = raw.phone.trim();
    if (typeof raw.hasDiscountAccess === 'boolean') session.hasDiscountAccess = raw.hasDiscountAccess;
    if (typeof raw.tableCode === 'string') session.tableCode = raw.tableCode.trim();
    if (raw.tableCode === null) session.tableCode = null;
    if (typeof raw.tableNumber === 'string') session.tableNumber = raw.tableNumber.trim();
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

/** Tulis cache identitas; kegagalan storage (private mode) diabaikan. */
export function writeCustomerSession(session: CustomerSession): void {
    if (typeof window === 'undefined') return;

    try {
        window.sessionStorage.setItem(CUSTOMER_SESSION_KEY, JSON.stringify(session));
    } catch (_) {
        // sessionStorage can be unavailable (private mode/privacy settings).
    }
}

/** Hapus cache identitas; kegagalan storage diabaikan. */
export function clearCustomerSession(): void {
    if (typeof window === 'undefined') return;

    try {
        window.sessionStorage.removeItem(CUSTOMER_SESSION_KEY);
    } catch (_) {
        // sessionStorage can be unavailable (private mode/privacy settings).
    }
}

/**
 * Gabungkan identitas server (kanonik) dengan cache lokal.
 *
 * Bila server sudah punya identitas lengkap, hasilnya selalu sesi server dan
 * ditulis ulang ke cache. Selain itu cache lama dikembalikan apa adanya agar
 * pemanggil dapat memutuskan sinkronisasi atau redirect.
 */
export function hydrateFromServerCustomer(
    serverCustomer: CustomerIdentity | null | undefined,
    cached: CustomerSession | null = readCustomerSession(),
): CustomerSession | null {
    if (!hasServerCustomerIdentity(serverCustomer)) return cached;

    const serverTableCode = serverCustomer.table_code?.trim() || null;
    const cachedTableCode = cached?.tableCode?.trim() || null;
    const serverTableNumber =
        serverCustomer.table_number != null ? String(serverCustomer.table_number).trim() || null : null;
    const cachedTableNumber = cached?.tableNumber?.trim() || null;

    const session: CustomerSession = {
        name: serverCustomer.name.trim(),
        phone: serverCustomer.phone.trim(),
        hasDiscountAccess: serverCustomer.has_discount_access === true,
        tableCode: serverTableCode ?? cachedTableCode ?? null,
        tableNumber: serverTableNumber ?? cachedTableNumber ?? null,
    };

    writeCustomerSession(session);
    return session;
}

/**
 * Sinkronkan identitas ke sesi Laravel. JSON + Accept application/json agar
 * validasi mengembalikan JSON; token CSRF dibaca axios dari cookie XSRF-TOKEN.
 */
export async function syncIdentityToServer(session: CustomerSession): Promise<void> {
    const customerName = typeof session.name === 'string' ? session.name.trim() : '';
    const phone = typeof session.phone === 'string' ? session.phone.trim() : '';
    const meja = typeof session.tableCode === 'string' ? session.tableCode.trim() || null : null;

    await axios.post(
        route('customer.identity.submit'),
        {
            customer_name: customerName,
            phone,
            meja,
            has_discount_access: session.hasDiscountAccess === true,
        },
        {
            headers: { Accept: 'application/json' },
            withCredentials: true,
            withXSRFToken: true,
        },
    );
}
