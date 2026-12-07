import { Link } from '@inertiajs/react';
import { Home, ShoppingCart, Clock, Info } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import NavCountBadge from '@/Components/Common/NavCountBadge';
import useCart from '@/features/customer/hooks/useCart';
import { useIsMobile } from '@/Hooks/useMediaQuery';

interface BottomNavTab {
    key: string;
    label: string;
    Icon: LucideIcon;
    href: string;
}

export interface BottomNavProps {
    activeTab?: string;
}

export default function BottomNav({ activeTab }: BottomNavProps) {
    const { count } = useCart();
    const isMobile = useIsMobile();

    const tabs: BottomNavTab[] = [
        { key: 'menu', label: 'Menu', Icon: Home, href: route('customer.menu') },
        { key: 'cart', label: 'Keranjang', Icon: ShoppingCart, href: route('customer.cart') },
        { key: 'riwayat', label: 'Riwayat', Icon: Clock, href: route('customer.history') },
        { key: 'tentang', label: 'Tentang', Icon: Info, href: route('customer.about') },
    ].filter((tab) => isMobile || tab.key !== 'cart');

    return (
        <nav className="bottom-nav" aria-label="Navigasi pelanggan">
            <ul className="bottom-nav__list">
                {tabs.map(({ key, label, Icon, href }) => {
                    const active = activeTab === key;
                    const showBadge = key === 'cart' && count > 0;

                    return (
                        <li className="bottom-nav__item" key={key}>
                            <Link
                                href={href}
                                className="bottom-nav__link"
                                aria-current={active ? 'page' : undefined}
                                aria-label={showBadge ? `${label}, ${count} item` : undefined}
                            >
                                {/* Label precedes the icon in DOM so the visible text
                                    reads "Keranjang 2"; `order` keeps the icon first
                                    visually without changing layout. The whitespace
                                    keeps the badge's count a separate visible-text
                                    token for the aria-label match. */}
                                <span className="type-nav-label bottom-nav__label">{label}</span>{' '}
                                <span className="bottom-nav__icon-wrap" style={{ order: -1 }}>
                                    <span className="bottom-nav__icon">
                                        <Icon size={18} aria-hidden="true" strokeWidth={active ? 2.2 : 1.75} />
                                    </span>
                                    {showBadge && <NavCountBadge count={count} className="bottom-nav__badge" />}
                                </span>
                            </Link>
                        </li>
                    );
                })}
            </ul>
        </nav>
    );
}
