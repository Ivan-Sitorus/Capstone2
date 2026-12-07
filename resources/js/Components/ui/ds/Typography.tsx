import type { ComponentPropsWithoutRef, ElementType, ReactNode } from 'react';
import { cx } from './utils';

type PolymorphicProps<C extends ElementType, OwnProps extends object> = OwnProps & { as?: C } & Omit<
        ComponentPropsWithoutRef<C>,
        keyof OwnProps | 'as'
    >;

interface TextOwnProps {
    className?: string;
    children?: ReactNode;
}

export type PageTitleVariant = 'eyebrow' | 'compact';

export interface PageTitleOwnProps extends TextOwnProps {
    variant?: PageTitleVariant;
    compact?: boolean;
    hero?: boolean;
    inheritColor?: boolean;
}

export type PageTitleProps<C extends ElementType = 'h1'> = PolymorphicProps<C, PageTitleOwnProps>;

export function PageTitle<C extends ElementType = 'h1'>({
    as,
    variant,
    compact = false,
    hero = false,
    inheritColor = false,
    className,
    children,
    ...rest
}: PageTitleProps<C>) {
    const Component: ElementType = as ?? 'h1';

    return (
        <Component
            className={cx(
                'type-page-title',
                variant && `type-page-title--${variant}`,
                compact && 'type-page-title--compact',
                hero && 'type-page-title--hero',
                inheritColor && 'type-page-title--inherit',
                className,
            )}
            {...rest}
        >
            {children}
        </Component>
    );
}

export interface PageHeaderProps {
    as?: ElementType;
    title: ReactNode;
    titleVariant?: PageTitleVariant;
    subtitle?: ReactNode;
    eyebrow?: ReactNode;
    leading?: ReactNode;
    actions?: ReactNode;
    center?: boolean;
    flush?: boolean;
    compact?: boolean;
    hero?: boolean;
    inheritColor?: boolean;
    className?: string;
    textClassName?: string;
    subtitleClassName?: string;
    children?: ReactNode;
}

export function PageHeader({
    as: Heading = 'h1',
    title,
    titleVariant,
    subtitle,
    eyebrow,
    leading = null,
    actions = null,
    center = false,
    flush = false,
    compact = false,
    hero = false,
    inheritColor = false,
    className,
    textClassName,
    subtitleClassName,
    children,
}: PageHeaderProps) {
    return (
        <header
            className={cx('page-header', center && 'page-header--center', flush && 'page-header--flush', className)}
        >
            {leading}
            <div className={cx('page-header__text', textClassName)}>
                {eyebrow ? <p className="type-section-label page-header__eyebrow">{eyebrow}</p> : null}
                <PageTitle
                    as={Heading}
                    variant={titleVariant}
                    compact={compact}
                    hero={hero}
                    inheritColor={inheritColor}
                >
                    {title}
                </PageTitle>
                {subtitle ? (
                    <p className={cx('type-subtitle page-header__subtitle', subtitleClassName)}>{subtitle}</p>
                ) : null}
                {children}
            </div>
            {actions}
        </header>
    );
}

export type CardTitleSize = 'md' | 'sm';

export interface CardTitleOwnProps extends TextOwnProps {
    size?: CardTitleSize;
    inheritColor?: boolean;
}

export type CardTitleProps<C extends ElementType = 'h2'> = PolymorphicProps<C, CardTitleOwnProps>;

export function CardTitle<C extends ElementType = 'h2'>({
    as,
    size = 'md',
    inheritColor = false,
    className,
    children,
    ...rest
}: CardTitleProps<C>) {
    const Component: ElementType = as ?? 'h2';

    return (
        <Component
            className={cx(
                'type-card-title',
                size === 'sm' && 'type-card-title--sm',
                inheritColor && 'type-card-title--inherit',
                className,
            )}
            {...rest}
        >
            {children}
        </Component>
    );
}

export interface SectionLabelOwnProps extends TextOwnProps {
    inheritColor?: boolean;
}

export type SectionLabelProps<C extends ElementType = 'h2'> = PolymorphicProps<C, SectionLabelOwnProps>;

export function SectionLabel<C extends ElementType = 'h2'>({
    as,
    inheritColor = false,
    className,
    children,
    ...rest
}: SectionLabelProps<C>) {
    const Component: ElementType = as ?? 'h2';

    return (
        <Component
            className={cx('type-section-label', inheritColor && 'type-section-label--inherit', className)}
            {...rest}
        >
            {children}
        </Component>
    );
}

export interface SubtitleOwnProps extends TextOwnProps {
    inheritColor?: boolean;
}

export type SubtitleProps<C extends ElementType = 'p'> = PolymorphicProps<C, SubtitleOwnProps>;

export function Subtitle<C extends ElementType = 'p'>({
    as,
    inheritColor = false,
    className,
    children,
    ...rest
}: SubtitleProps<C>) {
    const Component: ElementType = as ?? 'p';

    return (
        <Component className={cx('type-subtitle', inheritColor && 'type-subtitle--inherit', className)} {...rest}>
            {children}
        </Component>
    );
}

export interface BodyTextOwnProps extends TextOwnProps {
    inheritColor?: boolean;
}

export type BodyTextProps<C extends ElementType = 'p'> = PolymorphicProps<C, BodyTextOwnProps>;

export function BodyText<C extends ElementType = 'p'>({
    as,
    inheritColor = false,
    className,
    children,
    ...rest
}: BodyTextProps<C>) {
    const Component: ElementType = as ?? 'p';

    return (
        <Component className={cx('type-body', inheritColor && 'type-body--inherit', className)} {...rest}>
            {children}
        </Component>
    );
}
