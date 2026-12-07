/**
 * Pagination for Inertia list pages.
 *
 * Offset paginators (`paginate()`) render numbered pages with ellipses; cursor
 * paginators (`cursorPaginate()`) render previous/next only because their
 * pages have no stable numbers. Every link preserves the current query string,
 * so search and filters survive page changes.
 */
import type { CSSProperties } from 'react';
import { Link, usePage } from '@inertiajs/react';
import { ELLIPSIS, pageHref, pageItems, withPreservedQuery } from '@/lib/pagination';
import { BLUE, SLATE_200, SLATE_500, SLATE_700, WHITE } from '@/theme';
import type { PaginatedResponse } from '@/types/api';

/**
 * Shape shared by Laravel offset and cursor paginator payloads. Every field is
 * optional because cursor paginators do not send `current_page`/`last_page`.
 */
export type PaginationPaginator = Partial<
    Pick<PaginatedResponse<unknown>, 'current_page' | 'last_page' | 'prev_page_url' | 'next_page_url'>
>;

export type PaginationVariant = 'offset' | 'cursor';

export interface PaginationProps {
    /** Laravel paginator payload from Inertia. */
    paginator?: PaginationPaginator | null;
    /** Override payload detection. */
    variant?: PaginationVariant;
    className?: string;
}

const NAV_STYLE: CSSProperties = {
    display: 'flex',
    alignItems: 'center',
    gap: 6,
    flexWrap: 'wrap',
    marginTop: 18,
};

const LINK_STYLE: CSSProperties = {
    minWidth: 34,
    height: 34,
    padding: '0 10px',
    display: 'inline-flex',
    alignItems: 'center',
    justifyContent: 'center',
    borderRadius: 8,
    border: `1px solid ${SLATE_200}`,
    background: WHITE,
    color: SLATE_700,
    fontSize: 12,
    fontWeight: 600,
    textDecoration: 'none',
};

const ACTIVE_STYLE: CSSProperties = {
    ...LINK_STYLE,
    borderColor: BLUE,
    background: BLUE,
    color: WHITE,
};

const DISABLED_STYLE: CSSProperties = {
    ...LINK_STYLE,
    color: SLATE_500,
    cursor: 'not-allowed',
    opacity: 0.6,
};

const ELLIPSIS_STYLE: CSSProperties = {
    minWidth: 24,
    height: 34,
    display: 'inline-flex',
    alignItems: 'center',
    justifyContent: 'center',
    color: SLATE_500,
    fontSize: 12,
};

export default function Pagination({ paginator, variant, className = '' }: PaginationProps) {
    const { url } = usePage();

    if (!paginator) return null;

    const isOffset = Number.isFinite(Number(paginator.current_page)) && Number.isFinite(Number(paginator.last_page));
    const mode = variant ?? (isOffset ? 'offset' : 'cursor');

    if (mode === 'cursor') {
        const prevUrl = withPreservedQuery(paginator.prev_page_url, url);
        const nextUrl = withPreservedQuery(paginator.next_page_url, url);

        if (!prevUrl && !nextUrl) return null;

        return (
            <nav aria-label="Pagination" className={className} style={NAV_STYLE}>
                {prevUrl ? (
                    <Link href={prevUrl} style={LINK_STYLE} preserveScroll>
                        ← Sebelumnya
                    </Link>
                ) : (
                    <span aria-disabled="true" style={DISABLED_STYLE}>
                        ← Sebelumnya
                    </span>
                )}
                {nextUrl ? (
                    <Link href={nextUrl} style={LINK_STYLE} preserveScroll>
                        Berikutnya →
                    </Link>
                ) : (
                    <span aria-disabled="true" style={DISABLED_STYLE}>
                        Berikutnya →
                    </span>
                )}
            </nav>
        );
    }

    const last = Math.max(1, Number(paginator.last_page) || 1);
    const current = Math.min(Math.max(1, Number(paginator.current_page) || 1), last);

    if (last <= 1) return null;

    return (
        <nav aria-label="Pagination" className={className} style={NAV_STYLE}>
            {pageItems(current, last).map((item, index) => {
                if (item === ELLIPSIS) {
                    return (
                        <span key={`${ELLIPSIS}-${index}`} aria-hidden="true" style={ELLIPSIS_STYLE}>
                            …
                        </span>
                    );
                }

                if (item === current) {
                    return (
                        <span key={item} aria-current="page" style={ACTIVE_STYLE}>
                            {item}
                        </span>
                    );
                }

                return (
                    <Link key={item} href={pageHref(url, item)} style={LINK_STYLE} preserveScroll>
                        {item}
                    </Link>
                );
            })}
        </nav>
    );
}
