import { cx } from './utils';

const TONE_BY_STATUS = {
    pending: 'warning',
    processing: 'info',
    confirmed: 'info',
    preparing: 'info',
    ready: 'success',
    completed: 'success',
    cancelled: 'danger',
    rejected: 'danger',
    unpaid: 'danger',
    paid: 'success',
};

/** Badge status; memetakan status pesanan ke tone yang konsisten. */
export default function Badge({
    tone,
    status,
    variant = 'soft',
    dot = true,
    className,
    children,
    ...rest
}) {
    const resolvedTone = tone ?? (status ? TONE_BY_STATUS[status] ?? 'neutral' : 'neutral');

    return (
        <span
            className={cx('ds-badge', className)}
            data-tone={resolvedTone}
            data-variant={variant}
            {...rest}
        >
            {dot && <span className="ds-badge__dot" aria-hidden="true" />}
            {children}
        </span>
    );
}
