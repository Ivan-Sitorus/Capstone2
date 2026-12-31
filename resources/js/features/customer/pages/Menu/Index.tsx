/**
 * Halaman menu pelanggan: pencarian/filter server-side, halaman menu
 * terbatas, ketersediaan stok segar, dan keranjang.
 *
 * Data: props Inertia (halaman pertama + metadata kategori) + endpoint
 * `customer.menu.data` untuk filter/halaman berikutnya + pool/cache hasil
 * filter in-memory (fast path scope lengkap) + snapshot 60 detik untuk ID
 * menu yang sedang tampil + sessionStorage.
 * Side effects: request data/snapshot, update cart store, Inertia navigation.
 */
import { useState, useEffect, useMemo, useRef, useId, useCallback } from 'react';
import { router, Head, usePage } from '@inertiajs/react';
import axios from 'axios';
import { ShoppingBag, Coffee, ChevronDown } from 'lucide-react';
import CustomerLayout from '@/Layouts/CustomerLayout';
import CustomerCartPanel from '@/features/customer/components/CustomerCartPanel';
import CafeLogo from '@/Components/Common/CafeLogo';
import SearchBox from '@/Components/Common/SearchBox';
import useCart from '@/features/customer/hooks/useCart';
import {
    clearCustomerSession,
    hasServerCustomerIdentity,
    hydrateFromServerCustomer,
    isValidCustomerPhone,
    readCustomerSession,
    syncIdentityToServer,
    writeCustomerSession,
} from '@/features/customer/lib/customerSession';
import { normalizeMaxItemQuantity, maxQuantityForMenu, menuAvailability } from '@/features/customer/lib/cartRules';
import { isRecord } from '@/features/customer/lib/guards';
import {
    appendUniqueMenus,
    applySnapshotToCache,
    applySnapshotToPool,
    buildMenuResult,
    countPoolMenusForScope,
    createMenuCache,
    createMenuPool,
    emptyMenuResult,
    getMenuScopeCompleteness,
    menuFilterKey,
    menuScopeKey,
    mergeSnapshotMenus,
    refreshCachedResult,
    upsertPoolMenus,
} from '@/features/customer/lib/menuCache';
import { fetchMenuSnapshot, isRequestCanceled, MENU_POLL_INTERVAL_MS } from '@/features/customer/lib/menuSnapshot';
import { useIsMobile } from '@/Hooks/useMediaQuery';
import {
    Button,
    Card,
    CardTitle,
    EmptyState,
    FilterChips,
    MoneyText,
    PageTitle,
    QuantityStepper,
    SectionLabel,
} from '@/Components/ui/ds';
import type { FilterChipItem } from '@/Components/ui/ds';
import type { CustomerSession } from '@/features/customer/lib/customerSession';
import type { MenuPool, MenuResultCache } from '@/features/customer/lib/menuCache';
import type { CartItem } from '@/features/customer/types';
import type { CustomerMenuDataResponse, CustomerMenuFilters, CustomerMenuPagination } from '@/types/api';
import type { Menu } from '@/types/models';
import type { CustomerMenuPageProps } from '@/types/pages';
import type { SharedProps } from '@/types/shared';

const SEARCH_DEBOUNCE_MS = 300;

const DEFAULT_PER_PAGE = 30;

type MenuLoadRequest = {
    category: number | null;
    search: string;
    page: number;
    append: boolean;
};

function parseMenuDataResponse(data: unknown): CustomerMenuDataResponse {
    if (!isRecord(data) || !Array.isArray(data.menus) || !isRecord(data.filters) || !isRecord(data.pagination)) {
        throw new Error('Respons menu tidak valid.');
    }

    const rawFilters = data.filters;
    const rawPagination = data.pagination;

    const menus = data.menus.filter(
        (item): item is Menu => isRecord(item) && typeof item.id === 'number' && typeof item.name === 'string',
    );

    const filters: CustomerMenuFilters = {
        category: typeof rawFilters.category === 'number' ? rawFilters.category : null,
        search: typeof rawFilters.search === 'string' ? rawFilters.search : '',
    };

    const pagination: CustomerMenuPagination = {
        page: typeof rawPagination.page === 'number' ? rawPagination.page : 1,
        per_page: typeof rawPagination.per_page === 'number' ? rawPagination.per_page : DEFAULT_PER_PAGE,
        total: typeof rawPagination.total === 'number' ? rawPagination.total : 0,
        has_more: rawPagination.has_more === true,
    };

    return { menus, filters, pagination };
}

/* ── Menu card ─────────────────────────────────────────────────── */
interface MenuItemCardProps {
    menu: Menu;
    cartItem: CartItem | undefined;
    onAdd: () => void;
    onIncrement: () => void;
    onDecrement: () => void;
    priority?: boolean;
    hasDiscountAccess?: boolean;
    maxItemQuantity: number;
}

function MenuItemCard({
    menu,
    cartItem,
    onAdd,
    onIncrement,
    onDecrement,
    priority = false,
    hasDiscountAccess = false,
    maxItemQuantity,
}: MenuItemCardProps) {
    const normalPrice = Number(menu.price);
    const discountedPrice = menu.discounted_price != null ? Number(menu.discounted_price) : null;
    const hasDiscount =
        hasDiscountAccess && discountedPrice !== null && discountedPrice > 0 && discountedPrice < normalPrice;
    const effectivePrice = hasDiscount && discountedPrice !== null ? discountedPrice : normalPrice;
    const soldOut = !menuAvailability(menu).available;
    const maxQuantity = maxQuantityForMenu(menu, maxItemQuantity);

    return (
        <article className="menu-card">
            <div className="menu-card__media">
                {menu.image ? (
                    <img
                        src={menu.image}
                        alt={menu.name}
                        loading={priority ? 'eager' : 'lazy'}
                        decoding={priority ? 'sync' : 'async'}
                    />
                ) : (
                    <Coffee size={28} color="rgba(193,154,107,0.70)" strokeWidth={1.5} aria-hidden="true" />
                )}
            </div>

            <div className="menu-card__body">
                <CardTitle as="h3" size="sm" className="menu-card__name">
                    {menu.name}
                </CardTitle>

                {hasDiscount && (
                    <p className="menu-card__original">
                        <MoneyText value={normalPrice} />
                    </p>
                )}

                <p className="type-price type-price--strong menu-card__price">
                    <MoneyText className="type-price--strong" value={effectivePrice} />
                </p>

                <div className="menu-card__actions">
                    {cartItem ? (
                        <div className="menu-card__stepper">
                            <QuantityStepper
                                value={cartItem.quantity}
                                min={0}
                                max={maxQuantity}
                                disabled={soldOut}
                                onIncrement={onIncrement}
                                onDecrement={onDecrement}
                                label={menu.name}
                                size="sm"
                            />
                        </div>
                    ) : soldOut ? (
                        <Button variant="secondary" size="sm" block disabled>
                            Habis
                        </Button>
                    ) : (
                        <Button size="sm" block className="menu-card__add" onClick={onAdd}>
                            + Tambah
                        </Button>
                    )}
                </div>
            </div>
        </article>
    );
}

/* ── Halaman utama ─────────────────────────────────────────────── */
export default function CustomerMenu({
    categories,
    menus: initialMenus,
    filters,
    pagination: initialPagination,
    table,
}: CustomerMenuPageProps) {
    const [activeCategory, setActiveCategory] = useState<number | null>(filters.category);
    const [searchInput, setSearchInput] = useState(filters.search);
    const [debouncedSearch, setDebouncedSearch] = useState(filters.search);
    const [menuList, setMenuList] = useState<Menu[]>(initialMenus);
    const [pagination, setPagination] = useState<CustomerMenuPagination>(initialPagination);
    const [loading, setLoading] = useState(false);
    const [loadingMore, setLoadingMore] = useState(false);
    const [loadError, setLoadError] = useState('');
    const [failedRequest, setFailedRequest] = useState<MenuLoadRequest | null>(null);
    const [customer, setCustomer] = useState<CustomerSession | null>(null);
    const [ready, setReady] = useState(false);
    const { limits, cafe, customer: serverCustomer } = usePage().props as SharedProps;
    const maxItemQuantity = normalizeMaxItemQuantity(limits?.customer_max_item_quantity);
    const isMobile = useIsMobile();
    const tableShortCode = table?.short_code ?? null;
    const tableNumberProp = table?.table_number ?? null;

    const requestIdRef = useRef(0);
    const menuGenerationRef = useRef(0);
    const controllerRef = useRef<AbortController | null>(null);
    const loadedFilterKeyRef = useRef(menuFilterKey(filters.category, filters.search));
    const menuListRef = useRef<Menu[]>(initialMenus);
    const loadingRef = useRef(false);

    const [menuPool] = useState<MenuPool>(() => createMenuPool(initialMenus));
    const [menuCache] = useState<MenuResultCache>(() => createMenuCache(initialMenus, filters, initialPagination));
    const [exhaustedScopes] = useState<Set<string>>(() => {
        const scopes = new Set<string>();
        if (
            filters.search.trim() === '' &&
            !initialPagination.has_more &&
            initialMenus.length >= initialPagination.total
        ) {
            scopes.add(menuScopeKey(filters.category));
        }
        return scopes;
    });
    const catalogTotalRef = useRef<number | null>(
        filters.category === null && filters.search.trim() === '' ? initialPagination.total : null,
    );
    const perPageRef = useRef(initialPagination.per_page);

    useEffect(() => {
        menuListRef.current = menuList;
    }, [menuList]);

    useEffect(() => {
        loadingRef.current = loading || loadingMore;
    }, [loading, loadingMore]);

    const { items, addItem, updateQty, setTable, clearCart, total, count } = useCart();

    useEffect(() => {
        let cancelled = false;

        function redirectToEntry(): void {
            const fallback = tableShortCode ?? '';
            router.visit(fallback ? route('customer.entry', { meja: fallback }) : route('customer.entry'));
        }

        async function initializeCustomer(): Promise<void> {
            const cached = readCustomerSession();
            const effective = hydrateFromServerCustomer(serverCustomer, cached);

            // Sesi server kanonik; cache hanya dipakai bila server belum punya identitas.
            if (!effective?.name || !isValidCustomerPhone(effective.phone)) {
                clearCustomerSession();
                clearCart();
                redirectToEntry();
                return;
            }

            if (tableShortCode && effective.tableCode && tableShortCode !== effective.tableCode) {
                clearCustomerSession();
                clearCart();
                router.visit(route('customer.entry', { meja: tableShortCode }));
                return;
            }

            const session: CustomerSession = {
                name: effective.name,
                phone: effective.phone,
                hasDiscountAccess: effective.hasDiscountAccess === true,
                tableCode: tableShortCode ?? effective.tableCode ?? null,
                tableNumber: tableNumberProp ?? effective.tableNumber ?? null,
            };

            if (!hasServerCustomerIdentity(serverCustomer)) {
                try {
                    await syncIdentityToServer(session);
                } catch (_) {
                    if (cancelled) return;
                    clearCustomerSession();
                    clearCart();
                    redirectToEntry();
                    return;
                }
                if (cancelled) return;
            }

            writeCustomerSession(session);
            setCustomer(session);
            setTable(tableShortCode ?? session.tableCode ?? null);
            setReady(true);
        }

        void initializeCustomer();

        return () => {
            cancelled = true;
        };
    }, [tableShortCode, tableNumberProp, serverCustomer, setTable, clearCart]);

    useEffect(() => {
        const timer = window.setTimeout(() => {
            setDebouncedSearch(searchInput.trim());
        }, SEARCH_DEBOUNCE_MS);

        return () => window.clearTimeout(timer);
    }, [searchInput]);

    const applyLocalResult = useCallback(
        (result: CustomerMenuDataResponse): void => {
            const key = menuFilterKey(result.filters.category, result.filters.search);

            requestIdRef.current += 1;
            controllerRef.current?.abort();
            controllerRef.current = null;
            menuGenerationRef.current += 1;

            menuCache.set(key, result);
            loadedFilterKeyRef.current = key;
            perPageRef.current = result.pagination.per_page;
            menuListRef.current = result.menus;

            setLoading(false);
            setLoadingMore(false);
            setLoadError('');
            setFailedRequest(null);
            setMenuList(result.menus);
            setPagination(result.pagination);
        },
        [menuCache],
    );

    const fetchMenus = useCallback(
        async (request: MenuLoadRequest): Promise<void> => {
            const requestId = requestIdRef.current + 1;
            requestIdRef.current = requestId;
            menuGenerationRef.current += 1;
            controllerRef.current?.abort();
            const controller = typeof AbortController === 'undefined' ? null : new AbortController();
            controllerRef.current = controller;

            setLoadError('');
            setFailedRequest(null);

            if (request.append) {
                setLoadingMore(true);
            } else {
                setLoading(true);
                setLoadingMore(false);
                setMenuList([]);
                setPagination((previous) => ({ ...previous, page: 1, total: 0, has_more: false }));
                loadedFilterKeyRef.current = menuFilterKey(request.category, request.search);
            }

            try {
                const params: Record<string, string | number> = { page: request.page };
                if (request.category !== null) params.category = request.category;
                if (request.search !== '') params.search = request.search;

                const response = await axios.get<unknown>(route('customer.menu.data'), {
                    params,
                    ...(controller ? { signal: controller.signal } : {}),
                });

                if (requestId !== requestIdRef.current) return;

                const payload = parseMenuDataResponse(response.data);
                const serverSearch = payload.filters.search.trim();
                const serverKey = menuFilterKey(payload.filters.category, serverSearch);

                upsertPoolMenus(menuPool, payload.menus);

                if (payload.filters.category === null && serverSearch === '') {
                    catalogTotalRef.current = payload.pagination.total;
                }
                if (
                    serverSearch === '' &&
                    !payload.pagination.has_more &&
                    countPoolMenusForScope(menuPool, payload.filters.category) >= payload.pagination.total
                ) {
                    exhaustedScopes.add(menuScopeKey(payload.filters.category));
                }

                if (request.append) {
                    const cached = menuCache.get(serverKey);
                    const baseMenus = cached ? cached.menus : menuListRef.current;
                    const mergedMenus = appendUniqueMenus(baseMenus, payload.menus);

                    menuCache.set(serverKey, {
                        menus: mergedMenus,
                        filters: { category: payload.filters.category, search: serverSearch },
                        pagination: payload.pagination,
                    });
                    menuListRef.current = mergedMenus;
                    setMenuList(mergedMenus);
                } else {
                    menuGenerationRef.current += 1;
                    menuCache.set(serverKey, {
                        menus: payload.menus,
                        filters: { category: payload.filters.category, search: serverSearch },
                        pagination: payload.pagination,
                    });
                    menuListRef.current = payload.menus;
                    setMenuList(payload.menus);
                }

                loadedFilterKeyRef.current = serverKey;
                perPageRef.current = payload.pagination.per_page;
                setPagination(payload.pagination);
            } catch (error) {
                if (requestId !== requestIdRef.current || isRequestCanceled(error)) return;

                setLoadError('Gagal memuat menu. Periksa koneksi lalu coba lagi.');
                setFailedRequest(request);
            } finally {
                if (requestId === requestIdRef.current) {
                    setLoading(false);
                    setLoadingMore(false);
                }
            }
        },
        [exhaustedScopes, menuCache, menuPool],
    );

    const resolveMenuFilter = useCallback(
        (category: number | null, search: string): void => {
            const normalizedSearch = search.trim();
            const key = menuFilterKey(category, normalizedSearch);

            if (key === loadedFilterKeyRef.current) return;

            const completeness = getMenuScopeCompleteness(category, {
                pool: menuPool,
                catalogTotal: catalogTotalRef.current,
                categories,
                exhaustedScopes,
            });

            if (completeness.complete) {
                const perPage = perPageRef.current;
                const result =
                    completeness.expected === 0
                        ? emptyMenuResult(category, normalizedSearch, perPage)
                        : buildMenuResult(menuPool, category, normalizedSearch, perPage);
                applyLocalResult(result);
                return;
            }

            const cached = menuCache.get(key);
            if (cached) {
                applyLocalResult(refreshCachedResult(cached, menuPool));
                return;
            }

            void fetchMenus({
                category,
                search: normalizedSearch,
                page: 1,
                append: false,
            });
        },
        [applyLocalResult, categories, exhaustedScopes, fetchMenus, menuCache, menuPool],
    );

    useEffect(() => {
        const key = menuFilterKey(activeCategory, debouncedSearch);

        if (key === loadedFilterKeyRef.current) return;

        resolveMenuFilter(activeCategory, debouncedSearch);
    }, [activeCategory, debouncedSearch, resolveMenuFilter]);

    useEffect(
        () => () => {
            requestIdRef.current += 1;
            controllerRef.current?.abort();
        },
        [],
    );

    // Poll snapshot ringan hanya untuk ID menu yang sedang dimuat di layar.
    useEffect(() => {
        if (!ready) return undefined;

        let disposed = false;
        let busy = false;
        let controller: AbortController | null = null;

        async function pollSnapshot(): Promise<void> {
            if (disposed || busy || loadingRef.current) return;

            const ids = menuListRef.current.map((menu) => menu.id);
            if (ids.length === 0) return;

            const requestedIds = new Set(ids);
            const generation = menuGenerationRef.current;
            busy = true;
            controller = typeof AbortController === 'undefined' ? null : new AbortController();

            try {
                const fresh = await fetchMenuSnapshot(ids, controller?.signal ?? undefined);

                // Abaikan snapshot jika daftar/filter berubah selagi request
                // berjalan agar data lama tidak menimpa hasil filter baru.
                if (disposed || generation !== menuGenerationRef.current) return;

                applySnapshotToPool(menuPool, fresh, requestedIds);
                applySnapshotToCache(menuCache, fresh, requestedIds);
                setMenuList((previous) => mergeSnapshotMenus(previous, fresh, requestedIds));
            } catch (snapshotError) {
                if (isRequestCanceled(snapshotError)) return;
                // Gagal jaringan: pertahankan daftar dan coba lagi pada interval berikutnya.
            } finally {
                busy = false;
            }
        }

        const timer = window.setInterval(() => {
            void pollSnapshot();
        }, MENU_POLL_INTERVAL_MS);

        return () => {
            disposed = true;
            controller?.abort();
            window.clearInterval(timer);
        };
    }, [menuCache, menuPool, ready]);

    const cartMap = useMemo(() => {
        const map = new Map<number, CartItem>();
        items.forEach((item) => {
            map.set(item.menuId, item);
        });
        return map;
    }, [items]);

    const categoryOptions: readonly FilterChipItem[] = [
        { key: 'all', label: 'Semua' },
        ...categories.map((category) => ({ key: String(category.id), label: category.name })),
    ];

    const chipsRef = useRef<HTMLDivElement>(null);
    const chipsId = useId();
    const [chipsExpanded, setChipsExpanded] = useState(false);
    const [chipsOverflow, setChipsOverflow] = useState(false);

    useEffect(() => {
        const row = chipsRef.current;
        if (!row) return undefined;

        const rowElement: HTMLDivElement = row;

        function measure(): void {
            const wrap = rowElement.parentElement;
            const wrapStyle = wrap ? getComputedStyle(wrap) : null;
            const available =
                wrap && wrapStyle
                    ? wrap.clientWidth - parseFloat(wrapStyle.paddingLeft) - parseFloat(wrapStyle.paddingRight)
                    : rowElement.clientWidth;
            const gap = parseFloat(getComputedStyle(rowElement).columnGap) || 0;
            const content = Array.from(rowElement.children).reduce(
                (sum, child) => sum + (child instanceof HTMLElement ? child.offsetWidth : 0),
                gap * Math.max(0, rowElement.children.length - 1),
            );
            const overflows = content > available + 1;
            setChipsOverflow(overflows);
            if (!overflows) setChipsExpanded(false);
        }

        measure();
        window.addEventListener('resize', measure);
        const observer = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(measure);
        observer?.observe(row);

        return () => {
            window.removeEventListener('resize', measure);
            observer?.disconnect();
        };
    }, [ready, categories, activeCategory, searchInput]);

    if (!ready) return null;

    const tableNumber = tableNumberProp ?? customer?.tableNumber ?? null;
    const hasTableNumber = tableNumber !== null && tableNumber !== '';
    const showGroupLabel = !loading && pagination.total > 0;

    function renderCard(menu: Menu, index: number) {
        return (
            <MenuItemCard
                key={menu.id}
                menu={menu}
                priority={index < 4}
                cartItem={cartMap.get(menu.id)}
                hasDiscountAccess={!!customer?.hasDiscountAccess}
                maxItemQuantity={maxItemQuantity}
                onAdd={() => addItem(menu)}
                onIncrement={() => updateQty(menu.id, (cartMap.get(menu.id)?.quantity ?? 0) + 1)}
                onDecrement={() => updateQty(menu.id, (cartMap.get(menu.id)?.quantity ?? 0) - 1)}
            />
        );
    }

    return (
        <CustomerLayout activeTab="menu">
            <Head>
                <title>Menu - MinePOS</title>
            </Head>

            <div className="menu-page">
                <header className="menu-page__header">
                    <div className="menu-hero">
                        <div className="menu-hero__logo">
                            <CafeLogo src={cafe?.logo_url} alt={cafe?.name || 'MinePOS'} size={48} />
                        </div>

                        <div className="menu-hero__text">
                            <SectionLabel as="p" className="menu-hero__greeting">
                                Selamat datang,
                            </SectionLabel>
                            <PageTitle compact className="menu-hero__name">
                                {customer?.name ?? 'Pelanggan'}
                                {hasTableNumber && <span className="menu-hero__table">• Meja {tableNumber}</span>}
                            </PageTitle>
                        </div>
                    </div>

                    <SearchBox
                        variant="brand"
                        value={searchInput}
                        onChange={setSearchInput}
                        placeholder="Cari menu favoritmu..."
                        label="Cari menu"
                    />
                </header>

                <div className="chips-wrap" data-expanded={chipsExpanded}>
                    <FilterChips
                        items={categoryOptions}
                        value={activeCategory === null ? 'all' : String(activeCategory)}
                        onChange={(key) => {
                            if (loading) return;
                            const nextCategory = key === 'all' ? null : Number(key);
                            if (nextCategory === activeCategory) return;
                            setActiveCategory(nextCategory);
                        }}
                        layout="scroll"
                        className="chips"
                        id={chipsId}
                        rowRef={chipsRef}
                        label="Kategori menu"
                        disabled={loading}
                    />

                    {chipsOverflow && (
                        <button
                            type="button"
                            className="chips-toggle"
                            aria-expanded={chipsExpanded}
                            aria-controls={chipsId}
                            aria-label={chipsExpanded ? 'Ringkas kategori menu' : 'Tampilkan semua kategori'}
                            onClick={() => setChipsExpanded((value) => !value)}
                        >
                            <ChevronDown size={18} className="chips-toggle__icon" aria-hidden="true" />
                        </button>
                    )}
                </div>

                <div className="menu-page__group-head">
                    <SectionLabel as="h2" className="menu-group__label" aria-hidden={showGroupLabel ? undefined : true}>
                        {showGroupLabel ? `${pagination.total} Menu` : '\u00A0'}
                    </SectionLabel>
                </div>

                <div className="menu-page__layout">
                    <div className="menu-page__main">
                        {loadError !== '' && (
                            <div className="notice" data-tone="danger" role="alert">
                                <p>{loadError}</p>
                                {failedRequest && (
                                    <Button
                                        variant="secondary"
                                        size="sm"
                                        onClick={() => {
                                            if (failedRequest) void fetchMenus(failedRequest);
                                        }}
                                    >
                                        Coba lagi
                                    </Button>
                                )}
                            </div>
                        )}

                        {loading ? (
                            <p className="menu-page__more-count" role="status">
                                Memuat menu...
                            </p>
                        ) : menuList.length > 0 ? (
                            <div className="menu-grid" aria-busy={loadingMore || undefined}>
                                {menuList.map(renderCard)}
                            </div>
                        ) : loadError === '' ? (
                            <EmptyState
                                icon={<Coffee size={28} strokeWidth={1.5} />}
                                title="Tidak ada menu ditemukan"
                                description="Coba kata kunci atau kategori lain."
                            />
                        ) : null}

                        {pagination.total > pagination.per_page && !loading && (
                            <div className="menu-page__more">
                                <p className="menu-page__more-count" aria-live="polite">
                                    {pagination.has_more
                                        ? `Menampilkan ${menuList.length} dari ${pagination.total} menu`
                                        : `Semua ${pagination.total} menu ditampilkan`}
                                </p>
                                {pagination.has_more && (
                                    <Button
                                        variant="secondary"
                                        disabled={loadingMore || loading}
                                        onClick={() => {
                                            if (loadingMore || loading) return;

                                            void fetchMenus({
                                                category: activeCategory,
                                                search: debouncedSearch,
                                                page: pagination.page + 1,
                                                append: true,
                                            });
                                        }}
                                    >
                                        Muat lebih banyak
                                    </Button>
                                )}
                            </div>
                        )}
                    </div>

                    {/* Dua kolom di tablet/desktop: aside adalah surface cart penuh */}
                    <aside className="cart-aside" aria-label="Keranjang">
                        <Card className="cart-aside__inner" padding="none">
                            <CustomerCartPanel
                                variant="aside"
                                maxItemQuantity={maxItemQuantity}
                                hasDiscountAccess={!!customer?.hasDiscountAccess}
                                customer={customer}
                            />
                        </Card>
                    </aside>
                </div>
            </div>

            {/* ── Cart bar (mobile) ── */}
            {isMobile && count > 0 && (
                <div className="cart-bar">
                    <div className="cart-bar__inner">
                        <div className="cart-bar__summary">
                            <span className="cart-bar__icon">
                                <ShoppingBag size={22} aria-hidden="true" />
                            </span>
                            <span className="cart-bar__text">
                                <span className="cart-bar__count">{count} item di keranjang</span>
                                <span className="type-price cart-bar__total">
                                    <MoneyText className="type-price--strong" value={total} />
                                </span>
                            </span>
                        </div>
                        <Button
                            variant="accent"
                            size="sm"
                            className="cart-bar__cta"
                            onClick={() => router.visit(route('customer.cart'))}
                            aria-label="Lihat keranjang"
                        >
                            Lihat Keranjang →
                        </Button>
                    </div>
                </div>
            )}
        </CustomerLayout>
    );
}
