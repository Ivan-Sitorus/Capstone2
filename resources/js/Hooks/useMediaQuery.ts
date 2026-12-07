/**
 * Hook media query untuk breakpoint layout kasir.
 *
 * Side effects: matchMedia listener while mounted.
 */
import { useEffect, useState } from 'react';

/**
 * Batas layar ponsel untuk area kasir.
 * Desktop (>= 768px) memakai sidebar tetap; di bawahnya memakai drawer/sheet.
 */
export const MOBILE_BREAKPOINT_QUERY = '(max-width: 767px)';

export default function useMediaQuery(query: string): boolean {
    const [matches, setMatches] = useState<boolean>(() => {
        if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') {
            return false;
        }
        return window.matchMedia(query).matches;
    });

    useEffect(() => {
        if (typeof window === 'undefined' || typeof window.matchMedia !== 'function') {
            return undefined;
        }

        const mediaQueryList = window.matchMedia(query);
        const handleChange = (event: MediaQueryListEvent) => setMatches(event.matches);

        setMatches(mediaQueryList.matches);

        // Browser baseline: Safari 14+ (2020) has MediaQueryList.addEventListener.
        mediaQueryList.addEventListener('change', handleChange);
        return () => mediaQueryList.removeEventListener('change', handleChange);
    }, [query]);

    return matches;
}

export function useIsMobile(): boolean {
    return useMediaQuery(MOBILE_BREAKPOINT_QUERY);
}
