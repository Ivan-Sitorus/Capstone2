import { cx } from './utils';

export function PageTitle({
    as: Component = 'h1',
    variant,
    compact = false,
    hero = false,
    inheritColor = false,
    className,
    children,
    ...rest
}) {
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
}) {
    return (
        <header
            className={cx(
                'page-header',
                center && 'page-header--center',
                flush && 'page-header--flush',
                className,
            )}
        >
            {leading}
            <div className={cx('page-header__text', textClassName)}>
                {eyebrow ? (
                    <p className="type-section-label page-header__eyebrow">{eyebrow}</p>
                ) : null}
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
                    <p className={cx('type-subtitle page-header__subtitle', subtitleClassName)}>
                        {subtitle}
                    </p>
                ) : null}
                {children}
            </div>
            {actions}
        </header>
    );
}

export function CardTitle({
    as: Component = 'h2',
    size = 'md',
    inheritColor = false,
    className,
    children,
    ...rest
}) {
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

export function SectionLabel({
    as: Component = 'h2',
    inheritColor = false,
    className,
    children,
    ...rest
}) {
    return (
        <Component
            className={cx(
                'type-section-label',
                inheritColor && 'type-section-label--inherit',
                className,
            )}
            {...rest}
        >
            {children}
        </Component>
    );
}

export function Subtitle({ as: Component = 'p', inheritColor = false, className, children, ...rest }) {
    return (
        <Component
            className={cx('type-subtitle', inheritColor && 'type-subtitle--inherit', className)}
            {...rest}
        >
            {children}
        </Component>
    );
}

export function BodyText({ as: Component = 'p', inheritColor = false, className, children, ...rest }) {
    return (
        <Component
            className={cx('type-body', inheritColor && 'type-body--inherit', className)}
            {...rest}
        >
            {children}
        </Component>
    );
}
