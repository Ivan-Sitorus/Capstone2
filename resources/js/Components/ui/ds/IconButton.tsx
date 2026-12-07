import type { ComponentPropsWithoutRef, ReactNode } from 'react';
import { forwardRef } from 'react';
import { cx } from './utils';

export type IconButtonVariant = 'default' | 'ghost' | 'inverse';

export type IconButtonSize = 'md' | 'sm';

export type IconButtonProps = Omit<ComponentPropsWithoutRef<'button'>, 'type'> & {
    /** Wajib: nama aksesibel untuk tombol ikon. */
    label: string;
    variant?: IconButtonVariant;
    size?: IconButtonSize;
    className?: string;
    children?: ReactNode;
    type?: 'button' | 'submit' | 'reset';
};

/** Tombol ikon; `label` wajib untuk nama aksesibel. */
const IconButton = forwardRef<HTMLButtonElement, IconButtonProps>(function IconButton(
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
