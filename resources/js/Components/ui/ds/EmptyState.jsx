import { cx } from './utils';

/** Empty state dengan slot ikon dan aksi. */
export default function EmptyState({ icon, title, description, action, className, children }) {
    return (
        <div className={cx('ds-empty', className)}>
            {icon && (
                <div className="ds-empty__icon" aria-hidden="true">
                    {icon}
                </div>
            )}
            <div>
                {title && <p className="ds-empty__title">{title}</p>}
                {description && <p className="ds-empty__desc">{description}</p>}
            </div>
            {action && <div className="ds-empty__action">{action}</div>}
            {children}
        </div>
    );
}
