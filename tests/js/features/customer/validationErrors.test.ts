import { describe, expect, it } from 'vitest';
import { extractApiErrorMessage, resolveCartError } from '@/features/customer/lib/validationErrors';

const NETWORK = 'Tidak dapat menghubungi server. Periksa koneksi lalu coba lagi.';
const GENERIC = 'Terjadi kesalahan. Coba lagi.';
const STOCK = 'Stok menu tidak mencukupi. Kurangi jumlah item lalu coba lagi.';
const TABLE = 'Meja tidak valid. Silakan scan ulang QR meja.';
const UNAVAILABLE = 'Menu sudah tidak tersedia. Hapus menu tersebut dari keranjang lalu coba lagi.';

describe('extractApiErrorMessage', () => {
    it('returns the server message when the axios error carries one', () => {
        expect(
            extractApiErrorMessage({ response: { data: { message: 'Pesanan ditolak.' } } }, 'Fallback'),
        ).toBe('Pesanan ditolak.');
    });

    it('returns the fallback for anything that is not an axios-shaped payload', () => {
        expect(extractApiErrorMessage(null, 'Fallback')).toBe('Fallback');
        expect(extractApiErrorMessage('error', 'Fallback')).toBe('Fallback');
        expect(extractApiErrorMessage({}, 'Fallback')).toBe('Fallback');
        expect(extractApiErrorMessage({ response: 'nope' }, 'Fallback')).toBe('Fallback');
        expect(extractApiErrorMessage({ response: { data: null } }, 'Fallback')).toBe('Fallback');
        expect(extractApiErrorMessage({ response: { data: { message: 42 } } }, 'Fallback')).toBe('Fallback');
    });
});

describe('resolveCartError', () => {
    it('reports a network problem when the error has no response', () => {
        expect(resolveCartError(new Error('Network Error'))).toBe(NETWORK);
        expect(resolveCartError(undefined)).toBe(NETWORK);
        expect(resolveCartError({ response: null })).toBe(NETWORK);
    });

    it('explains a per-item quantity limit using the configured ceiling', () => {
        const error = {
            response: {
                status: 422,
                data: { errors: { 'items.0.quantity': ['Jumlah melebihi batas'] } },
            },
        };

        expect(resolveCartError(error, { maxItemQuantity: 10 })).toBe('Jumlah per item maksimal 10 porsi.');
        expect(resolveCartError(error, { maxItemQuantity: '25000' })).toBe(
            'Jumlah per item maksimal 25.000 porsi.',
        );
        expect(resolveCartError(error)).toBe('Jumlah per item maksimal 999.999 porsi.');
    });

    it('maps a quantity message even when the field key is generic', () => {
        const error = {
            response: {
                status: 422,
                data: { errors: { quantity: ['Quantity must not be greater than 10'] } },
            },
        };

        expect(resolveCartError(error, { maxItemQuantity: 10 })).toBe('Jumlah per item maksimal 10 porsi.');
        expect(
            resolveCartError({
                response: { data: { message: 'Jumlah per menu maksimal 5 porsi' } },
            }),
        ).toBe('Jumlah per item maksimal 999.999 porsi.');
    });

    it('flattens nested and array error payloads before choosing a message', () => {
        const error = {
            response: {
                status: 422,
                data: {
                    errors: {
                        items: [{ quantity: ['  '] }, { quantity: ['Melebihi stok tersedia'] }],
                    },
                },
            },
        };

        expect(resolveCartError(error, { maxItemQuantity: 4 })).toBe(STOCK);
    });

    it('maps stock errors from either the field or the top-level message', () => {
        expect(
            resolveCartError({
                response: { status: 422, data: { errors: { items: ['Stok tidak cukup'] } } },
            }),
        ).toBe(STOCK);

        expect(resolveCartError({ response: { status: 422, data: { message: 'stok habis' } } })).toBe(STOCK);
    });

    it('maps table errors from field names and messages', () => {
        expect(
            resolveCartError({
                response: { status: 422, data: { errors: { table_code: ['Tidak dikenal'] } } },
            }),
        ).toBe(TABLE);

        expect(
            resolveCartError({
                response: { status: 422, data: { errors: { table_id: ['Tidak dikenal'] } } },
            }),
        ).toBe(TABLE);

        expect(
            resolveCartError({
                response: { status: 422, data: { errors: { meja: ['Meja tidak ada'] } } },
            }),
        ).toBe(TABLE);
    });

    it('maps a conflict and unavailable-menu wording to the unavailable message', () => {
        expect(resolveCartError({ response: { status: 409, data: {} } })).toBe(UNAVAILABLE);

        expect(
            resolveCartError({
                response: { status: 422, data: { errors: { items: ['Menu ini tidak tersedia'] } } },
            }),
        ).toBe(UNAVAILABLE);

        expect(
            resolveCartError({
                response: { status: 422, data: { message: 'Menu unavailable' } },
            }),
        ).toBe(UNAVAILABLE);
    });

    it('keeps a readable Indonesian field message instead of the generic fallback', () => {
        expect(
            resolveCartError({
                response: {
                    status: 422,
                    data: { errors: { customer_name: ['Nama pelanggan wajib diisi'] } },
                },
            }),
        ).toBe('Nama pelanggan wajib diisi');
    });

    it('rejects raw field keys and English-only fallbacks', () => {
        expect(
            resolveCartError({
                response: {
                    status: 422,
                    data: { errors: { customer_name: ['The field customer name is required'] } },
                },
            }),
        ).toBe(GENERIC);

        expect(
            resolveCartError({
                response: { status: 500, data: { errors: { server: ['Something went wrong'] } } },
            }),
        ).toBe(GENERIC);
    });

    it('uses top-level stock/table wording when no field errors exist', () => {
        expect(resolveCartError({ response: { status: 500, data: { message: 'Stok berkurang' } } })).toBe(STOCK);
        expect(resolveCartError({ response: { status: 500, data: { message: 'Meja berubah' } } })).toBe(TABLE);
        expect(resolveCartError({ response: { status: 500, data: { message: 'Gagal total' } } })).toBe(GENERIC);
    });
});
