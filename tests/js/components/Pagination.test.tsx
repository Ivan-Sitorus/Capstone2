import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { render, screen, within } from '@testing-library/react';

const page = vi.hoisted(() => ({ url: '/' }));

vi.mock('@inertiajs/react', async () => {
    const React = await import('react');

    interface MockLinkProps {
        href: string;
        children?: ReactNode;
        preserveScroll?: boolean;
        [key: string]: unknown;
    }

    return {
        usePage: () => ({ url: page.url }),
        Link: ({ href, children, preserveScroll: _preserveScroll, ...rest }: MockLinkProps) =>
            React.createElement('a', { href, ...rest }, children),
    };
});

import Pagination from '@/Components/Common/Pagination';

describe('Pagination', () => {
    beforeEach(() => {
        page.url = '/';
    });

    it('renders numbered offset pages with the current page marked', () => {
        page.url = '/kasir/order-history?search=budi&page=5';

        render(<Pagination paginator={{ current_page: 5, last_page: 10 }} />);

        const nav = screen.getByRole('navigation', { name: 'Pagination' });

        expect(nav).toHaveClass('ds-pagination');
        expect(nav).not.toHaveAttribute('style');

        const current = within(nav).getByText('5');
        expect(current).toHaveAttribute('aria-current', 'page');
        expect(current).toHaveClass('ds-pagination__current');
        expect(current).not.toHaveAttribute('style');

        const first = within(nav).getByRole('link', { name: '1' });
        expect(first).toHaveClass('ds-pagination__link');
        expect(first).not.toHaveAttribute('style');
        expect(first).toHaveAttribute('href', '/kasir/order-history?search=budi');
        expect(within(nav).getByRole('link', { name: '4' })).toHaveAttribute(
            'href',
            '/kasir/order-history?search=budi&page=4',
        );
        expect(within(nav).getByRole('link', { name: '6' })).toHaveAttribute(
            'href',
            '/kasir/order-history?search=budi&page=6',
        );
        const ellipses = within(nav).getAllByText('…');
        expect(ellipses).toHaveLength(2);
        expect(ellipses[0]).toHaveClass('ds-pagination__ellipsis');
    });

    it('keeps a caller className alongside the DS pagination classes', () => {
        page.url = '/kasir/piutang';

        render(<Pagination paginator={{ current_page: 1, last_page: 2 }} className="custom-pagination" />);

        const nav = screen.getByRole('navigation', { name: 'Pagination' });
        expect(nav).toHaveClass('ds-pagination', 'custom-pagination');
        expect(nav).not.toHaveClass('cashier-pagination');
    });

    it('clamps an out-of-range current page to the last page', () => {
        page.url = '/kasir?page=99';

        render(<Pagination paginator={{ current_page: 99, last_page: 10 }} />);

        const nav = screen.getByRole('navigation', { name: 'Pagination' });

        expect(within(nav).getByText('10')).toHaveAttribute('aria-current', 'page');
        expect(within(nav).getByRole('link', { name: '9' })).toHaveAttribute('href', '/kasir?page=9');
    });

    it('renders nothing for a single page or a missing paginator', () => {
        const single = render(<Pagination paginator={{ current_page: 1, last_page: 1 }} />);
        expect(single.container).toBeEmptyDOMElement();
        single.unmount();

        const missing = render(<Pagination paginator={null} />);
        expect(missing.container).toBeEmptyDOMElement();
    });

    it('renders cursor navigation with preserved query parameters', () => {
        page.url = '/kasir?search=current&method=cash';

        render(
            <Pagination
                paginator={{
                    prev_page_url: null,
                    next_page_url: '/kasir?cursor=next&search=target',
                }}
            />,
        );

        const prev = screen.getByText('← Sebelumnya');
        expect(prev).toHaveClass('ds-pagination__label');
        expect(prev.closest('.ds-pagination__disabled')).toHaveAttribute('aria-disabled', 'true');
        expect(prev.closest('.ds-pagination__disabled')).not.toHaveAttribute('style');

        const next = screen.getByRole('link', { name: 'Berikutnya →' });
        expect(next).toHaveClass('ds-pagination__link');
        expect(next).toHaveAttribute('href', '/kasir?cursor=next&search=target&method=cash');
        expect(screen.getByRole('navigation', { name: 'Pagination' })).toHaveClass('ds-pagination');
    });

    it('renders nothing for cursor pagination without either link', () => {
        const { container } = render(<Pagination paginator={{ prev_page_url: null, next_page_url: null }} />);

        expect(container).toBeEmptyDOMElement();
    });

    it('honours an explicit cursor variant even when offset fields exist', () => {
        page.url = '/kasir?search=budi';

        render(
            <Pagination
                variant="cursor"
                paginator={{
                    current_page: 2,
                    last_page: 5,
                    prev_page_url: '/kasir?cursor=prev',
                    next_page_url: null,
                }}
            />,
        );

        const prev = screen.getByRole('link', { name: '← Sebelumnya' });
        expect(prev).toHaveClass('ds-pagination__link');
        expect(prev).toHaveAttribute('href', '/kasir?cursor=prev&search=budi');
        expect(screen.queryByText('2')).not.toBeInTheDocument();
    });
});
