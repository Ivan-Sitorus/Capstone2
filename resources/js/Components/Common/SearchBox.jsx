/**
 * Shared search field with a leading magnifier laid out by flex, so the icon
 * shares the input's vertical axis without absolute positioning.
 *
 * Data: controlled `value` string.
 * Side effects: calls `onChange(nextValue)` and clears through the same handler.
 */
import { useId } from 'react';
import { Search, X } from 'lucide-react';

/**
 * @param {object} props
 * @param {string} props.value
 * @param {(value: string) => void} props.onChange
 * @param {string} [props.placeholder]
 * @param {string} [props.label] - accessible label, defaults to the placeholder
 * @param {string} [props.id]
 * @param {boolean} [props.clearable]
 * @param {string} [props.className]
 */
export default function SearchBox({
    value = '',
    onChange,
    placeholder = 'Cari...',
    label = placeholder,
    id,
    clearable = true,
    className = '',
}) {
    const generatedId = useId();
    const inputId = id ?? `search-${generatedId}`;
    const hasValue = value.length > 0;

    return (
        <div className={`cashier-searchbox ${className}`.trim()}>
            <label className="cashier-sr-only" htmlFor={inputId}>
                {label}
            </label>
            <Search size={18} className="cashier-searchbox__icon" aria-hidden="true" />
            <input
                id={inputId}
                type="search"
                value={value}
                onChange={(event) => onChange(event.target.value)}
                placeholder={placeholder}
                className="cashier-searchbox__input"
                autoComplete="off"
            />
            {clearable && hasValue ? (
                <button
                    type="button"
                    className="cashier-searchbox__clear"
                    onClick={() => onChange('')}
                    aria-label="Hapus pencarian"
                >
                    <X size={16} aria-hidden="true" />
                </button>
            ) : null}
        </div>
    );
}
