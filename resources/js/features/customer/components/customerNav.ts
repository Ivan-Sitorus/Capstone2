/**
 * Single source of truth for the customer navigation tabs.
 *
 * The mobile bottom navigation includes the Keranjang tab, while the
 * tablet/desktop top navigation omits it because the cart is already visible
 * as the aside on the menu page. Both navigations derive their items from this
 * list so labels, icons, route names, and order never drift apart.
 */
import { Clock, Home, Info, ShoppingCart } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';

export type CustomerNavTabKey = 'menu' | 'cart' | 'riwayat' | 'tentang';

export type CustomerNavRouteName = 'customer.menu' | 'customer.cart' | 'customer.history' | 'customer.about';

export interface CustomerNavTab {
    key: CustomerNavTabKey;
    label: string;
    Icon: LucideIcon;
    routeName: CustomerNavRouteName;
}

export const CUSTOMER_NAV_TABS: readonly CustomerNavTab[] = [
    { key: 'menu', label: 'Menu', Icon: Home, routeName: 'customer.menu' },
    { key: 'cart', label: 'Keranjang', Icon: ShoppingCart, routeName: 'customer.cart' },
    { key: 'riwayat', label: 'Riwayat', Icon: Clock, routeName: 'customer.history' },
    { key: 'tentang', label: 'Tentang', Icon: Info, routeName: 'customer.about' },
];

export function customerNavTabs({ includeCart }: { includeCart: boolean }): CustomerNavTab[] {
    return CUSTOMER_NAV_TABS.filter((tab) => includeCart || tab.key !== 'cart');
}
