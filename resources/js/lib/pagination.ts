/**
 * Pure pagination helpers shared by the Pagination component.
 *
 * Keeping URL and page-number logic here makes the contract testable without
 * rendering React.
 */

export const ELLIPSIS = 'ellipsis' as const;

/** A numbered page or the ellipsis marker between page ranges. */
export type PageItem = number | typeof ELLIPSIS;

/**
 * Merge query parameters from the current URL into a paginator link.
 * Parameters already present on the link (page, cursor) win.
 */
export function withPreservedQuery(
    targetUrl: string | null | undefined,
    currentUrl: string | null | undefined,
): string | null {
    if (!targetUrl) return null;

    const target = new URL(targetUrl, 'http://localhost');
    const current = new URL(currentUrl || '/', 'http://localhost');

    current.searchParams.forEach((value, key) => {
        if (!target.searchParams.has(key)) {
            target.searchParams.append(key, value);
        }
    });

    const isAbsolute = /^[a-z][a-z0-9+.-]*:\/\//i.test(targetUrl);

    return isAbsolute
        ? target.toString()
        : `${target.pathname}${target.search}${target.hash}`;
}

/**
 * Build an offset page URL from the current URL, keeping its query string.
 */
export function pageHref(currentUrl: string | null | undefined, page: number): string {
    const url = new URL(currentUrl || '/', 'http://localhost');

    if (page <= 1) {
        url.searchParams.delete('page');
    } else {
        url.searchParams.set('page', String(page));
    }

    return `${url.pathname}${url.search}${url.hash}`;
}

/**
 * Page numbers with ellipsis markers. First and last page stay visible while
 * the window around the current page follows it.
 */
export function pageItems(current: number, last: number): PageItem[] {
    if (last <= 1) return [];
    if (last <= 7) {
        return Array.from({ length: last }, (_, index) => index + 1);
    }

    const start = Math.max(2, Math.min(current - 1, last - 3));
    const end = Math.min(last - 1, Math.max(current + 1, 4));
    const items: PageItem[] = [1];

    if (start > 2) items.push(ELLIPSIS);

    for (let page = start; page <= end; page += 1) {
        items.push(page);
    }

    if (end < last - 1) items.push(ELLIPSIS);

    items.push(last);

    return items;
}
