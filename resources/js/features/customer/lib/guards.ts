/**
 * Type guard untuk payload eksternal (sessionStorage, error axios).
 *
 * Semua data di boundary diperlakukan `unknown` lalu dipersempit dengan guard
 * ini, bukan `any`. Array sengaja bukan record agar pemanggil menanganinya
 * lebih dulu.
 */
export type UnknownRecord = Record<string, unknown>;

export function isRecord(value: unknown): value is UnknownRecord {
    return typeof value === 'object' && value !== null && !Array.isArray(value);
}
