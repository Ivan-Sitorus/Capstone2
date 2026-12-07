import { describe, expect, it } from 'vitest';
import {
    DEFAULT_LOGO_SRC,
    DEFAULT_LOGO_VARIANTS,
    logoSrcSet,
    resolveLogoSrc,
} from '../../../resources/js/Components/Common/logoAssets';

describe('logo assets', () => {
    it('covers every generated width with the default candidates', () => {
        expect(DEFAULT_LOGO_VARIANTS).toEqual([96, 192, 288]);
    });

    it('points srcSet only at local avif, webp, and jpeg variants', () => {
        for (const extension of ['avif', 'webp', 'jpg'] as const) {
            const entries = logoSrcSet(extension).split(', ');

            expect(entries).toHaveLength(DEFAULT_LOGO_VARIANTS.length);
            DEFAULT_LOGO_VARIANTS.forEach((width, index) => {
                expect(entries[index]).toBe(`/images/logo-${width}.${extension} ${width}w`);
            });
        }
    });

    it('keeps the original jpeg as the fallback source', () => {
        expect(DEFAULT_LOGO_SRC).toBe('/images/logo.jpg');
        expect(logoSrcSet('jpg')).toMatch(/\/images\/logo-96\.jpg 96w/);
    });

    it('prefers an uploaded logo over the bundled default', () => {
        expect(resolveLogoSrc('/storage/cafe/logo-custom.webp')).toBe('/storage/cafe/logo-custom.webp');
        expect(resolveLogoSrc(null)).toBe(DEFAULT_LOGO_SRC);
        expect(resolveLogoSrc(undefined)).toBe(DEFAULT_LOGO_SRC);
        expect(resolveLogoSrc('')).toBe(DEFAULT_LOGO_SRC);
    });
});
