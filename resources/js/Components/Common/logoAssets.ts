/**
 * Local default-logo sources.
 *
 * The original 500x500 JPEG stays in `public/images/logo.jpg` so it can act as
 * the universal fallback; the smaller AVIF/WebP/JPEG files are generated from
 * it for responsive delivery. No external image host is involved.
 */
export const DEFAULT_LOGO_VARIANTS = [96, 192, 288] as const;

export const DEFAULT_LOGO_SRC = '/images/logo.jpg';

export type LogoExtension = 'avif' | 'webp' | 'jpg';

/**
 * Build one variant URL.
 *
 * @param width - one of DEFAULT_LOGO_VARIANTS
 * @param extension - image format
 */
export function logoVariantSrc(width: number, extension: LogoExtension): string {
    return `/images/logo-${width}.${extension}`;
}

/**
 * Build a `w`-descriptor srcSet for every variant.
 */
export function logoSrcSet(extension: LogoExtension): string {
    return DEFAULT_LOGO_VARIANTS.map((width) => `${logoVariantSrc(width, extension)} ${width}w`).join(', ');
}

/**
 * Uploaded logos win; otherwise the bundled default is used.
 */
export function resolveLogoSrc(src: string | null | undefined): string {
    return src || DEFAULT_LOGO_SRC;
}
