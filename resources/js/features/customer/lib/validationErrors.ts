/**
 * Penerjemah galat keranjang ke bahasa Indonesia yang bisa dibaca pelanggan.
 *
 * Server mengirim kunci mentah seperti `items.0.quantity`; kunci itu tidak
 * pernah ditampilkan. Semua hasil fungsi ini adalah kalimat siap tampil.
 */
import { formatNumber } from '@/helpers';
import { normalizeMaxItemQuantity } from './cartRules';
import { isRecord } from './guards';

const GENERIC_ERROR = 'Terjadi kesalahan. Coba lagi.';
const NETWORK_ERROR = 'Tidak dapat menghubungi server. Periksa koneksi lalu coba lagi.';
const QUANTITY_PATTERN = /items(\.\d+)?\.quantity/i;

interface FieldError {
    field: string;
    message: string;
}

function flattenMessages(value: unknown): string[] {
    if (typeof value === 'string') {
        return value.trim() === '' ? [] : [value.trim()];
    }

    if (Array.isArray(value)) {
        return value.flatMap(flattenMessages);
    }

    if (isRecord(value)) {
        return Object.values(value).flatMap(flattenMessages);
    }

    return [];
}

function collectFieldErrors(errors: unknown): FieldError[] {
    if (!isRecord(errors)) {
        return [];
    }

    return Object.entries(errors).flatMap(([field, value]) =>
        flattenMessages(value).map((message) => ({ field, message })),
    );
}

function isQuantityError(entry: FieldError): boolean {
    return (
        QUANTITY_PATTERN.test(entry.field) ||
        (/quantity/i.test(entry.message) && /(max|maximum|greater|melebihi|maksimal)/i.test(entry.message))
    );
}

function isStockError(entry: FieldError): boolean {
    return /stok|stock/i.test(entry.message);
}

function isTableError(entry: FieldError): boolean {
    return /(^|\.)table(_code|_id)?$/i.test(entry.field) || /meja|table/i.test(entry.message);
}

function isMenuUnavailableError(entry: FieldError): boolean {
    return /tidak tersedia|unavailable|menu .*tidak/i.test(entry.message);
}

function safeFallbackMessage(entries: FieldError[]): string {
    const indonesian = /(tidak|wajib|harus|minimal|maksimal|meja|stok|menu|jumlah|pesanan|silakan|gagal)/i;

    return (
        entries
            .map((entry) => entry.message)
            .find(
                (message) => indonesian.test(message) && !QUANTITY_PATTERN.test(message) && !/\bfield\b/i.test(message),
            ) ?? GENERIC_ERROR
    );
}

/**
 * Ambil pesan galat API apa adanya; jatuh ke fallback bila pesan bukan string.
 * Dipakai aksi pembayaran yang hanya butuh `response.data.message`.
 */
export function extractApiErrorMessage(error: unknown, fallback: string): string {
    if (!isRecord(error) || !isRecord(error.response)) return fallback;

    const data = error.response.data;
    if (!isRecord(data)) return fallback;

    return typeof data.message === 'string' ? data.message : fallback;
}

/**
 * @param error galat axios / fetch.
 * @param options batas kuantitas global untuk pesan batas.
 * @returns kalimat Indonesia yang siap ditampilkan.
 */
export function resolveCartError(error: unknown, options: { maxItemQuantity?: number | string | null } = {}): string {
    const maxItemQuantity = normalizeMaxItemQuantity(options.maxItemQuantity);
    const response = isRecord(error) && isRecord(error.response) ? error.response : null;
    const status = response && typeof response.status === 'number' ? response.status : undefined;
    const data = response?.data;
    const message = isRecord(data) && typeof data.message === 'string' ? data.message : '';
    const fieldErrors = collectFieldErrors(isRecord(data) ? data.errors : undefined);

    if (fieldErrors.some(isQuantityError) || /jumlah per (item|menu) maksimal|maksimal [\d.]+ porsi/i.test(message)) {
        return `Jumlah per item maksimal ${formatNumber(maxItemQuantity)} porsi.`;
    }

    if (fieldErrors.some(isStockError) || /stok habis|stok tidak cukup/i.test(message)) {
        return 'Stok menu tidak mencukupi. Kurangi jumlah item lalu coba lagi.';
    }

    if (fieldErrors.some(isTableError)) {
        return 'Meja tidak valid. Silakan scan ulang QR meja.';
    }

    if (status === 409 || fieldErrors.some(isMenuUnavailableError) || /tidak tersedia|unavailable/i.test(message)) {
        return 'Menu sudah tidak tersedia. Hapus menu tersebut dari keranjang lalu coba lagi.';
    }

    if (!response) {
        return NETWORK_ERROR;
    }

    if (fieldErrors.length > 0) {
        return safeFallbackMessage(fieldErrors);
    }

    if (/stok/i.test(message)) {
        return 'Stok menu tidak mencukupi. Kurangi jumlah item lalu coba lagi.';
    }

    if (/meja/i.test(message)) {
        return 'Meja tidak valid. Silakan scan ulang QR meja.';
    }

    return GENERIC_ERROR;
}
