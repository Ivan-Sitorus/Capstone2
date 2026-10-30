import { forwardRef } from 'react';
import { cx } from './utils';

/**
 * Tombol design system.
 * Varian & ukuran diatur lewat data-variant / data-size (lihat primitives.css).
 */
const Button = forwardRef(function Button(
    {
        as: Component = 'button',
        variant = 'primary',
        size = 'md',
        block = false,
        className,
        children,
        type,
        ...rest
    },
    ref,
) {
    const isNativeButton = Component === 'button';

    return (
        <Component
            ref={ref}
            className={cx('ds-btn', className)}
            data-variant={variant}
            data-size={size}
            data-block={block ? 'true' : undefined}
            {...(isNativeButton ? { type: type ?? 'button' } : {})}
            {...rest}
        >
            {children}
        </Component>
    );
});

export default Button;
