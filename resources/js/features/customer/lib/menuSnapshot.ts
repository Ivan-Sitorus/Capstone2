/**
 * Snapshot menu ringan untuk polling kartu terlihat dan refresh keranjang.
 *
 * Data: `GET /pelanggan/menu/snapshot?ids=1,2,...` (maks 200 ID per request).
 * Side effects: HTTP GET; daftar ID yang lebih panjang dipecah menjadi beberapa
 * request beratap sama agar payload server tetap terbatas.
 */
import axios from 'axios';
import { isRecord } from '@/features/customer/lib/guards';
import type { Menu } from '@/types/models';

export const MENU_SNAPSHOT_MAX_IDS = 200;

export const MENU_POLL_INTERVAL_MS = 60_000;

export function chunkMenuIds(ids: readonly number[], size = MENU_SNAPSHOT_MAX_IDS): number[][] {
    const safeSize = Math.max(1, Math.floor(size));
    const chunks: number[][] = [];

    for (let index = 0; index < ids.length; index += safeSize) {
        chunks.push(ids.slice(index, index + safeSize));
    }

    return chunks;
}

export function normalizeSnapshotIds(ids: readonly number[]): number[] {
    const unique = new Set<number>();

    ids.forEach((id) => {
        if (Number.isInteger(id) && id > 0) unique.add(id);
    });

    return Array.from(unique);
}

function parseSnapshotMenus(data: unknown): Menu[] {
    if (!isRecord(data) || !Array.isArray(data.menus)) {
        throw new Error('Respons snapshot menu tidak valid.');
    }

    return data.menus.filter(
        (item): item is Menu => isRecord(item) && typeof item.id === 'number' && typeof item.name === 'string',
    );
}

export function isRequestCanceled(error: unknown): boolean {
    if (!isRecord(error)) return false;

    return (
        error.code === 'ERR_CANCELED' ||
        error.name === 'CanceledError' ||
        error.name === 'AbortError'
    );
}

/**
 * Ambil snapshot menu untuk ID tertentu, dipecah per 200 ID.
 *
 * Respons yang gagal di-parse melempar error agar pemanggil mempertahankan
 * state terakhir alih-alih menandai semua item tidak tersedia.
 */
export async function fetchMenuSnapshot(ids: readonly number[], signal?: AbortSignal): Promise<Menu[]> {
    const uniqueIds = normalizeSnapshotIds(ids);

    if (uniqueIds.length === 0) return [];

    const chunks = chunkMenuIds(uniqueIds);
    const responses = await Promise.all(
        chunks.map((chunk) =>
            axios.get<unknown>(route('customer.menu.snapshot'), {
                params: { ids: chunk.join(',') },
                ...(signal ? { signal } : {}),
            }),
        ),
    );

    return responses.flatMap((response) => parseSnapshotMenus(response.data));
}
