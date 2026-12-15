import type { KeyboardEvent, ReactNode, Ref } from 'react';
import { cx } from './utils';

export type FilterChipsLayout = 'equal' | 'scroll';

export interface FilterChipItem {
    key: string;
    label: ReactNode;
}

export interface FilterChipsProps {
    items: readonly FilterChipItem[];
    value: string;
    onChange: (key: string) => void;
    label?: string;
    layout?: FilterChipsLayout;
    className?: string;
    id?: string;
    rowRef?: Ref<HTMLDivElement>;
    disabled?: boolean;
}

/**
 * Filter chips aksesibel (role=group + aria-pressed). Navigasi panah
 * kiri/kanan/Home/End memindahkan seleksi dan fokus.
 */
export default function FilterChips({
    items,
    value,
    onChange,
    label = 'Filter',
    layout = 'equal',
    className,
    id,
    rowRef,
    disabled = false,
}: FilterChipsProps) {
    function handleKeyDown(event: KeyboardEvent<HTMLDivElement>) {
        if (disabled) return;
        if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;

        const currentIndex = items.findIndex((item) => item.key === value);
        if (currentIndex < 0) return;

        event.preventDefault();

        let nextIndex = currentIndex;
        if (event.key === 'ArrowRight') nextIndex = (currentIndex + 1) % items.length;
        if (event.key === 'ArrowLeft') nextIndex = (currentIndex - 1 + items.length) % items.length;
        if (event.key === 'Home') nextIndex = 0;
        if (event.key === 'End') nextIndex = items.length - 1;

        const nextKey = items[nextIndex]?.key;
        if (nextKey == null) return;

        onChange(nextKey);
        event.currentTarget.querySelectorAll<HTMLButtonElement>('.ds-filter-chips__item')[nextIndex]?.focus();
    }

    return (
        <div
            ref={rowRef}
            id={id}
            className={cx('ds-filter-chips', `ds-filter-chips--${layout}`, className)}
            role="group"
            aria-label={label}
            onKeyDown={handleKeyDown}
        >
            {items.map((item) => {
                const active = item.key === value;
                return (
                    <button
                        key={item.key}
                        type="button"
                        className="ds-filter-chips__item"
                        aria-pressed={active}
                        disabled={disabled}
                        onClick={() => {
                            if (!disabled) onChange(item.key);
                        }}
                    >
                        {item.label}
                    </button>
                );
            })}
        </div>
    );
}
