import type { ChangeEventHandler } from 'react';
import { useId, useState } from 'react';
import { Eye, EyeOff } from 'lucide-react';
import { Button } from '@/Components/ui/button';
import { Input } from '@/Components/ui/input';
import { cn } from '@/lib/utils';

/**
 * Password field with an accessible show/hide control.
 *
 * The input is a single element whose `type` changes, so toggling never
 * remounts it: the value, selection and focus survive. The control is an
 * icon-only button with a 44px hit area that sits over the input's reserved
 * right padding, so showing or hiding the value cannot shift layout.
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
    showLabel = 'Show password',
    hideLabel = 'Hide password',
    className,
    inputClassName,
}: PasswordFieldProps) {
    const generatedId = useId();
    const inputId = id ?? `password-${generatedId}`;
    const [visible, setVisible] = useState(false);

    return (
        <div className={cn('flex flex-col gap-1.5', className)}>
            <label htmlFor={inputId} className="text-sm font-medium text-foreground">
                {label}
            </label>

            <div className="relative">
                <Input
                    id={inputId}
                    name={name}
                    type={visible ? 'text' : 'password'}
                    value={value}
                    onChange={onChange}
                    placeholder={placeholder}
                    autoComplete={autoComplete}
                    disabled={disabled}
                    className={cn(
                        'h-11 w-full rounded-lg border border-input bg-background px-3.5 pr-12 text-sm text-foreground outline-none transition-colors focus:border-primary/50 focus:ring-2 focus:ring-primary/20',
                        inputClassName,
                    )}
                />

                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    disabled={disabled}
                    aria-label={visible ? hideLabel : showLabel}
                    aria-pressed={visible}
                    aria-controls={inputId}
                    onMouseDown={(event) => event.preventDefault()}
                    onClick={() => setVisible((current) => !current)}
                    className="absolute inset-y-0 right-0 size-11 rounded-lg text-muted-foreground hover:bg-transparent hover:text-foreground focus-visible:border-transparent focus-visible:ring-2 focus-visible:ring-primary/20"
                >
                    {visible ? (
                        <EyeOff className="size-5" aria-hidden="true" />
                    ) : (
                        <Eye className="size-5" aria-hidden="true" />
                    )}
                </Button>
            </div>
        </div>
    );
}
