const numberFormatter = new Intl.NumberFormat('id-ID');

const dateFormatter = new Intl.DateTimeFormat('id-ID', {
    day: 'numeric', month: 'short', year: 'numeric', timeZone: 'Asia/Jakarta',
});

const timeFormatter = new Intl.DateTimeFormat('id-ID', {
    hour: '2-digit', minute: '2-digit', timeZone: 'Asia/Jakarta',
});

// Intl can emit non-breaking spaces (U+00A0, U+202F on newer ICU); the UI
// contract is a regular space for non-currency grouping.
const normalizeSpaces = (formatted: string): string => formatted.replace(/[\u00A0\u202F]/g, ' ');

const toNumeric = (value: unknown): number | null => {
    if (value == null || value === '') return null;
    const numeric = Number(value);
    return Number.isFinite(numeric) ? numeric : null;
};

export const formatRupiah = (amount: unknown): string => {
    const numeric = toNumeric(amount) ?? 0;
    const absolute = normalizeSpaces(numberFormatter.format(Math.abs(numeric)));

    return `${numeric < 0 ? '-' : ''}Rp${absolute}`;
};

export const formatNumber = (value: unknown): string => normalizeSpaces(numberFormatter.format(toNumeric(value) ?? 0));

const toDate = (date: unknown): Date | null => {
    if (date == null || date === '') return null;

    if (date instanceof Date) {
        return Number.isNaN(date.getTime()) ? null : date;
    }

    if (typeof date !== 'string' && typeof date !== 'number') return null;

    const parsed = new Date(date);
    return Number.isNaN(parsed.getTime()) ? null : parsed;
};

export const formatDate = (date: unknown): string => {
    const parsed = toDate(date);
    return parsed ? dateFormatter.format(parsed) : '-';
};

export const formatTime = (date: unknown): string => {
    const parsed = toDate(date);
    return parsed ? timeFormatter.format(parsed) : '-';
};

/** Minimum shape read from an order item when building a summary string. */
interface SummaryItem {
    quantity?: number;
    menu?: { name?: string } | null;
    name?: string;
}

export const summarizeItems = (items: readonly SummaryItem[] | null | undefined): string => {
    if (!Array.isArray(items) || items.length === 0) return '';
    return items.map((i) => `${i.quantity}x ${i.menu?.name ?? i.name}`).join(', ');
};
