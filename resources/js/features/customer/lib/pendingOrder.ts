/**
 * Penanda pesanan yang menunggu konfirmasi pembayaran.
 *
 * Keranjang tidak lagi dikosongkan saat pesanan dibuat atau saat metode bayar
 * dipilih. Id/kode pesanan disimpan di sessionStorage supaya permukaan status
 * (riwayat, status pesanan, status QRIS) dapat memvalidasi ulang pesanan itu
 * dan baru mengosongkan keranjang setelah kasir memproses/menyelesaikan.
 *
 * Data: sessionStorage `minepos_customer_pending_order`.
 * Side effects: menulis/menghapus sessionStorage, memanggil `clearCart` saat
 * pesanan cocok sudah diproses atau selesai.
 */
import { isRecord } from './guards';

export const PENDING_ORDER_STORAGE_KEY = 'minepos_customer_pending_order';

const SETTLED_STATUSES = new Set<string>(['processing', 'completed']);
const CLOSED_STATUSES = new Set<string>(['cancelled', 'unpaid']);

export interface PendingOrder {
    id: string | null;
    code: string | null;
}

/** Bentuk longgar yang diterima dari response order / props halaman. */
export interface PendingOrderSource {
    /** Primary key internal; hanya fallback bila ID publik tidak tersedia. */
    id?: number | null;
    /** Route-safe order identifier (`ULID`). */
    public_id?: string | null;
    /** Alias route-safe lama dari response checkout. */
    order_id?: string | null;
    code?: string | null;
    order_code?: string | null;
}

function getSessionStorage(): Storage | null {
    if (typeof window === 'undefined') return null;

    try {
        return window.sessionStorage;
    } catch (_) {
        return null;
    }
}

function normalizeOrder(order: unknown): PendingOrder | null {
    if (!isRecord(order)) return null;

    // Simpan ID route-safe lebih dulu; `id` numerik hanya fallback terakhir.
    const id = order.public_id ?? order.order_id ?? order.id ?? null;
    const code = order.order_code ?? order.code ?? null;

    if (id == null && code == null) return null;

    return {
        id: id == null ? null : String(id),
        code: code == null ? null : String(code),
    };
}

/** Simpan pesanan aktif yang belum dikonfirmasi. */
export function rememberPendingOrder(order: PendingOrderSource): void {
    const normalized = normalizeOrder(order);
    if (!normalized) return;

    try {
        getSessionStorage()?.setItem(PENDING_ORDER_STORAGE_KEY, JSON.stringify(normalized));
    } catch (_) {
        /* storage penuh/diblokir: keranjang tetap jalan in-memory */
    }
}

export function readPendingOrder(): PendingOrder | null {
    try {
        const raw = getSessionStorage()?.getItem(PENDING_ORDER_STORAGE_KEY);
        if (!raw) return null;

        const parsed: unknown = JSON.parse(raw);

        return normalizeOrder(parsed);
    } catch (_) {
        return null;
    }
}

export function forgetPendingOrder(): void {
    try {
        getSessionStorage()?.removeItem(PENDING_ORDER_STORAGE_KEY);
    } catch (_) {
        /* best-effort */
    }
}

function matchesPending(order: unknown, pending: PendingOrder): boolean {
    if (!isRecord(order)) return false;

    // Bandingkan dengan ID route-safe yang sama dengan yang disimpan.
    const id = order.public_id ?? order.order_id ?? order.id ?? null;
    const code = order.order_code ?? order.code ?? null;

    return (
        (pending.id != null && id != null && String(id) === pending.id) ||
        (pending.code != null && code != null && String(code) === pending.code)
    );
}

function statusOf(order: unknown): string {
    return isRecord(order) && typeof order.status === 'string' ? order.status.toLowerCase() : '';
}

/**
 * Cocokkan daftar pesanan dari server dengan penanda sesi.
 *
 * - processing/completed: keranjang dikosongkan dan penanda dihapus;
 * - cancelled/unpaid: keranjang dipertahankan, penanda dihapus karena tidak
 *   akan pernah berubah menjadi sukses lagi.
 */
export function reconcilePendingOrder(orders: readonly unknown[], clearCart: () => void): void {
    const pending = readPendingOrder();
    if (!pending || !Array.isArray(orders)) return;

    const matched = orders.find((order) => matchesPending(order, pending));
    if (!matched) return;

    const status = statusOf(matched);

    if (SETTLED_STATUSES.has(status)) {
        clearCart();
        forgetPendingOrder();
        return;
    }

    if (CLOSED_STATUSES.has(status)) {
        forgetPendingOrder();
    }
}
