import { formatNumber } from '@/helpers';

/**
 * Converts any numeric value to a whole-IDR integer.
 * Used where a form value may arrive as a string or float from the backend.
 * @param {unknown} value
 * @returns {number}
 */
export const toIdrInteger = (value) => {
    const numeric = Number(value);
    return Number.isFinite(numeric) ? Math.round(numeric) : 0;
};

/**
 * Parses raw currency-input text into a whole-IDR integer. Every non-digit
 * character (letters, separators, sign) is dropped, so pasted or mistyped
 * text never reaches the form state as NaN.
 * @param {string} value
 * @returns {number}
 */
export const parseCurrencyInput = (value) => {
    const digits = String(value ?? '').replace(/\D/g, '');
    return digits ? Number.parseInt(digits, 10) : 0;
};

/**
 * Renders an integer IDR amount as an id-ID grouped string without the "Rp"
 * prefix (e.g. 45000 -> "45.000"). Zero and empty values render as an empty
 * input so a blank field stays blank instead of showing "0".
 * @param {unknown} value
 * @returns {string}
 */
export const formatCurrencyInput = (value) => {
    const amount = toIdrInteger(value);
    return amount > 0 ? formatNumber(amount) : '';
};
