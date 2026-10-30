/**
 * Menggabungkan className tanpa tailwind-merge.
 * Primitive design system hanya memakai kelas BEM `.ds-*`.
 */
export function cx(...values) {
    return values.filter(Boolean).join(' ');
}
