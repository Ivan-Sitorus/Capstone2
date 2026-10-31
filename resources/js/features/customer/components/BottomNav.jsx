import { Link } from '@inertiajs/react';
import { Home, ShoppingCart, Clock, Info } from 'lucide-react';
import NavCountBadge from '@/Components/Common/NavCountBadge';
import useCart from '@/features/customer/hooks/useCart';
import { useIsMobile } from '@/Hooks/useMediaQuery';

export default function BottomNav({ activeTab }) {
    const { count } = useCart();
    const isMobile = useIsMobile();

    const tabs = [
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
                                <span className="bottom-nav__icon-wrap">
                                    <span className="bottom-nav__icon">
                                        <Icon
                                            size={18}
                                            aria-hidden="true"
                                            strokeWidth={active ? 2.2 : 1.75}
                                        />
                                    </span>
                                    {showBadge && (
                                        <NavCountBadge count={count} className="bottom-nav__badge" />
                                    )}
                                </span>
                                <span className="type-nav-label bottom-nav__label">{label}</span>
                            </Link>
                        </li>
                    );
                })}
            </ul>
        </nav>
    );
}
