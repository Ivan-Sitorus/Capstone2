import type { ChangeEvent, ComponentPropsWithoutRef } from 'react';
import { formatCurrencyInput, parseCurrencyInput } from '@/lib/currency';

/**
 * Text input that masks IDR amounts with id-ID thousand separators while
 * keeping the form value an integer. Non-digit characters typed or pasted
 * are ignored; the caller owns styling and validation.
 */
export interface CurrencyInputProps extends Omit<
    ComponentPropsWithoutRef<'input'>,
    'value' | 'onChange' | 'type' | 'inputMode' | 'autoComplete'
> {
    /** Integer IDR amount. */
    value: number | string;
    /** Receives the parsed integer value. */
    onChange?: (amount: number) => void;
}

export default function CurrencyInput({ value, onChange, ...rest }: CurrencyInputProps) {
    function handleChange(event: ChangeEvent<HTMLInputElement>) {
        onChange?.(parseCurrencyInput(event.target.value));
    }

    return (
        <input
            {...rest}
            type="text"
            inputMode="numeric"
            autoComplete="off"
            value={formatCurrencyInput(value)}
            onChange={handleChange}
        />
    );
}
