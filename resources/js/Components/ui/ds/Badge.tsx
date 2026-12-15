import type { ComponentPropsWithoutRef, ReactNode } from 'react';
import { cx } from './utils';

/** Badge status; memetakan status pesanan ke tone yang konsisten. */
export type BadgeTone = 'success' | 'warning' | 'danger' | 'info' | 'brand' | 'neutral';

export type BadgeStatus =
    | 'submitted'
    | 'pending'
    | 'processing'
    | 'confirmed'
    | 'preparing'
    | 'ready'
    | 'completed'
    | 'cancelled'
    | 'rejected'
    | 'unpaid'
    | 'paid';

export type BadgeVariant = 'soft' | 'solid';

const TONE_BY_STATUS: Record<BadgeStatus, BadgeTone> = {
    submitted: 'warning',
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

export interface BadgeProps extends ComponentPropsWithoutRef<'span'> {
    tone?: BadgeTone;
    status?: BadgeStatus;
    variant?: BadgeVariant;
    dot?: boolean;
    className?: string;
    children?: ReactNode;
}

export default function Badge({
    tone,
    status,
    variant = 'soft',
    dot = true,
    className,
    children,
    ...rest
}: BadgeProps) {
    const resolvedTone = tone ?? (status ? TONE_BY_STATUS[status] : 'neutral');

    return (
        <span className={cx('ds-badge', className)} data-tone={resolvedTone} data-variant={variant} {...rest}>
            {dot && <span className="ds-badge__dot" aria-hidden="true" />}
            {children}
        </span>
    );
}
