import type { ComponentPropsWithoutRef, ReactNode } from 'react';
import { cx } from './utils';

export type ToastTone = 'info' | 'success' | 'danger';

export interface ToastProps extends ComponentPropsWithoutRef<'div'> {
    tone?: ToastTone;
    icon?: ReactNode;
    className?: string;
}

/** Toast ringan; diposisikan oleh .ds-toast-region di layout. */
export default function Toast({ tone = 'info', icon, children, className, ...rest }: ToastProps) {
    return (
        <div className={cx('ds-toast', className)} data-tone={tone} role="status" {...rest}>
            {icon}
            <span>{children}</span>
        </div>
    );
}

export interface ToastRegionProps {
    children?: ReactNode;
}

export function ToastRegion({ children }: ToastRegionProps) {
    return (
        <div className="ds-toast-region" aria-live="polite" aria-atomic="false">
            {children}
        </div>
    );
}
