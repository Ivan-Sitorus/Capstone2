import { afterEach, describe, expect, it, vi } from 'vitest';
import { act, renderHook } from '@testing-library/react';
import useMediaQuery, { MOBILE_BREAKPOINT_QUERY, useIsMobile } from '@/Hooks/useMediaQuery';

interface FakeMediaQueryList {
    matches: boolean;
    media: string;
    listeners: Array<(event: MediaQueryListEvent) => void>;
    addEventListener: ReturnType<typeof vi.fn>;
    removeEventListener: ReturnType<typeof vi.fn>;
    dispatch: (matches: boolean) => void;
}

function installMatchMedia(initialMatches: boolean): { lists: FakeMediaQueryList[]; matchMedia: ReturnType<typeof vi.fn> } {
    const lists: FakeMediaQueryList[] = [];
    const matchMedia = vi.fn((query: string) => {
        const list: FakeMediaQueryList = {
            matches: initialMatches,
            media: query,
            listeners: [],
            addEventListener: vi.fn((event: string, listener: (event: MediaQueryListEvent) => void) => {
                if (event === 'change') list.listeners.push(listener);
            }),
            removeEventListener: vi.fn((event: string, listener: (event: MediaQueryListEvent) => void) => {
                list.listeners = list.listeners.filter((item) => item !== listener);
            }),
            dispatch: (matches: boolean) => {
                list.matches = matches;
                list.listeners.forEach((listener) => listener({ matches, media: query } as MediaQueryListEvent));
            },
        };
        lists.push(list);
        return list;
    });

    vi.stubGlobal('matchMedia', matchMedia);

    return { lists, matchMedia };
}

describe('useMediaQuery', () => {
    afterEach(() => {
        vi.unstubAllGlobals();
    });

    it('reads the initial match and reacts to change events', () => {
        const { lists } = installMatchMedia(true);

        const { result } = renderHook(() => useMediaQuery('(max-width: 767px)'));
        expect(result.current).toBe(true);

        const list = lists[lists.length - 1] as FakeMediaQueryList;
        act(() => list.dispatch(false));
        expect(result.current).toBe(false);

        act(() => list.dispatch(true));
        expect(result.current).toBe(true);
    });

    it('subscribes on mount and unsubscribes on unmount', () => {
        const { lists } = installMatchMedia(false);

        const { unmount } = renderHook(() => useMediaQuery('(min-width: 768px)'));
        const list = lists[lists.length - 1] as FakeMediaQueryList;

        expect(list.addEventListener).toHaveBeenCalledWith('change', expect.any(Function));
        expect(list.listeners).toHaveLength(1);

        unmount();

        expect(list.removeEventListener).toHaveBeenCalledWith('change', expect.any(Function));
        expect(list.listeners).toHaveLength(0);
    });

    it('re-subscribes when the query changes', () => {
        const { lists } = installMatchMedia(true);

        const { rerender } = renderHook(({ query }) => useMediaQuery(query), {
            initialProps: { query: '(max-width: 600px)' },
        });

        rerender({ query: '(max-width: 900px)' });

        expect(lists.length).toBeGreaterThanOrEqual(3);
        const previous = lists[1] as FakeMediaQueryList;
        const current = lists[lists.length - 1] as FakeMediaQueryList;
        expect(previous.removeEventListener).toHaveBeenCalled();
        expect(current.addEventListener).toHaveBeenCalled();
        expect(current.media).toBe('(max-width: 900px)');
    });

    it('returns false when matchMedia is unavailable', () => {
        vi.stubGlobal('matchMedia', undefined);

        const { result } = renderHook(() => useMediaQuery('(max-width: 767px)'));

        expect(result.current).toBe(false);
    });

    it('uses the mobile breakpoint for useIsMobile', () => {
        const { matchMedia } = installMatchMedia(true);

        const { result } = renderHook(() => useIsMobile());

        expect(result.current).toBe(true);
        expect(matchMedia).toHaveBeenCalledWith(MOBILE_BREAKPOINT_QUERY);
    });
});
