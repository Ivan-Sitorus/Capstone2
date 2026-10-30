import { Link } from '@inertiajs/react';
import { Home, ShoppingCart, Clock, Info } from 'lucide-react';
import useCart from '@/features/customer/hooks/useCart';

function getHistoryHref() {
    try {
        const saved = sessionStorage.getItem('minepos_customer');
        if (saved) {
            const data = JSON.parse(saved);
            if (data?.phone) return route('customer.history', { phone: data.phone });
        }
    } catch (_) {
        /* sessionStorage tidak tersedia: jatuh ke riwayat tanpa filter */
    }
    return route('customer.history');
}

export default function BottomNav({ activeTab }) {
    const { count } = useCart();

    const TABS = [
        { key: 'menu', label: 'Menu', Icon: Home, href: route('customer.menu') },
        { key: 'cart', label: 'Keranjang', Icon: ShoppingCart, href: route('customer.cart') },
        { key: 'riwayat', label: 'Riwayat', Icon: Clock, href: getHistoryHref() },
        { key: 'lainnya', label: 'Lainnya', Icon: Info, href: route('customer.about') },
    ];

    return (
        <nav className="bottom-nav" aria-label="Navigasi pelanggan">
            <ul className="bottom-nav__list">
                {TABS.map(({ key, label, Icon, href }) => {
                    const active = activeTab === key;
                    const showBadge = key === 'cart' && count > 0;

                    return (
                        <li className="bottom-nav__item" key={key}>
                            <Link
                                href={href}
                                className="bottom-nav__link"
                                aria-current={active ? 'page' : undefined}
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
                                        <span className="bottom-nav__badge" aria-hidden="true">
                                            {count > 9 ? '9+' : count}
                                        </span>
                                    )}
                                </span>
                                <span className="bottom-nav__label">
                                    {label}
                                    {showBadge && (
                                        <span className="visually-hidden">, {count} item</span>
                                    )}
                                </span>
                            </Link>
                        </li>
                    );
                })}
            </ul>
        </nav>
    );
}
