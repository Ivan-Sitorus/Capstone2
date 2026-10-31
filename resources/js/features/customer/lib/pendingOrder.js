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

export const PENDING_ORDER_STORAGE_KEY = 'minepos_customer_pending_order';

const SETTLED_STATUSES = new Set(['processing', 'completed']);
const CLOSED_STATUSES = new Set(['cancelled', 'unpaid']);

function getSessionStorage() {
    if (typeof window === 'undefined') return null;

    try {
        return window.sessionStorage;
    } catch (_) {
        return null;
    }
}

function normalizeOrder(order) {
    if (!order || typeof order !== 'object') return null;

    const id = order.id ?? order.order_id ?? null;
    const code = order.order_code ?? order.code ?? null;

    if (id == null && code == null) return null;

    return {
        id: id == null ? null : String(id),
        code: code == null ? null : String(code),
    };
}

/** Simpan pesanan aktif yang belum dikonfirmasi. */
export function rememberPendingOrder(order) {
    const normalized = normalizeOrder(order);
    if (!normalized) return;

    try {
        getSessionStorage()?.setItem(PENDING_ORDER_STORAGE_KEY, JSON.stringify(normalized));
    } catch (_) {
        /* storage penuh/diblokir: keranjang tetap jalan in-memory */
    }
}

export function readPendingOrder() {
    try {
        const raw = getSessionStorage()?.getItem(PENDING_ORDER_STORAGE_KEY);
        if (!raw) return null;

        return normalizeOrder(JSON.parse(raw));
    } catch (_) {
        return null;
    }
}

export function forgetPendingOrder() {
    try {
        getSessionStorage()?.removeItem(PENDING_ORDER_STORAGE_KEY);
    } catch (_) {
        /* best-effort */
    }
}

function matchesPending(order, pending) {
    if (!order || typeof order !== 'object') return false;

    const id = order.id ?? order.order_id ?? null;
    const code = order.order_code ?? order.code ?? null;

    return (
        (pending.id != null && id != null && String(id) === pending.id) ||
        (pending.code != null && code != null && String(code) === pending.code)
    );
}

function statusOf(order) {
    return typeof order?.status === 'string' ? order.status.toLowerCase() : '';
}

/**
 * Cocokkan daftar pesanan dari server dengan penanda sesi.
 *
 * - processing/completed: keranjang dikosongkan dan penanda dihapus;
 * - cancelled/unpaid: keranjang dipertahankan, penanda dihapus karena tidak
 *   akan pernah berubah menjadi sukses lagi.
 */
export function reconcilePendingOrder(orders, clearCart) {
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
