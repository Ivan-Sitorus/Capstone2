import type { ChangeEventHandler, ReactNode } from 'react';
import { useId, useState } from 'react';
import { Eye, EyeOff } from 'lucide-react';
import { IconButton, Input } from '@/Components/ui/ds';
import { cx } from '@/Components/ui/ds/utils';

/**
 * Password field with an accessible show/hide control.
 *
 * The input is a single element whose `type` changes, so toggling never
 * remounts it: the value, selection and focus survive. The control is an
 * icon-only button with a 44px hit area that sits over the input's reserved
 * right padding, so showing or hiding the value cannot shift layout. The
 * inline `background-clip` keeps the hover surface inset even when a themed
 * cascade layer resets `background` with its hover shorthand.
 */
export interface PasswordFieldProps {
    id?: string;
    label?: string;
    name?: string;
    value: string;
    onChange: ChangeEventHandler<HTMLInputElement>;
    placeholder?: string;
    autoComplete?: string;
    disabled?: boolean;
    error?: ReactNode;
    showLabel?: string;
    hideLabel?: string;
    className?: string;
    inputClassName?: string;
}

export default function PasswordField({
    id,
    label = 'Kata Sandi',
    name = 'password',
    value,
    onChange,
    placeholder,
    autoComplete = 'current-password',
    disabled = false,
    error,
    showLabel = 'Show password',
    hideLabel = 'Hide password',
    className,
    inputClassName,
}: PasswordFieldProps) {
    const generatedId = useId();
    const inputId = id ?? `password-${generatedId}`;
    const errorId = error ? `${inputId}-error` : undefined;
    const [visible, setVisible] = useState(false);

    return (
        <div className={cx('ds-field', className)}>
            <label htmlFor={inputId} className="ds-label">
                {label}
            </label>

            <div className={cx('password-field')}>
                <Input
                    id={inputId}
                    name={name}
                    type={visible ? 'text' : 'password'}
                    value={value}
                    onChange={onChange}
                    placeholder={placeholder}
                    autoComplete={autoComplete}
                    disabled={disabled}
                    aria-invalid={error ? 'true' : undefined}
                    aria-describedby={errorId}
                    className={cx('password-field__input', inputClassName)}
                />

                <IconButton
                    label={visible ? hideLabel : showLabel}
                    variant="ghost"
                    disabled={disabled}
                    aria-pressed={visible}
                    aria-controls={inputId}
                    onMouseDown={(event) => event.preventDefault()}
                    onClick={() => setVisible((current) => !current)}
                    className={cx('password-field__toggle')}
                    style={{ backgroundClip: 'content-box' }}
                >
                    {visible ? <EyeOff size={20} aria-hidden="true" /> : <Eye size={20} aria-hidden="true" />}
                </IconButton>
            </div>

            {error && (
                <p className="ds-error" id={errorId}>
                    {error}
                </p>
            )}
        </div>
    );
}
