/**
 * Halaman pembuatan pesanan kasir: grid menu, keranjang, dan modal pembayaran.
 *
 * Data: props Inertia (categories) + poll 60 detik.
 * Side effects: POST order kasir, reload props menu.
 */
import { useState, useMemo, useEffect } from 'react';
import type { CSSProperties } from 'react';
import { router, Head, usePoll } from '@inertiajs/react';
import {
    Search,
    X,
    Banknote,
    QrCode,
    User,
    CircleCheck,
    Clock,
    PanelRightClose,
    PanelRightOpen,
    RefreshCw,
    ShoppingCart,
} from 'lucide-react';
import { Drawer } from '@base-ui/react/drawer';
import { useCashierSidebar } from '@/Layouts/CashierLayout';
import MenuGridItem from '@/features/cashier/components/MenuGridItem';
import CartItem from '@/features/cashier/components/CartItem';
import { formatRupiah, formatTime } from '@/helpers';
import { useIsMobile } from '@/Hooks/useMediaQuery';
import { getMenuAvailability } from '@/lib/menuAvailability';
import type { CashierMenu, CartItemData, MenuAvailability } from '@/features/cashier/types';
import type { PaymentMethod } from '@/types/models';
import type { CashierCreateOrderPageProps } from '@/types/pages';

const CART_SNAP_POINTS: number[] = [0.5, 0.9];

type CashierPaymentMethod = Extract<PaymentMethod, 'cash' | 'qris' | 'pay_later'>;

interface Viewport {
    width: number;
    height: number;
}

interface PosStyle extends CSSProperties {
    '--pos-cart-width': string;
    '--pos-tile-min': string;
}

function initialViewport(): Viewport {
    if (typeof window === 'undefined') return { width: 1280, height: 720 };
    return { width: window.innerWidth, height: window.innerHeight };
}

export default function CreateOrder({ categories }: CashierCreateOrderPageProps) {
    const [cartItems, setCartItems] = useState<CartItemData[]>([]);
    const [activeCategory, setActiveCategory] = useState('Semua');
    const [search, setSearch] = useState('');
    const [showPayModal, setShowPayModal] = useState(false);
    const [payMethod, setPayMethod] = useState<CashierPaymentMethod>('cash');
    const [customerName, setCustomerName] = useState('');
    const [customerPhone, setCustomerPhone] = useState('');
    const [processing, setProcessing] = useState(false);
    const [nameError, setNameError] = useState(false);
    const [showSuccess, setShowSuccess] = useState(false);
    const [successTotal, setSuccessTotal] = useState(0);
    const [isCartCollapsed, setIsCartCollapsed] = useState(false);
    const [lastUpdated, setLastUpdated] = useState(() => new Date());
    const [cartSheetOpen, setCartSheetOpen] = useState(false);
    const [cartSnapPoint, setCartSnapPoint] = useState(0.5);

    useEffect(() => {
        if (!cartSheetOpen) return undefined;
        const handleKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') setCartSheetOpen(false);
        };
        document.addEventListener('keydown', handleKeyDown, true);
        return () => document.removeEventListener('keydown', handleKeyDown, true);
    }, [cartSheetOpen]);
    const isMobile: boolean = useIsMobile();

    const menuReloadOptions = () => ({
        only: ['categories'],
        onSuccess: () => setLastUpdated(new Date()),
    });

    const refreshMenu = () => {
        router.reload(menuReloadOptions());
    };

    usePoll(60_000, menuReloadOptions);
    const { collapsed: isLeftSidebarCollapsed } = useCashierSidebar();
    const [viewport, setViewport] = useState<Viewport>(initialViewport);

    /* ── Derived ── */
    const allMenus = useMemo<CashierMenu[]>(
        () => categories.flatMap((c) => c.menus.map((m) => ({ ...m, category: { name: c.name } }))),
        [categories],
    );

    const availabilityByMenuId = useMemo(() => {
        const map: Record<number, MenuAvailability> = {};
        allMenus.forEach((menu) => {
            map[menu.id] = getMenuAvailability(menu);
        });
        return map;
    }, [allMenus]);

    const availabilityFor = (menuId: number): MenuAvailability =>
        availabilityByMenuId[menuId] ?? { available: false, servings: 0, label: 'Habis' };

    const filteredMenus = useMemo(() => {
        let menus = activeCategory === 'Semua' ? allMenus : allMenus.filter((m) => m.category.name === activeCategory);
        if (search.trim()) {
            const query = search.toLowerCase();
            menus = menus.filter((m) => m.name.toLowerCase().includes(query));
        }
        return menus;
    }, [allMenus, activeCategory, search]);

    const [hasDiscountAccess, setHasDiscountAccess] = useState(false);

    const totalQty = cartItems.reduce((sum, item) => sum + item.quantity, 0);
    const total = cartItems.reduce((sum, item) => sum + item.price * item.quantity, 0);
    const unitPriceOf = (item: CartItemData) => {
        const discounted = item.discountedPrice;
        return hasDiscountAccess && discounted != null && discounted > 0 && discounted < item.price
            ? discounted
            : item.price;
    };
    const grandTotal = cartItems.reduce((sum, item) => sum + unitPriceOf(item) * item.quantity, 0);
    const discountTotal = total - grandTotal;
    const isPortrait = viewport.height > viewport.width;

    const cartExpandedWidth = isLeftSidebarCollapsed ? 380 : 340;
    const menuTileMin = isMobile ? 140 : isPortrait ? 170 : isCartCollapsed ? 185 : 210;

    const posStyle: PosStyle = {
        '--pos-cart-width': `${cartExpandedWidth}px`,
        '--pos-tile-min': `${menuTileMin}px`,
    };

    useEffect(() => {
        const onResize = () => setViewport({ width: window.innerWidth, height: window.innerHeight });
        window.addEventListener('resize', onResize);
        return () => window.removeEventListener('resize', onResize);
    }, []);

    useEffect(() => {
        if (!isPortrait || isMobile) return;
        setIsCartCollapsed(true);
    }, [isPortrait, isMobile]);

    useEffect(() => {
        if (!isMobile) setCartSheetOpen(false);
    }, [isMobile]);

    /* ── Cart actions ── */
    function addToCart(menu: CashierMenu) {
        const availability: MenuAvailability = getMenuAvailability(menu);
        if (!availability.available) return;

        setCartItems((prev) => {
            const existing = prev.find((item) => item.menuId === menu.id);
            if (existing) {
                if (availability.servings !== null && existing.quantity >= availability.servings) return prev;
                return prev.map((item) => (item.menuId === menu.id ? { ...item, quantity: item.quantity + 1 } : item));
            }
            return [
                ...prev,
                {
                    menuId: menu.id,
                    name: menu.name,
                    price: Number(menu.price),
                    discountedPrice: menu.discounted_price != null ? Number(menu.discounted_price) : null,
                    quantity: 1,
                },
            ];
        });
    }
    const increment = (menuId: number) =>
        setCartItems((prev) =>
            prev.map((item) => {
                if (item.menuId !== menuId) return item;
                const availability = availabilityFor(menuId);
                if (!availability.available) return item;
                if (availability.servings !== null && item.quantity >= availability.servings) return item;
                return { ...item, quantity: item.quantity + 1 };
            }),
        );
    const decrement = (menuId: number) =>
        setCartItems((prev) =>
            prev
                .map((item) => (item.menuId === menuId ? { ...item, quantity: item.quantity - 1 } : item))
                .filter((item) => item.quantity > 0),
        );

    /* ── Modal open/close ── */
    function openModal() {
        setCartSheetOpen(false);
        setPayMethod('cash');
        setShowPayModal(true);
    }
    function closeModal() {
        if (processing) return;
        setShowPayModal(false);
        setCustomerName('');
        setCustomerPhone('');
        setNameError(false);
    }

    /* ── Step 1: proceed from choose ── */
    function handleChooseProceed() {
        if (!customerName.trim()) {
            setNameError(true);
            return;
        }
        setNameError(false);
        submitOrder(payMethod);
    }

    /* ── Submit ── */
    function submitOrder(method: CashierPaymentMethod) {
        const orderTotal = grandTotal;
        setProcessing(true);
        router.post(
            route('kasir.order.create.store'),
            {
                items: cartItems.map((item) => ({ menu_id: item.menuId, quantity: item.quantity })),
                payment_method: method,
                customer_name: customerName.trim() || null,
                phone: customerPhone.trim() || null,
                has_discount_access: hasDiscountAccess,
            },
            {
                // Pertahankan state komponen agar popup sukses muncul (tanpa ini
                // komponen remount → setShowSuccess gagal → popup tak muncul)
                preserveState: true,
                preserveScroll: true,
                onSuccess: () => {
                    setProcessing(false);
                    setShowPayModal(false);
                    setSuccessTotal(orderTotal);
                    setShowSuccess(true);
                },
                onError: () => setProcessing(false),
            },
        );
    }

    function handleSuccessOk() {
        // Tetap di halaman Pesanan Baru: kosongkan keranjang agar kasir
        // langsung bisa membuat pesanan berikutnya. Kasir berpindah ke
        // Pesanan Aktif secara manual lewat sidebar bila perlu.
        setShowSuccess(false);
        setCartItems([]);
        setCustomerName('');
        setCustomerPhone('');
        setPayMethod('cash');
        setHasDiscountAccess(false);
    }

    const cartItemsList = (
        <div className="pos__cart-list">
            {cartItems.length === 0 ? (
                <p className="pos__cart-empty">Keranjang kosong</p>
            ) : (
                cartItems.map((item) => {
                    const availability = availabilityFor(item.menuId);
                    return (
                        <CartItem
                            key={item.menuId}
                            item={item}
                            hasDiscountAccess={hasDiscountAccess}
                            max={availability.available ? (availability.servings ?? undefined) : 0}
                            onIncrement={increment}
                            onDecrement={decrement}
                        />
                    );
                })
            )}
        </div>
    );

    const cartSummary = (
        <div className="pos__summary">
            {/* Toggle akses diskon */}
            <button
                type="button"
                onClick={() => setHasDiscountAccess((previous) => !previous)}
                className="pos__discount-toggle"
                aria-pressed={hasDiscountAccess}
            >
                <span className="pos__checkbox" data-checked={hasDiscountAccess ? 'true' : 'false'} aria-hidden="true">
                    {hasDiscountAccess && <span>✓</span>}
                </span>
                Punya akses diskon
            </button>

            <div className="pos__summary-row">
                <span>Subtotal</span>
                <strong>{formatRupiah(total)}</strong>
            </div>
            {hasDiscountAccess && discountTotal > 0 && (
                <div className="pos__summary-row" data-tone="discount">
                    <span>Diskon</span>
                    <strong>- {formatRupiah(discountTotal)}</strong>
                </div>
            )}
            <div className="pos__summary-row" data-tone="total">
                <span>Total</span>
                <span>{formatRupiah(grandTotal)}</span>
            </div>
            <button
                type="button"
                onClick={openModal}
                disabled={cartItems.length === 0}
                className="cashier-btn pos__pay-btn"
                data-spread="true"
                data-block="true"
            >
                <span>BAYAR</span>
                <span>{formatRupiah(grandTotal)}</span>
            </button>
        </div>
    );

    return (
        <>
            <Head title="Pesanan Baru | MinePOS" />
            <div
                className="pos"
                data-orientation={isPortrait ? 'portrait' : 'landscape'}
                data-mobile={isMobile ? 'true' : 'false'}
                style={posStyle}
            >
                {/* ══ PANEL TENGAH ══ */}
                <div className="pos__menu-panel">
                    {/* Search */}
                    <div className="pos__toolbar">
                        <div className="pos__search">
                            <span className="cashier-input-wrap__icon" aria-hidden="true">
                                <Search size={18} />
                            </span>
                            <input
                                type="text"
                                value={search}
                                onChange={(event) => setSearch(event.target.value)}
                                placeholder="Cari menu..."
                                aria-label="Cari menu"
                                className="cashier-input"
                            />
                            {search && (
                                <button
                                    type="button"
                                    onClick={() => setSearch('')}
                                    className="pos__clear"
                                    aria-label="Hapus pencarian"
                                >
                                    <X size={16} />
                                </button>
                            )}
                        </div>
                        <span className="pos__updated">Diperbarui {formatTime(lastUpdated)}</span>
                        <button
                            type="button"
                            onClick={refreshMenu}
                            aria-label="Muat ulang menu"
                            className="cashier-icon-btn pos__refresh"
                        >
                            <RefreshCw size={16} />
                        </button>
                    </div>

                    {/* Category chips */}
                    <div className="pos__chips">
                        {['Semua', ...categories.map((c) => c.name)].map((category) => {
                            const active = activeCategory === category;
                            return (
                                <button
                                    key={category}
                                    type="button"
                                    onClick={() => setActiveCategory(category)}
                                    className="pos__chip"
                                    aria-pressed={active}
                                >
                                    {category}
                                </button>
                            );
                        })}
                    </div>

                    {/* Menu grid */}
                    {filteredMenus.length === 0 ? (
                        <div className="pos__empty">Tidak ada menu ditemukan</div>
                    ) : (
                        <div className="pos__grid">
                            {filteredMenus.map((menu) => (
                                <MenuGridItem key={menu.id} menu={menu} onAdd={addToCart} />
                            ))}
                        </div>
                    )}
                </div>

                {/* ══ PANEL KANAN: Keranjang (desktop) ══ */}
                {!isMobile && (
                    <div className="pos__cart" data-collapsed={isCartCollapsed ? 'true' : 'false'}>
                        <div className="pos__cart-header">
                            {!isCartCollapsed && <h2 className="pos__cart-title">Keranjang Pesanan</h2>}
                            <div className="pos__cart-tools">
                                <span className="pos__cart-count">{totalQty}</span>
                                <button
                                    type="button"
                                    onClick={() => setIsCartCollapsed((previous) => !previous)}
                                    title={isCartCollapsed ? 'Expand keranjang' : 'Collapse keranjang'}
                                    aria-label={isCartCollapsed ? 'Expand keranjang' : 'Collapse keranjang'}
                                    aria-expanded={!isCartCollapsed}
                                    className="pos__cart-toggle"
                                >
                                    {isCartCollapsed ? <PanelRightOpen size={16} /> : <PanelRightClose size={16} />}
                                </button>
                            </div>
                        </div>
                        {!isCartCollapsed && (
                            <div className="pos__cart-body">
                                {cartItemsList}
                                {cartSummary}
                            </div>
                        )}
                    </div>
                )}
            </div>

            {isMobile && (
                <Drawer.Root
                    open={cartSheetOpen}
                    onOpenChange={(open) => {
                        setCartSheetOpen(open);
                        if (open) setCartSnapPoint(CART_SNAP_POINTS[0] ?? 0.5);
                    }}
                    snapPoints={CART_SNAP_POINTS}
                    snapPoint={cartSnapPoint}
                    onSnapPointChange={(point) => {
                        if (typeof point === 'number') setCartSnapPoint(point);
                    }}
                    swipeDirection="down"
                    modal
                >
                    <Drawer.Trigger
                        type="button"
                        title="Buka keranjang"
                        className="pos__mobile-trigger"
                        data-empty={cartItems.length === 0 ? 'true' : 'false'}
                    >
                        <ShoppingCart size={18} aria-hidden="true" />
                        <span>Keranjang ({totalQty})</span>
                        {totalQty > 0 && (
                            <>
                                <span className="pos__mobile-sep" aria-hidden="true" />
                                <span>{formatRupiah(grandTotal)}</span>
                            </>
                        )}
                    </Drawer.Trigger>
                    <Drawer.Portal>
                        <Drawer.Backdrop className="cashier-drawer-backdrop" />
                        <Drawer.Viewport className="cashier-sheet-viewport">
                            <Drawer.Popup className="cashier-sheet-popup pos__sheet">
                                <div className="pos__sheet-head">
                                    <div className="pos__sheet-grab" aria-hidden="true" />
                                    <div className="pos__sheet-title-row">
                                        <Drawer.Title className="pos__sheet-title">Keranjang Pesanan</Drawer.Title>
                                        <span className="pos__sheet-count">{totalQty}</span>
                                        <Drawer.Close
                                            type="button"
                                            aria-label="Tutup keranjang"
                                            className="pos__sheet-close"
                                        >
                                            <X size={18} />
                                        </Drawer.Close>
                                    </div>
                                </div>
                                <Drawer.Content className="cashier-sheet-content pos__sheet-content">
                                    <div className="pos__cart-body">
                                        {cartItemsList}
                                        {cartSummary}
                                    </div>
                                </Drawer.Content>
                            </Drawer.Popup>
                        </Drawer.Viewport>
                    </Drawer.Portal>
                </Drawer.Root>
            )}

            {/* ══ MODAL ══ */}
            {showPayModal && (
                <div
                    className="cashier-modal"
                    onClick={(event) => {
                        if (event.target === event.currentTarget) closeModal();
                    }}
                >
                    <div className="cashier-modal__dialog pay-modal">
                        {/* Header */}
                        <div className="pay-modal__header">
                            <button type="button" onClick={closeModal} aria-label="Tutup" className="pay-modal__close">
                                <X size={20} />
                            </button>
                            <div className="pay-modal__heading">
                                <span className="pay-modal__title">Metode Pembayaran</span>
                                <span className="pay-modal__subtitle">
                                    {cartItems.length} item · {formatRupiah(total)}
                                </span>
                            </div>
                        </div>

                        {/* Body */}
                        <div className="pay-modal__body">
                            {/* Nama Pelanggan */}
                            <div className="pay-modal__field">
                                <label className="pay-modal__label" htmlFor="pay-customer-name">
                                    Nama Pelanggan
                                </label>
                                <div className="cashier-input-wrap">
                                    <span className="cashier-input-wrap__icon" aria-hidden="true">
                                        <User size={18} />
                                    </span>
                                    <input
                                        id="pay-customer-name"
                                        type="text"
                                        value={customerName}
                                        onChange={(event) => {
                                            setCustomerName(event.target.value);
                                            if (nameError) setNameError(false);
                                        }}
                                        placeholder="Masukkan nama pelanggan..."
                                        aria-invalid={nameError ? 'true' : undefined}
                                        aria-describedby={nameError ? 'pay-customer-name-error' : undefined}
                                        className="cashier-input"
                                    />
                                </div>
                                {nameError && (
                                    <p className="cashier-error" id="pay-customer-name-error">
                                        Nama pelanggan wajib diisi
                                    </p>
                                )}
                            </div>

                            {/* No. HP Pelanggan */}
                            <div className="pay-modal__field">
                                <label className="pay-modal__label" htmlFor="pay-customer-phone">
                                    No. HP Pelanggan (opsional)
                                </label>
                                <input
                                    id="pay-customer-phone"
                                    type="tel"
                                    inputMode="numeric"
                                    value={customerPhone}
                                    onChange={(event) => setCustomerPhone(event.target.value.replace(/[^0-9]/g, ''))}
                                    placeholder="Mis. 081234567890"
                                    maxLength={20}
                                    className="cashier-input"
                                />
                            </div>

                            {/* Metode Pembayaran */}
                            <p className="pay-modal__section-label">Metode Pembayaran</p>

                            <div className="pay-modal__options">
                                {/* Cash */}
                                <button
                                    type="button"
                                    onClick={() => setPayMethod('cash')}
                                    className="pay-option"
                                    data-selected={payMethod === 'cash' ? 'true' : 'false'}
                                    aria-pressed={payMethod === 'cash'}
                                >
                                    <span className="pay-option__icon" aria-hidden="true">
                                        <Banknote size={22} />
                                    </span>
                                    <span className="pay-option__text">
                                        <span className="pay-option__title">Bayar ke Kasir (Cash)</span>
                                        <span className="pay-option__desc">
                                            Bayar langsung di kasir setelah pesanan dikonfirmasi
                                        </span>
                                    </span>
                                    <span className="pay-option__radio" aria-hidden="true">
                                        {payMethod === 'cash' && <span className="pay-option__radio-dot" />}
                                    </span>
                                </button>

                                {/* QRIS */}
                                <button
                                    type="button"
                                    onClick={() => setPayMethod('qris')}
                                    className="pay-option"
                                    data-selected={payMethod === 'qris' ? 'true' : 'false'}
                                    aria-pressed={payMethod === 'qris'}
                                >
                                    <span className="pay-option__icon" aria-hidden="true">
                                        <QrCode size={22} />
                                    </span>
                                    <span className="pay-option__text">
                                        <span className="pay-option__title">QRIS</span>
                                        <span className="pay-option__desc">Scan QR code &amp; konfirmasi kasir</span>
                                    </span>
                                    <span className="pay-option__radio" aria-hidden="true">
                                        {payMethod === 'qris' && <span className="pay-option__radio-dot" />}
                                    </span>
                                </button>

                                {/* Bayar Nanti */}
                                <button
                                    type="button"
                                    onClick={() => setPayMethod('pay_later')}
                                    className="pay-option"
                                    data-selected={payMethod === 'pay_later' ? 'true' : 'false'}
                                    aria-pressed={payMethod === 'pay_later'}
                                >
                                    <span className="pay-option__icon" aria-hidden="true">
                                        <Clock size={22} />
                                    </span>
                                    <span className="pay-option__text">
                                        <span className="pay-option__title">Bayar Nanti</span>
                                        <span className="pay-option__desc">Simpan pesanan, pelanggan bayar nanti</span>
                                    </span>
                                    <span className="pay-option__radio" aria-hidden="true">
                                        {payMethod === 'pay_later' && <span className="pay-option__radio-dot" />}
                                    </span>
                                </button>
                            </div>
                        </div>

                        {/* CTA */}
                        <div className="pay-modal__cta">
                            <button
                                type="button"
                                onClick={handleChooseProceed}
                                disabled={processing}
                                className="cashier-btn pay-modal__submit"
                                data-block="true"
                            >
                                {processing ? 'Memproses...' : 'Konfirmasi Pembayaran'}
                            </button>
                        </div>
                    </div>
                </div>
            )}

            {/* ══ SUCCESS POPUP ══ */}
            {showSuccess && (
                <div className="cashier-modal">
                    <div className="success-popup__dialog">
                        <div className="success-popup__icon">
                            <CircleCheck size={40} strokeWidth={2} aria-hidden="true" />
                        </div>

                        <span className="success-popup__title">Pesanan Diterima!</span>

                        <span className="success-popup__text">
                            Pesanan berhasil dibuat dan siap diproses. Anda bisa langsung membuat pesanan berikutnya.
                        </span>

                        <div className="success-popup__total">
                            <span className="success-popup__total-label">Total Pembayaran</span>
                            <span className="success-popup__total-value">{formatRupiah(successTotal)}</span>
                        </div>

                        <button type="button" onClick={handleSuccessOk} className="cashier-btn success-popup__ok">
                            OK
                        </button>
                    </div>
                </div>
            )}
        </>
    );
}
