import { cx } from './utils';

/** Toast ringan; diposisikan oleh .ds-toast-region di layout. */
export default function Toast({ tone = 'info', icon, children, className, ...rest }) {
    return (
        <div className={cx('ds-toast', className)} data-tone={tone} role="status" {...rest}>
            {icon}
            <span>{children}</span>
        </div>
    );
}

export function ToastRegion({ children }) {
    return (
        <div className="ds-toast-region" aria-live="polite" aria-atomic="false">
            {children}
        </div>
    );
}
