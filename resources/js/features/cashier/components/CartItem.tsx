import { formatRupiah } from '@/helpers';
import type { CartItemData } from '@/features/cashier/types';

export interface CartItemProps {
    item: CartItemData;
    hasDiscountAccess?: boolean;
    /** Batas jumlah dari stok menu; `undefined`/`null` berarti tanpa batas. */
    max?: number | null;
    onIncrement: (menuId: number) => void;
    onDecrement: (menuId: number) => void;
}

export default function CartItem({ item, hasDiscountAccess = false, max, onIncrement, onDecrement }: CartItemProps) {
    const canIncrement = max == null || item.quantity < max;
    const discounted = item.discountedPrice;
    const effectivePrice =
        hasDiscountAccess && discounted != null && discounted > 0 && discounted < item.price ? discounted : item.price;

    return (
        <div className="cart-item">
            {/* Name + unit price */}
            <div className="cart-item__info">
                <div className="cart-item__name">{item.name}</div>
                <div className="cart-item__price">{formatRupiah(effectivePrice)}</div>
            </div>

            {/* [-] qty [+] */}
            <div className="cart-item__controls">
                <button
                    type="button"
                    className="cart-item__qty-btn"
                    data-action="decrement"
                    onClick={() => onDecrement(item.menuId)}
                    aria-label={`Kurangi ${item.name}`}
                >
                    −
                </button>

                <span className="cart-item__qty">{item.quantity}</span>

                <button
                    type="button"
                    className="cart-item__qty-btn"
                    data-action="increment"
                    onClick={() => onIncrement(item.menuId)}
                    disabled={!canIncrement}
                    aria-label={`Tambah ${item.name}`}
                >
                    +
                </button>

                {/* Item total */}
                <span className="cart-item__total">{formatRupiah(effectivePrice * item.quantity)}</span>
            </div>
        </div>
    );
}
