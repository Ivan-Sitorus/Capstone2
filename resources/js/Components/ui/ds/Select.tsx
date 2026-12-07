import type { ComponentPropsWithoutRef, ReactNode } from 'react';
import { forwardRef, useId } from 'react';
import { cx } from './utils';

export type SelectProps = Omit<ComponentPropsWithoutRef<'select'>, 'id' | 'className' | 'required'> & {
    id?: string;
    label?: ReactNode;
    hint?: ReactNode;
    error?: ReactNode;
    className?: string;
    wrapperClassName?: string;
    required?: boolean;
};

const Select = forwardRef<HTMLSelectElement, SelectProps>(function Select(
    { id, label, hint, error, className, wrapperClassName, required, children, ...rest },
    ref,
) {
    const generatedId = useId();
    const inputId = id ?? `ds-select-${generatedId}`;

    return (
        <div className={cx('ds-field', wrapperClassName)}>
            {label && (
                <label className="ds-label" htmlFor={inputId}>
                    {label}
                    {required && <span aria-hidden="true"> *</span>}
                </label>
            )}
            <select
                ref={ref}
                id={inputId}
                className={cx('ds-select', className)}
                aria-invalid={error ? 'true' : undefined}
                aria-describedby={error ? `${inputId}-error` : hint ? `${inputId}-hint` : undefined}
                required={required}
                {...rest}
            >
                {children}
            </select>
            {error && (
                <p className="ds-error" id={`${inputId}-error`}>
                    {error}
                </p>
            )}
            {hint && !error && (
                <p className="ds-hint" id={`${inputId}-hint`}>
                    {hint}
                </p>
            )}
        </div>
    );
});

export default Select;
