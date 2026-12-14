import { Link } from '@inertiajs/react';
import { customerNavTabs } from './customerNav';

export interface TopNavProps {
    activeTab?: string;
}

/**
 * Navigasi pelanggan tablet/desktop: baris link horizontal di header atas.
 * Keranjang sengaja tidak menjadi tab karena sudah tampil sebagai aside di
 * halaman menu dan rute keranjang dialihkan ke menu pada layar >= 768px.
 */
export default function TopNav({ activeTab }: TopNavProps) {
    const tabs = customerNavTabs({ includeCart: false });

    return (
        <div className="customer-topbar">
            <nav className="top-nav" aria-label="Navigasi pelanggan">
                <ul className="top-nav__list">
                    {tabs.map(({ key, label, Icon, routeName }) => {
                        const active = activeTab === key;

                        return (
                            <li className="top-nav__item" key={key}>
                                <Link
                                    href={route(routeName)}
                                    className="top-nav__link"
                                    aria-current={active ? 'page' : undefined}
                                >
                                    <Icon size={16} aria-hidden="true" strokeWidth={active ? 2.2 : 1.75} />
                                    <span className="top-nav__label">{label}</span>
                                </Link>
                            </li>
                        );
                    })}
                </ul>
            </nav>
        </div>
    );
}
