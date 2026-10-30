import { forwardRef } from 'react';
import { cx } from './utils';

/** Kartu dasar dengan tone & padding dari token. */
const Card = forwardRef(function Card(
    { as: Component = 'div', tone = 'raised', padding = 'none', className, children, ...rest },
    ref,
) {
    const paddingValue = padding === 'none' ? undefined : padding;

    return (
        <Component
            ref={ref}
            className={cx('ds-card', className)}
            data-tone={tone}
            data-padding={paddingValue}
            {...rest}
        >
            {children}
        </Component>
    );
});

export default Card;
