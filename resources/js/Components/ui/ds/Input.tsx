import type { ComponentPropsWithoutRef, ReactNode } from 'react';
import { forwardRef, useId } from 'react';
import { cx } from './utils';

export type InputProps = Omit<ComponentPropsWithoutRef<'input'>, 'id' | 'className' | 'required'> & {
    id?: string;
    label?: ReactNode;
    hint?: ReactNode;
    error?: ReactNode;
    icon?: ReactNode;
    className?: string;
    wrapperClassName?: string;
    required?: boolean;
};

/**
 * Input dengan label, hint, dan pesan error.
 * Ikon diletakkan di kiri (opsional) memakai pola .ds-input-wrap.
 */
const Input = forwardRef<HTMLInputElement, InputProps>(function Input(
    { id, label, hint, error, icon, className, wrapperClassName, required, ...rest },
    ref,
) {
    const generatedId = useId();
    const inputId = id ?? `ds-input-${generatedId}`;
    const hintId = hint ? `${inputId}-hint` : undefined;
    const errorId = error ? `${inputId}-error` : undefined;
    const describedBy = [errorId, hintId].filter(Boolean).join(' ') || undefined;

    return (
        <div className={cx('ds-field', wrapperClassName)}>
            {label && (
                <label className="ds-label" htmlFor={inputId}>
                    {label}
                    {required && <span aria-hidden="true"> *</span>}
                </label>
            )}

            <div className={icon ? 'ds-input-wrap' : undefined}>
                {icon}
                <input
                    ref={ref}
                    id={inputId}
                    className={cx('ds-input', className)}
                    aria-invalid={error ? 'true' : undefined}
                    aria-describedby={describedBy}
                    required={required}
                    {...rest}
                />
            </div>

            {error && (
                <p className="ds-error" id={errorId}>
                    {error}
                </p>
            )}
            {hint && !error && (
                <p className="ds-hint" id={hintId}>
                    {hint}
                </p>
            )}
        </div>
    );
});

export default Input;
