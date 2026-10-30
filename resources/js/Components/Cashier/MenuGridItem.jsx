import { Package, PackageX } from 'lucide-react';
import { formatRupiah } from '@/helpers';
import { getMenuAvailability } from '@/lib/menuAvailability';

export default function MenuGridItem({ menu, onAdd }) {
    const availability = getMenuAvailability(menu);
    const soldOut = !availability.available;

    return (
        <button
            type="button"
            className="menu-tile"
            data-sold-out={soldOut ? 'true' : undefined}
            onClick={() => {
                if (!soldOut) onAdd(menu);
            }}
            disabled={soldOut}
        >
            <span className="menu-tile__category">{menu.category?.name}</span>
            <span className="menu-tile__name">{menu.name}</span>
            <span className="menu-tile__price">{formatRupiah(menu.price)}</span>
            {availability.label && (
                <span className="menu-tile__stock" data-tone={soldOut ? 'danger' : 'warning'}>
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
