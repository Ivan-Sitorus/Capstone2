/**
 * Normalisasi ketersediaan menu dari server.
 *
 * `available_servings === null` berarti menu tidak punya resep / stok tidak
 * dilacak, jadi menu tetap tersedia. Angka 0 berarti habis. `is_available`
 * adalah sumber kebenaran bila server mengirimnya; menu yang hilang dari peta
 * ketersediaan juga dianggap habis.
 *
 * `label` is the cashier-facing copy ("Sisa n" / "Habis"). Customer surfaces
 * only render it while sold out, so they never show a remaining count.
 */
export function getMenuAvailability(menu) {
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

/**
 * Batas jumlah yang boleh ada di keranjang untuk satu menu. `undefined`
 * berarti tanpa batas (stok tidak dilacak).
 */
export function maxQuantityFor(menu) {
    const availability = getMenuAvailability(menu);

    if (!availability.available) {
        return 0;
    }

    return availability.servings === null ? undefined : availability.servings;
}
