import { Package, PackageX } from 'lucide-react';
import { formatRupiah } from '@/helpers';
import { getMenuAvailability } from '@/lib/menuAvailability';
import type { CashierMenu, MenuAvailability } from '@/features/cashier/types';

export interface MenuGridItemProps {
    menu: CashierMenu;
    onAdd: (menu: CashierMenu) => void;
}

export default function MenuGridItem({ menu, onAdd }: MenuGridItemProps) {
    const availability: MenuAvailability = getMenuAvailability(menu);
    const soldOut = !availability.available;

    return (
        <button
            type="button"
            className="menu-tile"
            onClick={() => {
                if (!soldOut) onAdd(menu);
            }}
            disabled={soldOut}
        >
            <span className="menu-tile__category">{menu.category?.name}</span>
            <span className="menu-tile__name">{menu.name}</span>
            <span className="menu-tile__price">{formatRupiah(menu.price)}</span>
            {availability.label && (
                <span className="menu-tile__stock" data-tone={soldOut ? 'danger' : undefined}>
                    {soldOut ? (
                        <PackageX size={12} strokeWidth={2.25} aria-hidden="true" />
                    ) : (
                        <Package size={12} strokeWidth={2.25} aria-hidden="true" />
                    )}
                    {availability.label}
                </span>
            )}
        </button>
    );
}
