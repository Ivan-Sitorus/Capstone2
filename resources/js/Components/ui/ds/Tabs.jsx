import { useRef } from 'react';
import { cx } from './utils';

/**
 * Tabs aksesibel (role=tablist). Navigasi panah kiri/kanan memindahkan fokus.
 * Panel dikelola pemanggil; komponen ini hanya kontrol tab.
 */
export default function Tabs({ items, value, onChange, tone = 'surface', label = 'Filter', className }) {
    const listRef = useRef(null);

    function handleKeyDown(event) {
        if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) return;
        event.preventDefault();

        const currentIndex = items.findIndex((item) => item.key === value);
        if (currentIndex < 0) return;

        let nextIndex = currentIndex;
        if (event.key === 'ArrowRight') nextIndex = (currentIndex + 1) % items.length;
        if (event.key === 'ArrowLeft') nextIndex = (currentIndex - 1 + items.length) % items.length;
        if (event.key === 'Home') nextIndex = 0;
        if (event.key === 'End') nextIndex = items.length - 1;

        const nextKey = items[nextIndex]?.key;
        if (nextKey == null) return;
        onChange(nextKey);
        listRef.current?.querySelectorAll('[role="tab"]')[nextIndex]?.focus();
    }

    return (
        <div
            ref={listRef}
            className={cx('ds-tabs', className)}
            data-tone={tone}
            role="tablist"
            aria-label={label}
            onKeyDown={handleKeyDown}
        >
            {items.map((item) => {
                const active = item.key === value;
                return (
                    <button
                        key={item.key}
                        type="button"
                        role="tab"
                        className="ds-tabs__tab"
                        aria-selected={active}
                        tabIndex={active ? 0 : -1}
                        onClick={() => onChange(item.key)}
                    >
                        {item.label}
                    </button>
                );
            })}
        </div>
    );
}
