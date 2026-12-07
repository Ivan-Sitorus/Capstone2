import type { ComponentPropsWithoutRef, ComponentRef, ElementType, ReactNode, Ref } from 'react';
import { cx } from './utils';

/** Kartu dasar dengan tone & padding dari token. */
export type CardTone = 'raised' | 'glass' | 'inverse';

export type CardPadding = 'none' | 'sm' | 'md' | 'lg';

interface CardOwnProps {
    tone?: CardTone;
    padding?: CardPadding;
    className?: string;
    children?: ReactNode;
}

/**
 * Props kartu polimorfik: `as` mengganti elemen/tag, mis. `article`/`section`.
 */
export type CardProps<C extends ElementType = 'div'> = CardOwnProps & {
    as?: C;
    ref?: Ref<ComponentRef<C>>;
} & Omit<ComponentPropsWithoutRef<C>, keyof CardOwnProps | 'as' | 'ref'>;

export default function Card<C extends ElementType = 'div'>({
    as,
    tone = 'raised',
    padding = 'none',
    className,
    children,
    ref,
    ...rest
}: CardProps<C>) {
    const Component: ElementType = as ?? 'div';
    const paddingValue = padding === 'none' ? undefined : padding;

    return (
        <Component
            ref={ref as Ref<never>}
            className={cx('ds-card', className)}
            data-tone={tone}
            data-padding={paddingValue}
            {...rest}
        >
            {children}
        </Component>
    );
}
