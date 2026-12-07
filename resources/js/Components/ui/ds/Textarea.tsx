import type { ComponentPropsWithoutRef, ReactNode } from 'react';
import { forwardRef, useId } from 'react';
import { cx } from './utils';

export type TextareaProps = Omit<ComponentPropsWithoutRef<'textarea'>, 'id' | 'className' | 'required'> & {
    id?: string;
    label?: ReactNode;
    hint?: ReactNode;
    error?: ReactNode;
    className?: string;
    wrapperClassName?: string;
    required?: boolean;
};

const Textarea = forwardRef<HTMLTextAreaElement, TextareaProps>(function Textarea(
    { id, label, hint, error, className, wrapperClassName, required, rows = 4, ...rest },
    ref,
) {
    const generatedId = useId();
    const inputId = id ?? `ds-textarea-${generatedId}`;

    return (
        <div className={cx('ds-field', wrapperClassName)}>
            {label && (
                <label className="ds-label" htmlFor={inputId}>
                    {label}
                    {required && <span aria-hidden="true"> *</span>}
                </label>
            )}
            <textarea
                ref={ref}
                id={inputId}
                rows={rows}
                className={cx('ds-textarea', className)}
                aria-invalid={error ? 'true' : undefined}
                aria-describedby={error ? `${inputId}-error` : hint ? `${inputId}-hint` : undefined}
                required={required}
                {...rest}
            />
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

export default Textarea;
