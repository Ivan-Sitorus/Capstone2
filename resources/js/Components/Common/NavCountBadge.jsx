/**
 * Visual-only count badge for navigation links.
 *
 * The parent link owns the accessible label (including the real count), so the
 * badge itself is hidden from assistive technology. Position is owned by the
 * parent via `className`; this component only renders the visual chip.
 *
 * @param {object} props
 * @param {number} props.count
 * @param {number} [props.max] - values above this render as `${max}+`
 * @param {string} [props.className]
 */
export default function NavCountBadge({ count, max = 9, className }) {
    const numericCount = Number(count) || 0;
    const numericMax = Number(max) || 9;
    const display = numericCount > numericMax ? `${numericMax}+` : numericCount;

    return (
        <span
            className={className ? `nav-count-badge ${className}` : 'nav-count-badge'}
            aria-hidden="true"
        >
            {display}
        </span>
    );
}
