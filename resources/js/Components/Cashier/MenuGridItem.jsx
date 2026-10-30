import { formatRupiah } from '@/helpers';

export default function MenuGridItem({ menu, onAdd }) {
    return (
        <button
            type="button"
            className="menu-tile"
            onClick={() => onAdd(menu)}
        >
            <span className="menu-tile__category">{menu.category?.name}</span>
            <span className="menu-tile__name">{menu.name}</span>
            <span className="menu-tile__price">{formatRupiah(menu.price)}</span>
        </button>
    );
}
