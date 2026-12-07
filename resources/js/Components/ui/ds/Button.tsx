import type { ComponentPropsWithoutRef, ComponentRef, ElementType, ReactNode, Ref } from 'react';
import { cx } from './utils';

/**
 * Tombol design system.
 * Varian & ukuran diatur lewat data-variant / data-size (lihat primitives.css).
 */
export type ButtonVariant = 'primary' | 'accent' | 'secondary' | 'ghost' | 'danger' | 'whatsapp';

export type ButtonSize = 'md' | 'sm' | 'lg';

interface ButtonOwnProps {
    variant?: ButtonVariant;
    size?: ButtonSize;
    block?: boolean;
    className?: string;
    children?: ReactNode;
    type?: 'button' | 'submit' | 'reset';
}

/**
 * Props tombol polimorfik: `as` mengganti elemen/tag tanpa kehilangan atribut
 * native elemen tersebut. `ref` ikut bertipe sesuai elemen yang dipilih.
 */
export type ButtonProps<C extends ElementType = 'button'> = ButtonOwnProps & {
    as?: C;
    ref?: Ref<ComponentRef<C>>;
} & Omit<ComponentPropsWithoutRef<C>, keyof ButtonOwnProps | 'as' | 'ref'>;

export default function Button<C extends ElementType = 'button'>({
    as,
    variant = 'primary',
    size = 'md',
    block = false,
    className,
    children,
    type,
    ref,
    ...rest
}: ButtonProps<C>) {
    const Component: ElementType = as ?? 'button';
    const isNativeButton = Component === 'button';

    return (
        <Component
            ref={ref as Ref<never>}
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
}
