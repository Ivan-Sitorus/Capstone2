import { describe, expect, it } from 'vitest';
import { formatCurrencyInput, parseCurrencyInput, toIdrInteger } from '@/lib/currency';

describe('toIdrInteger', () => {
    it('rounds finite numeric values to whole rupiah', () => {
        expect(toIdrInteger(45000.4)).toBe(45000);
        expect(toIdrInteger('45000.6')).toBe(45001);
        expect(toIdrInteger(-1200.5)).toBe(-1200);
    });

    it('falls back to zero for unusable values', () => {
        expect(toIdrInteger('bukan angka')).toBe(0);
        expect(toIdrInteger(Number.POSITIVE_INFINITY)).toBe(0);
        expect(toIdrInteger(Number.NaN)).toBe(0);
        expect(toIdrInteger(undefined)).toBe(0);
    });
});

describe('parseCurrencyInput', () => {
    it('drops currency prefixes, separators, and stray characters', () => {
        expect(parseCurrencyInput('Rp 45.000')).toBe(45000);
        expect(parseCurrencyInput('1.234.567')).toBe(1234567);
        expect(parseCurrencyInput('12abc3')).toBe(123);
    });

    it('renders an empty value as zero', () => {
        expect(parseCurrencyInput('')).toBe(0);
        expect(parseCurrencyInput(null)).toBe(0);
        expect(parseCurrencyInput(undefined)).toBe(0);
        expect(parseCurrencyInput('Rp')).toBe(0);
    });
});

describe('formatCurrencyInput', () => {
    it('groups positive amounts without the Rp prefix', () => {
        expect(formatCurrencyInput(45000)).toBe('45.000');
        expect(formatCurrencyInput(1234567)).toBe('1.234.567');
    });

    it('keeps blank and non-positive amounts blank', () => {
        expect(formatCurrencyInput(0)).toBe('');
        expect(formatCurrencyInput('')).toBe('');
        expect(formatCurrencyInput(-500)).toBe('');
        expect(formatCurrencyInput('bukan angka')).toBe('');
    });
});
