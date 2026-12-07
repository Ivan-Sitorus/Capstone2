/**
 * Cafe logo with a responsive local default.
 *
 * Admin uploads are rendered directly (they are already stored as WebP in the
 * public disk). When no upload exists, the bundled default logo is served from
 * `<picture>` as AVIF -> WebP -> JPEG with 96/192/288 candidates, so the browser
 * never downloads the 500x500 original just to paint a 40-96px slot.
 *
 * `picture` uses `display: contents` so existing surface CSS keeps targeting the
 * `<img>` directly; width/height attributes reserve the box and prevent layout
 * shift while the image decodes.
 */
import type { CSSProperties } from 'react';
import { DEFAULT_LOGO_SRC, logoSrcSet, resolveLogoSrc } from './logoAssets';

const IMAGE_STYLE: CSSProperties = { objectFit: 'cover' };
const PICTURE_STYLE: CSSProperties = { display: 'contents' };

export interface CafeLogoProps {
    /** Uploaded logo URL. */
    src?: string | null;
    alt?: string;
    className?: string;
    /** Rendered edge length in CSS px. */
    size?: number;
}

export default function CafeLogo({ src, alt = 'MinePOS', className, size = 96 }: CafeLogoProps) {
    const numericSize = Number(size) > 0 ? Number(size) : 96;
    const sizes = `${numericSize}px`;
    const resolvedSrc = resolveLogoSrc(src);

    if (src) {
        return (
            <img
                src={resolvedSrc}
                alt={alt}
                width={numericSize}
                height={numericSize}
                className={className}
                style={IMAGE_STYLE}
            />
        );
    }

    return (
        <picture style={PICTURE_STYLE}>
            <source type="image/avif" srcSet={logoSrcSet('avif')} sizes={sizes} />
            <source type="image/webp" srcSet={logoSrcSet('webp')} sizes={sizes} />
            <img
                src={DEFAULT_LOGO_SRC}
                srcSet={logoSrcSet('jpg')}
                sizes={sizes}
                alt={alt}
                width={numericSize}
                height={numericSize}
                className={className}
                style={IMAGE_STYLE}
            />
        </picture>
    );
}
