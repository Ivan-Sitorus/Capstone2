import { describe, expect, it } from 'vitest';
import { formatDate, formatNumber, formatRupiah, formatTime, summarizeItems } from '@/helpers';

describe('formatRupiah', () => {
    it('formats positive amounts with grouped digits and the Rp prefix', () => {
        expect(formatRupiah(45000)).toBe('Rp45.000');
        expect(formatRupiah('1234567')).toBe('Rp1.234.567');
    });

    it('puts the sign before the prefix for negative amounts', () => {
        expect(formatRupiah(-1500)).toBe('-Rp1.500');
    });

    it('treats unusable values as zero', () => {
        expect(formatRupiah(null)).toBe('Rp0');
        expect(formatRupiah(undefined)).toBe('Rp0');
        expect(formatRupiah('bukan angka')).toBe('Rp0');
    });
});

describe('formatNumber', () => {
    it('formats id-ID grouped numbers without a prefix', () => {
        expect(formatNumber(1234567)).toBe('1.234.567');
        expect(formatNumber('45000')).toBe('45.000');
        expect(formatNumber(null)).toBe('0');
    });
});

describe('date and time formatting', () => {
    const iso = '2026-12-07T10:30:00+07:00';

    it('formats dates in the Jakarta timezone', () => {
        expect(formatDate(iso)).toBe('7 Des 2026');
        expect(formatDate(new Date(iso))).toBe('7 Des 2026');
    });

    it('formats times in the Jakarta timezone', () => {
        expect(formatTime(iso)).toBe('10.30');
    });

    it('returns a dash for empty or invalid dates', () => {
        expect(formatDate(null)).toBe('-');
        expect(formatDate('')).toBe('-');
        expect(formatDate('bukan tanggal')).toBe('-');
        expect(formatTime(undefined)).toBe('-');
        expect(formatTime(new Date(Number.NaN))).toBe('-');
    });
});

describe('summarizeItems', () => {
    it('joins quantity and menu name for every item', () => {
        expect(
            summarizeItems([
                { quantity: 2, menu: { name: 'Kopi Susu' } },
                { quantity: 1, name: 'Teh Melati' },
            ]),
        ).toBe('2x Kopi Susu, 1x Teh Melati');
    });

    it('returns an empty string for empty or missing lists', () => {
        expect(summarizeItems([])).toBe('');
        expect(summarizeItems(null)).toBe('');
        expect(summarizeItems(undefined)).toBe('');
    });
});
