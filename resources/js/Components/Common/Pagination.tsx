/**
 * Pagination for Inertia list pages.
 *
 * Offset paginators (`paginate()`) render numbered pages with ellipses; cursor
 * paginators (`cursorPaginate()`) render previous/next only because their
 * pages have no stable numbers. Every link preserves the current query string,
 * so search and filters survive page changes.
 */
import { Link, usePage } from '@inertiajs/react';
import { cx } from '@/Components/ui/ds/utils';
import { ELLIPSIS, pageHref, pageItems, withPreservedQuery } from '@/lib/pagination';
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

export default function Pagination({ paginator, variant, className = '' }: PaginationProps) {
    const { url } = usePage();

    if (!paginator) return null;

    const isOffset = Number.isFinite(Number(paginator.current_page)) && Number.isFinite(Number(paginator.last_page));
    const mode = variant ?? (isOffset ? 'offset' : 'cursor');
    const navClassName = cx('ds-pagination', className);

    if (mode === 'cursor') {
        const prevUrl = withPreservedQuery(paginator.prev_page_url, url);
        const nextUrl = withPreservedQuery(paginator.next_page_url, url);

        if (!prevUrl && !nextUrl) return null;

        return (
            <nav aria-label="Pagination" className={navClassName}>
                {prevUrl ? (
                    <Link href={prevUrl} className="ds-pagination__link ds-pagination__label" preserveScroll>
                        ← Sebelumnya
                    </Link>
                ) : (
                    <span className="ds-pagination__disabled ds-pagination__label" aria-disabled="true">
                        ← Sebelumnya
                    </span>
                )}
                {nextUrl ? (
                    <Link href={nextUrl} className="ds-pagination__link ds-pagination__label" preserveScroll>
                        Berikutnya →
                    </Link>
                ) : (
                    <span className="ds-pagination__disabled ds-pagination__label" aria-disabled="true">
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
        <nav aria-label="Pagination" className={navClassName}>
            {pageItems(current, last).map((item, index) => {
                if (item === ELLIPSIS) {
                    return (
                        <span key={`${ELLIPSIS}-${index}`} aria-hidden="true" className="ds-pagination__ellipsis">
                            …
                        </span>
                    );
                }

                if (item === current) {
                    return (
                        <span key={item} aria-current="page" className="ds-pagination__current">
                            {item}
                        </span>
                    );
                }

                return (
                    <Link key={item} href={pageHref(url, item)} className="ds-pagination__link" preserveScroll>
                        {item}
                    </Link>
                );
            })}
        </nav>
    );
}
