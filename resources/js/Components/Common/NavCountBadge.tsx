/**
 * Visual-only count badge for navigation links.
 *
 * The parent link owns the accessible label (including the real count), so the
 * badge itself is hidden from assistive technology. Position is owned by the
 * parent via `className`; this component only renders the visual chip.
 */
export interface NavCountBadgeProps {
    count: number;
    /** Values above this render as `${max}+`. */
    max?: number;
    className?: string;
}

export default function NavCountBadge({ count, max = 9, className }: NavCountBadgeProps) {
    const numericCount = Number(count) || 0;
    const numericMax = Number(max) || 9;
    const display = numericCount > numericMax ? `${numericMax}+` : numericCount;

    return (
        <span className={className ? `nav-count-badge ${className}` : 'nav-count-badge'} aria-hidden="true">
            {display}
        </span>
    );
}
