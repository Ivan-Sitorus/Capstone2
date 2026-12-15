/**
 * Normalisasi ketersediaan menu dari server.
 *
 * `available_servings === null` berarti menu tidak punya resep / stok tidak
 * dilacak, jadi menu tetap tersedia. Angka 0 berarti habis. `is_available`
 * adalah sumber kebenaran bila server mengirimnya; menu yang hilang dari peta
 * ketersediaan juga dianggap habis.
 *
 * `label` is the cashier-facing copy ("Sisa n" / "Habis"). Customer surfaces
 * only care about `available`; they disable the order button without rendering
 * the label.
 */

/** Field ketersediaan minimum yang dibaca dari payload menu. */
export interface MenuAvailabilityInput {
    available_servings?: number | string | null;
    is_available?: boolean;
}

/** Hasil normalisasi ketersediaan menu. */
export interface MenuAvailability {
    available: boolean;
    servings: number | null;
    label: string | null;
}

export function getMenuAvailability(menu: MenuAvailabilityInput | null | undefined): MenuAvailability {
    const raw = menu?.available_servings;
    const parsed = raw === null || raw === undefined || raw === '' ? null : Number(raw);
    const servings = parsed === null || Number.isFinite(parsed) ? parsed : 0;
    const available = menu?.is_available !== false && (servings === null || servings > 0);

    return {
        available,
        servings,
        label: available ? (servings === null ? null : `Sisa ${servings}`) : 'Habis',
    };
}
