import { forwardRef } from 'react';
import { cx } from './utils';

/** Tombol ikon; `label` wajib untuk nama aksesibel. */
const IconButton = forwardRef(function IconButton(
    { label, variant = 'default', size = 'md', className, children, type = 'button', ...rest },
    ref,
) {
    return (
        <button
            ref={ref}
            type={type}
            className={cx('ds-icon-btn', className)}
            data-variant={variant}
            data-size={size}
            aria-label={label}
            title={label}
            {...rest}
        >
            {children}
        </button>
    );
});

export default IconButton;
