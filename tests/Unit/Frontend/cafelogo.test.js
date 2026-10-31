import assert from 'node:assert/strict';
import test from 'node:test';
import {
    DEFAULT_LOGO_SRC,
    DEFAULT_LOGO_VARIANTS,
    logoSrcSet,
    resolveLogoSrc,
} from '../../../resources/js/Components/Common/logoAssets.js';

test('default logo candidates cover every generated width', () => {
    assert.deepEqual(DEFAULT_LOGO_VARIANTS, [96, 192, 288]);
});

test('srcSet points only at local avif, webp, and jpeg variants', () => {
    for (const extension of ['avif', 'webp', 'jpg']) {
        const entries = logoSrcSet(extension).split(', ');

        assert.equal(entries.length, DEFAULT_LOGO_VARIANTS.length);
        for (const [index, width] of DEFAULT_LOGO_VARIANTS.entries()) {
            assert.equal(entries[index], `/images/logo-${width}.${extension} ${width}w`);
        }
    }
});

test('jpg fallback keeps the original source file', () => {
    assert.equal(DEFAULT_LOGO_SRC, '/images/logo.jpg');
    assert.match(logoSrcSet('jpg'), /\/images\/logo-96\.jpg 96w/);
});

test('uploaded logo URL wins over the bundled default', () => {
    assert.equal(resolveLogoSrc('/storage/cafe/logo-custom.webp'), '/storage/cafe/logo-custom.webp');
    assert.equal(resolveLogoSrc(null), DEFAULT_LOGO_SRC);
    assert.equal(resolveLogoSrc(undefined), DEFAULT_LOGO_SRC);
    assert.equal(resolveLogoSrc(''), DEFAULT_LOGO_SRC);
});
