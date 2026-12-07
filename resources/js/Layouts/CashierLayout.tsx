import type { CSSProperties, ReactElement, ReactNode } from 'react';
import { useState, useEffect, createContext, useContext, useMemo } from 'react';
import { Link, usePage, router } from '@inertiajs/react';
import type { LucideIcon } from 'lucide-react';
import {
    LayoutDashboard,
    ShoppingCart,
    ClipboardList,
    History,
    HandCoins,
    User,
    Info,
    LogOut,
    CheckCircle,
    XCircle,
    PanelLeftClose,
    PanelLeftOpen,
    Menu as MenuIcon,
    X as CloseIcon,
} from 'lucide-react';
import { Drawer } from '@base-ui/react/drawer';
import CafeLogo from '@/Components/Common/CafeLogo';
import NavCountBadge from '@/Components/Common/NavCountBadge';
import { useIsMobile } from '@/Hooks/useMediaQuery';
import '../../css/cashier.css';
import '../../css/cashier-mobile.css';

interface NavItem {
    label: string;
    href: string;
    icon: LucideIcon;
}

interface ToastState {
    type: 'success' | 'error';
    message: string;
}

interface CashierSidebarContextValue {
    collapsed: boolean;
    width: number;
}

interface CashierShellStyle extends CSSProperties {
    '--cashier-sidebar-width': string;
}

const navItems: NavItem[] = [
    { label: 'Dashboard', href: route('kasir.dashboard'), icon: LayoutDashboard },
    { label: 'Pesanan Baru', href: route('kasir.order.create'), icon: ShoppingCart },
    { label: 'Pesanan Aktif', href: route('kasir.active-orders'), icon: ClipboardList },
    { label: 'Riwayat Pesanan', href: route('kasir.order-history'), icon: History },
    { label: 'Piutang', href: route('kasir.receivables.index'), icon: HandCoins },
    { label: 'Profil', href: route('kasir.profile'), icon: User },
    { label: 'Tentang', href: route('kasir.about'), icon: Info },
];

const CashierSidebarContext = createContext<CashierSidebarContextValue | null>(null);

export function useCashierSidebar(): CashierSidebarContextValue {
    return useContext(CashierSidebarContext) ?? { collapsed: false, width: 260 };
}

export interface SidebarContentProps {
    collapsed: boolean;
    showCollapseControl: boolean;
    onToggleCollapse?: () => void;
    pendingOrderCount: number;
    onNavigate?: () => void;
    headerAction?: ReactNode;
}

/**
 * Isi sidebar (brand, nav, logout): dipakai ulang oleh <aside> desktop dan
 * drawer off-canvas mobile agar daftar menu tidak pernah terduplikasi.
 */
function SidebarContent({
    collapsed,
    showCollapseControl,
    onToggleCollapse,
    pendingOrderCount,
    onNavigate,
    headerAction,
}: SidebarContentProps) {
    const { cafe } = usePage().props;
    const brandName = cafe?.name || 'MinePOS';

    const collapseButton = (isCollapsed: boolean): ReactElement => (
        <button
            type="button"
            className="cashier-sidebar__collapse"
            onClick={onToggleCollapse}
            title={isCollapsed ? 'Expand sidebar' : 'Collapse sidebar'}
            aria-label={isCollapsed ? 'Expand sidebar' : 'Collapse sidebar'}
        >
            {isCollapsed ? <PanelLeftOpen size={18} /> : <PanelLeftClose size={16} />}
        </button>
    );

    return (
        <>
            {/* Brand / Logo */}
            <div className="cashier-brand">
                {collapsed ? (
                    showCollapseControl && collapseButton(true)
                ) : (
                    <>
                        <CafeLogo src={cafe?.logo_url} alt={brandName} size={40} className="cashier-brand__logo" />
                        <span className="cashier-brand__name">{brandName}</span>
                        {headerAction ? (
                            <span className="cashier-brand__action">{headerAction}</span>
                        ) : (
                            showCollapseControl && collapseButton(false)
                        )}
                    </>
                )}
            </div>

            {/* Nav */}
            <nav className="cashier-nav">
                {navItems.map(({ label, href, icon: Icon }) => {
                    const active =
                        new URL(href, window.location.origin).pathname.replace(/\/+$/, '') ===
                        window.location.pathname.replace(/\/+$/, '');
                    const showBadge = label === 'Pesanan Aktif' && pendingOrderCount > 0;
                    const badgeLabel = `${pendingOrderCount} pesanan tertunda`;
                    return (
                        <Link
                            key={href}
                            href={href}
                            prefetch
                            cacheFor="1m"
                            onClick={onNavigate}
                            className="cashier-nav__link"
                            data-active={active ? 'true' : 'false'}
                            aria-label={showBadge ? `${label}, ${badgeLabel}` : label}
                        >
                            <span className="cashier-nav__icon">
                                <Icon size={20} />
                                {collapsed && showBadge && (
                                    <NavCountBadge count={pendingOrderCount} className="cashier-nav__badge" />
                                )}
                            </span>
                            {!collapsed && <span className="cashier-nav__label">{label}</span>}
                            {showBadge && !collapsed && <NavCountBadge count={pendingOrderCount} />}
                        </Link>
                    );
                })}
            </nav>

            {/* Logout */}
            <div className="cashier-sidebar__footer">
                <button
                    type="button"
                    onClick={() => {
                        if (onNavigate) onNavigate();
                        router.post(route('logout'));
                    }}
                    className="cashier-logout"
                >
                    <LogOut size={20} />
                    {!collapsed && <span>Keluar</span>}
                </button>
            </div>
        </>
    );
}

export interface CashierLayoutProps {
    children?: ReactNode;
    fullscreen?: boolean;
}

export default function CashierLayout({ children, fullscreen = false }: CashierLayoutProps) {
    const { flash, pendingOrderCount = 0 } = usePage().props;
    const [toast, setToast] = useState<ToastState | null>(null);
    const isMobile = useIsMobile();
    const [drawerOpen, setDrawerOpen] = useState(false);
    const [isSidebarCollapsed, setIsSidebarCollapsed] = useState(() => {
        if (typeof window === 'undefined') return false;
        return window.localStorage.getItem('cashier-sidebar-collapsed') === 'true';
    });
    const sidebarWidth = isSidebarCollapsed ? 84 : 260;
    const sidebarContextValue = useMemo(
        () => ({ collapsed: isSidebarCollapsed, width: sidebarWidth }),
        [isSidebarCollapsed, sidebarWidth],
    );

    useEffect(() => {
        if (flash?.success) {
            setToast({ type: 'success', message: flash.success });
            const timer = setTimeout(() => setToast(null), 3000);
            return () => clearTimeout(timer);
        }
        if (flash?.error) {
            setToast({ type: 'error', message: flash.error });
            const timer = setTimeout(() => setToast(null), 3000);
            return () => clearTimeout(timer);
        }
        return undefined;
    }, [flash]);

    useEffect(() => {
        if (typeof window === 'undefined') return;
        window.localStorage.setItem('cashier-sidebar-collapsed', String(isSidebarCollapsed));
    }, [isSidebarCollapsed]);

    // Drawer hanya untuk layar ponsel: tutup otomatis saat kembali ke desktop.
    useEffect(() => {
        if (!isMobile) setDrawerOpen(false);
    }, [isMobile]);

    useEffect(() => {
        if (!isMobile || !drawerOpen) return undefined;
        const handleKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') setDrawerOpen(false);
        };
        document.addEventListener('keydown', handleKeyDown, true);
        return () => document.removeEventListener('keydown', handleKeyDown, true);
    }, [isMobile, drawerOpen]);

    const shellStyle: CashierShellStyle = { '--cashier-sidebar-width': `${sidebarWidth}px` };

    return (
        <CashierSidebarContext.Provider value={sidebarContextValue}>
            <div className="cashier-shell" style={shellStyle}>
                {/* ── SIDEBAR (desktop) ── */}
                {!isMobile && (
                    <aside className="cashier-sidebar" data-collapsed={isSidebarCollapsed ? 'true' : 'false'}>
                        <SidebarContent
                            collapsed={isSidebarCollapsed}
                            showCollapseControl
                            onToggleCollapse={() => setIsSidebarCollapsed((prev) => !prev)}
                            pendingOrderCount={pendingOrderCount}
                        />
                    </aside>
                )}

                {/* ── SIDEBAR (mobile): tombol hamburger + drawer off-canvas ── */}
                {isMobile && (
                    <Drawer.Root
                        open={drawerOpen}
                        onOpenChange={(open) => setDrawerOpen(open)}
                        swipeDirection="left"
                        modal
                    >
                        <Drawer.Trigger
                            type="button"
                            aria-label="Buka menu navigasi"
                            title="Buka menu navigasi"
                            className="cashier-hamburger"
                        >
                            <MenuIcon size={20} />
                        </Drawer.Trigger>
                        <Drawer.Portal>
                            <Drawer.Backdrop className="cashier-drawer-backdrop" />
                            <Drawer.Viewport className="cashier-drawer-nav-viewport">
                                <Drawer.Popup className="cashier-drawer-nav-popup" aria-modal="true">
                                    <Drawer.Title className="cashier-sr-only">Navigasi Kasir</Drawer.Title>
                                    <Drawer.Content className="cashier-drawer-nav-content">
                                        <SidebarContent
                                            collapsed={false}
                                            showCollapseControl={false}
                                            pendingOrderCount={pendingOrderCount}
                                            onNavigate={() => setDrawerOpen(false)}
                                            headerAction={
                                                <Drawer.Close
                                                    type="button"
                                                    aria-label="Tutup menu"
                                                    className="cashier-drawer-close"
                                                >
                                                    <CloseIcon size={18} />
                                                </Drawer.Close>
                                            }
                                        />
                                    </Drawer.Content>
                                </Drawer.Popup>
                            </Drawer.Viewport>
                        </Drawer.Portal>
                    </Drawer.Root>
                )}

                {/* ── MAIN CONTENT ── */}
                {fullscreen ? (
                    <main className={`cashier-main${isMobile ? ' cashier-main--mobile' : ''}`}>{children}</main>
                ) : (
                    <main className={`cashier-main--plain${isMobile ? ' cashier-main--plain-mobile' : ''}`}>
                        <div className="cashier-panel">{children}</div>
                    </main>
                )}

                {/* ── TOAST ── */}
                {toast && (
                    <div
                        className="cashier-toast"
                        data-tone={toast.type === 'success' ? 'success' : 'error'}
                        role="status"
                    >
                        {toast.type === 'success' ? (
                            <CheckCircle size={18} style={{ flexShrink: 0 }} aria-hidden="true" />
                        ) : (
                            <XCircle size={18} style={{ flexShrink: 0 }} aria-hidden="true" />
                        )}
                        {toast.message}
                    </div>
                )}
            </div>
        </CashierSidebarContext.Provider>
    );
}
