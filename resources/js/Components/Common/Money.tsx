import { formatRupiah } from '@/helpers';

/**
 * Renders a rupiah amount so tables/widgets never re-format currency by hand.
 */
export interface MoneyProps {
    /** Amount in IDR. */
    value: number | string;
    /** Optional class for the wrapping span. */
    className?: string;
}

export default function Money({ value, className }: MoneyProps) {
    return <span className={className}>{formatRupiah(value)}</span>;
}
