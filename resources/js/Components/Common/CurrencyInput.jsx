import { formatCurrencyInput, parseCurrencyInput } from '@/lib/currency';

/**
 * Text input that masks IDR amounts with id-ID thousand separators while
 * keeping the form value an integer. Non-digit characters typed or pasted
 * are ignored; the caller owns styling and validation.
 * @param {object} props
 * @param {number|string} props.value - integer IDR amount
 * @param {(amount: number) => void} [props.onChange] - receives the integer value
 */
export default function CurrencyInput({ value, onChange, ...rest }) {
    function handleChange(event) {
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
