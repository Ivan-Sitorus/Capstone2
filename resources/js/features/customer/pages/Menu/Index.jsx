/**
 * Halaman menu pelanggan: pencarian, ketersediaan stok, dan keranjang.
 *
 * Data: props Inertia + poll 60 detik (categories) + sessionStorage.
 * Side effects: update cart store, sessionStorage cleanup, Inertia navigation.
 */
import { useState, useEffect, useMemo, useRef, useId } from 'react';
import { router, Head, usePoll, usePage } from '@inertiajs/react';
import { ShoppingBag, Coffee, ChevronDown } from 'lucide-react';
import CustomerLayout from '@/Layouts/CustomerLayout';
import CustomerCartPanel from '@/features/customer/components/CustomerCartPanel';
import SearchBox from '@/Components/Common/SearchBox';
import NavCountBadge from '@/Components/Common/NavCountBadge';
import useCart from '@/features/customer/hooks/useCart';
import {
    normalizeMaxItemQuantity,
    maxQuantityForMenu,
} from '@/features/customer/lib/cartRules';
import { useIsMobile } from '@/Hooks/useMediaQuery';
import {
    Button,
    Card,
    CardTitle,
    EmptyState,
    MoneyText,
    PageTitle,
    QuantityStepper,
    SectionLabel,
} from '@/Components/ui/ds';
import { getMenuAvailability } from '@/lib/menuAvailability';

/*
 * The catalog ships as one payload, so the DOM is bounded client-side: cards
 * render in chunks of this size behind "Muat lebih banyak" (U01).
 */
const CHUNK_SIZE = 30;

/* ── Menu card ─────────────────────────────────────────────────── */
function MenuItemCard({
    menu,
    cartItem,
    onAdd,
    onIncrement,
    onDecrement,
    priority = false,
    hasDiscountAccess = false,
    maxItemQuantity,
}) {
    const normalPrice = Number(menu.price);
    const discountedPrice = menu.discounted_price != null ? Number(menu.discounted_price) : null;
    const hasDiscount =
        hasDiscountAccess &&
        discountedPrice !== null &&
        discountedPrice > 0 &&
        discountedPrice < normalPrice;
    const effectivePrice = hasDiscount ? discountedPrice : normalPrice;
    const availability = getMenuAvailability(menu);
    const soldOut = !availability.available;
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
                {soldOut && (
                    <span className="menu-card__stock">
                        {availability.label}
                    </span>
                )}
            </div>

            <div className="menu-card__body">
                <CardTitle as="h3" size="sm" className="menu-card__name">
                    {menu.name}
                </CardTitle>

                <p className="type-price menu-card__price">
                    <MoneyText value={effectivePrice} />
                </p>

                {hasDiscount && (
                    <p className="menu-card__discount">
                        <span className="menu-card__discount-dot" aria-hidden="true" />
                        Harga diskon dari <MoneyText value={normalPrice} />
                    </p>
                )}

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
export default function CustomerMenu({ categories, table }) {
    const [activeCategory, setActiveCategory] = useState('all');
    const [search, setSearch] = useState('');
    const [customer, setCustomer] = useState(null);
    const [ready, setReady] = useState(false);
    const [logoFailed, setLogoFailed] = useState(false);
    const { limits } = usePage().props;
    const maxItemQuantity = normalizeMaxItemQuantity(limits?.customer_max_item_quantity);
    const isMobile = useIsMobile();

    usePoll(60_000, { only: ['categories'] }, { keepAlive: false });

    const { items, addItem, updateQty, setTable, clearCart, total, count } = useCart();

    useEffect(() => {
        try {
            const saved = sessionStorage.getItem('minepos_customer');
            if (!saved) {
                clearCart();
                const fallback = table?.short_code ?? '';
                router.visit(
                    fallback
                        ? route('customer.entry', { meja: fallback })
                        : route('customer.entry'),
                );
                return;
            }
            const data = JSON.parse(saved);
            if (!data.name) {
                sessionStorage.removeItem('minepos_customer');
                clearCart();
                const fallback = table?.short_code ?? '';
                router.visit(
                    fallback
                        ? route('customer.entry', { meja: fallback })
                        : route('customer.entry'),
                );
                return;
            }
            if (table?.short_code && data.tableCode !== table.short_code) {
                sessionStorage.removeItem('minepos_customer');
                clearCart();
                router.visit(route('customer.entry', { meja: table.short_code }));
                return;
            }
            setCustomer(data);
            setTable(table?.short_code ?? data.tableCode ?? null);
            setReady(true);
        } catch (_) {
            clearCart();
            router.visit(route('customer.entry'));
        }
    }, [table?.short_code, setTable, clearCart]);

    const cartMap = useMemo(() => {
        const map = {};
        items.forEach((item) => {
            map[item.menuId] = item;
        });
        return map;
    }, [items]);

    const allMenus = useMemo(
        () => categories.flatMap((category) => category.menus.map((menu) => ({ ...menu, categoryName: category.name }))),
        [categories],
    );

    const filtered = useMemo(() => {
        let list =
            activeCategory === 'all'
                ? allMenus
                : allMenus.filter((menu) => menu.categoryName === activeCategory);
        if (search.trim()) {
            const query = search.toLowerCase();
            list = list.filter((menu) => menu.name.toLowerCase().includes(query));
        }
        return list;
    }, [allMenus, activeCategory, search]);

    const filterKey = `${activeCategory}|${search}`;
    const [chunk, setChunk] = useState({ filterKey, count: CHUNK_SIZE });
    const visibleCount = chunk.filterKey === filterKey ? chunk.count : CHUNK_SIZE;
    const visible = useMemo(() => filtered.slice(0, visibleCount), [filtered, visibleCount]);
    const hasMore = visible.length < filtered.length;

    const chipsRef = useRef(null);
    const chipsId = useId();
    const [chipsExpanded, setChipsExpanded] = useState(false);
    const [chipsOverflow, setChipsOverflow] = useState(false);

    useEffect(() => {
        const row = chipsRef.current;
        if (!row) return undefined;

        function measure() {
            const wrap = row.parentElement;
            const wrapStyle = wrap ? getComputedStyle(wrap) : null;
            const available =
                wrap && wrapStyle
                    ? wrap.clientWidth -
                      parseFloat(wrapStyle.paddingLeft) -
                      parseFloat(wrapStyle.paddingRight)
                    : row.clientWidth;
            const gap = parseFloat(getComputedStyle(row).columnGap) || 0;
            const content = Array.from(row.children).reduce(
                (sum, child) => sum + child.offsetWidth,
                gap * Math.max(0, row.children.length - 1),
            );
            const overflows = content > available + 1;
            setChipsOverflow(overflows);
            if (!overflows) setChipsExpanded(false);
        }

        measure();
        window.addEventListener('resize', measure);
        const observer =
            typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(measure);
        observer?.observe(row);

        return () => {
            window.removeEventListener('resize', measure);
            observer?.disconnect();
        };
    }, [ready, categories, activeCategory, search]);

    if (!ready) return null;

    function renderCard(menu, index) {
        return (
            <MenuItemCard
                key={menu.id}
                menu={menu}
                priority={index < 4}
                cartItem={cartMap[menu.id]}
                hasDiscountAccess={!!customer?.hasDiscountAccess}
                maxItemQuantity={maxItemQuantity}
                onAdd={() => addItem(menu)}
                onIncrement={() => updateQty(menu.id, (cartMap[menu.id]?.quantity ?? 0) + 1)}
                onDecrement={() => updateQty(menu.id, (cartMap[menu.id]?.quantity ?? 0) - 1)}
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
                            {logoFailed ? (
                                <span className="menu-hero__logo-fallback" aria-hidden="true">
                                    MinePOS
                                </span>
                            ) : (
                                <img
                                    src="/images/logo.jpg"
                                    alt="MinePOS"
                                    fetchPriority="high"
                                    loading="eager"
                                    onError={() => setLogoFailed(true)}
                                />
                            )}
                        </div>

                        <div className="menu-hero__text">
                            <SectionLabel as="p" className="menu-hero__greeting">
                                Selamat datang,
                            </SectionLabel>
                            <PageTitle compact className="menu-hero__name">
                                {customer?.name ?? 'Pelanggan'}
                                <span className="menu-hero__table">
                                    • Meja {table?.table_number ?? customer?.tableNumber ?? '-'}
                                </span>
                            </PageTitle>
                        </div>
                    </div>

                    <SearchBox
                        variant="brand"
                        value={search}
                        onChange={setSearch}
                        placeholder="Cari menu favoritmu..."
                        label="Cari menu"
                    />
                </header>

                <div className="chips-wrap" data-expanded={chipsExpanded}>
                    <div
                        ref={chipsRef}
                        id={chipsId}
                        className="chips"
                        role="group"
                        aria-label="Kategori menu"
                    >
                        {[{ id: 'all', name: 'Semua' }, ...categories].map((category) => {
                            const categoryName = category.id === 'all' ? 'all' : category.name;
                            const active = activeCategory === categoryName;
                            return (
                                <button
                                    key={category.id}
                                    type="button"
                                    className="chip"
                                    aria-pressed={active}
                                    onClick={() => setActiveCategory(categoryName)}
                                >
                                    {category.name}
                                </button>
                            );
                        })}
                    </div>

                    {chipsOverflow && (
                        <button
                            type="button"
                            className="chips-toggle"
                            aria-expanded={chipsExpanded}
                            aria-controls={chipsId}
                            aria-label={
                                chipsExpanded ? 'Ringkas kategori menu' : 'Tampilkan semua kategori'
                            }
                            onClick={() => setChipsExpanded((value) => !value)}
                        >
                            <ChevronDown
                                size={18}
                                className="chips-toggle__icon"
                                aria-hidden="true"
                            />
                        </button>
                    )}
                </div>

                <div className="menu-page__layout">
                    <div className="menu-page__main">
                        {filtered.length === 0 ? (
                            <EmptyState
                                icon={<Coffee size={28} strokeWidth={1.5} />}
                                title="Tidak ada menu ditemukan"
                                description="Coba kata kunci atau kategori lain."
                            />
                        ) : (
                            <div className="menu-group">
                                <div className="menu-group__head">
                                    <SectionLabel as="h2" className="menu-group__label">
                                        {filtered.length} Menu
                                    </SectionLabel>
                                </div>
                                <div className="menu-grid">{visible.map(renderCard)}</div>
                            </div>
                        )}

                        {filtered.length > CHUNK_SIZE && (
                            <div className="menu-page__more">
                                <p className="menu-page__more-count" aria-live="polite">
                                    {hasMore
                                        ? `Menampilkan ${visible.length} dari ${filtered.length} menu`
                                        : `Semua ${filtered.length} menu ditampilkan`}
                                </p>
                                {hasMore && (
                                    <Button
                                        variant="secondary"
                                        onClick={() =>
                                            setChunk({ filterKey, count: visibleCount + CHUNK_SIZE })
                                        }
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
                                menus={allMenus}
                                maxItemQuantity={maxItemQuantity}
                                hasDiscountAccess={!!customer?.hasDiscountAccess}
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
                                <NavCountBadge count={count} className="cart-bar__badge" />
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
