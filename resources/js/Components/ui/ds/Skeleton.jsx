import { cx } from './utils';

/** Placeholder loading dengan animasi shimmer (menghormati prefers-reduced-motion). */
export default function Skeleton({
    width = '100%',
    height = 16,
    radius = 'var(--radius-sm)',
    circle = false,
    className,
    style,
    ...rest
}) {
    return (
        <span
            className={cx('ds-skeleton', className)}
            aria-hidden="true"
            style={{
                display: 'block',
                width,
                height: circle ? width : height,
                borderRadius: circle ? '50%' : radius,
                ...style,
            }}
            {...rest}
        />
    );
}
