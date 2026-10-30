import { Minus, Plus } from 'lucide-react';
import { cx } from './utils';

/**
 * Stepper kuantitas dengan tombol 36px (target sentuh tetap 44px lewat padding
 * pembungkus pada layar sentuh; lihat primitives.css).
 */
export default function QuantityStepper({
    value,
    onIncrement,
    onDecrement,
    min = 1,
    max,
    size = 'md',
    label = 'Jumlah',
    className,
    disabled = false,
}) {
    const canDecrement = !disabled && value > min;
    const canIncrement = !disabled && (max == null || value < max);

    return (
        <div
            className={cx('ds-stepper', className)}
            data-size={size}
            role="group"
            aria-label={`${label}: ${value}`}
            aria-disabled={disabled || undefined}
            data-disabled={disabled ? 'true' : undefined}
        >
            <button
                type="button"
                className="ds-stepper__btn"
                data-action="decrement"
                onClick={onDecrement}
                disabled={!canDecrement}
                aria-label={`Kurangi ${label}`}
            >
                <Minus size={14} aria-hidden="true" />
            </button>
            <span className="ds-stepper__value" aria-live="polite">
                {value}
            </span>
            <button
                type="button"
                className="ds-stepper__btn"
                data-action="increment"
                onClick={onIncrement}
                disabled={!canIncrement}
                aria-label={`Tambah ${label}`}
            >
                <Plus size={14} aria-hidden="true" />
            </button>
        </div>
    );
}
