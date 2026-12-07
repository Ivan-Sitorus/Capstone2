import type { ChangeEvent, ComponentPropsWithoutRef } from 'react';
import { useId } from 'react';
import { Search, X } from 'lucide-react';

/**
 * Shared search field with a leading magnifier laid out by flex, so the icon
 * shares the input's vertical axis without absolute positioning.
 *
 * Two skins share one markup:
 * - `variant="cashier"` (default) keeps the `.cashier-searchbox` block that
 *   cashier.css owns, so existing cashier pages are untouched.
 * - `variant="brand"` uses the design-system `.ds-searchbox` block from
 *   primitives.css, with the brand `--focus-ring` on focus.
 *
 * Data: controlled `value` string.
 * Side effects: calls `onChange(nextValue)` and clears through the same handler.
 */
export type SearchBoxVariant = 'cashier' | 'brand';

export interface SearchBoxProps extends Omit<
    ComponentPropsWithoutRef<'input'>,
    'value' | 'onChange' | 'id' | 'className' | 'type'
> {
    value: string;
    onChange: (value: string) => void;
    placeholder?: string;
    /** Accessible label, defaults to the placeholder. */
    label?: string;
    id?: string;
    clearable?: boolean;
    className?: string;
    variant?: SearchBoxVariant;
}

export default function SearchBox({
    value = '',
    onChange,
    placeholder = 'Cari...',
    label = placeholder,
    id,
    clearable = true,
    className = '',
    variant = 'cashier',
}: SearchBoxProps) {
    const generatedId = useId();
    const inputId = id ?? `search-${generatedId}`;
    const hasValue = value.length > 0;
    const isBrand = variant === 'brand';
    const prefix = isBrand ? 'ds-searchbox' : 'cashier-searchbox';
    const srOnly = isBrand ? 'ds-sr-only' : 'cashier-sr-only';

    return (
        <div className={`${prefix} ${className}`.trim()}>
            <label className={srOnly} htmlFor={inputId}>
                {label}
            </label>
            <Search size={18} className={`${prefix}__icon`} aria-hidden="true" />
            <input
                id={inputId}
                type="search"
                value={value}
                onChange={(event: ChangeEvent<HTMLInputElement>) => onChange(event.target.value)}
                placeholder={placeholder}
                className={`${prefix}__input`}
                autoComplete="off"
            />
            {clearable && hasValue ? (
                <button
                    type="button"
                    className={`${prefix}__clear`}
                    onClick={() => onChange('')}
                    aria-label="Hapus pencarian"
                >
                    <X size={16} aria-hidden="true" />
                </button>
            ) : null}
        </div>
    );
}
