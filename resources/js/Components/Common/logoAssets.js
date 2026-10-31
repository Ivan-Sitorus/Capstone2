/**
 * Local default-logo sources.
 *
 * The original 500x500 JPEG stays in `public/images/logo.jpg` so it can act as
 * the universal fallback; the smaller AVIF/WebP/JPEG files are generated from
 * it for responsive delivery. No external image host is involved.
 */
export const DEFAULT_LOGO_VARIANTS = [96, 192, 288];

export const DEFAULT_LOGO_SRC = '/images/logo.jpg';

/**
 * @param {number} width - one of DEFAULT_LOGO_VARIANTS
 * @param {'avif'|'webp'|'jpg'} extension
 * @returns {string}
 */
export function logoVariantSrc(width, extension) {
    return `/images/logo-${width}.${extension}`;
}

/**
 * @param {'avif'|'webp'|'jpg'} extension
 * @returns {string} `w`-descriptor srcSet for every variant
 */
export function logoSrcSet(extension) {
    return DEFAULT_LOGO_VARIANTS.map((width) => `${logoVariantSrc(width, extension)} ${width}w`).join(', ');
}

/**
 * Uploaded logos win; otherwise the bundled default is used.
 * @param {string|null|undefined} src
 * @returns {string}
 */
export function resolveLogoSrc(src) {
    return src || DEFAULT_LOGO_SRC;
}
