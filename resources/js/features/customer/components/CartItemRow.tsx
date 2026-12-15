import { Coffee, Minus, Plus } from 'lucide-react';
import { effectiveUnitPrice, maxQuantityForItem, quantityIssue } from '@/features/customer/lib/cartRules';
import { Card, CardTitle, MoneyText } from '@/Components/ui/ds';
import type { CartItem } from '@/features/customer/types';

export interface CartItemRowProps {
    item: CartItem;
    discountAccess: boolean;
    maxItemQuantity: number;
    loading: boolean;
    onIncrement: (item: CartItem) => void;
    onDecrement: (item: CartItem) => void;
}

export default function CartItemRow({
    item,
    discountAccess,
    maxItemQuantity,
    loading,
    onIncrement,
    onDecrement,
}: CartItemRowProps) {
    const unitPrice = effectiveUnitPrice(item, discountAccess);
    const hasUnitDiscount = unitPrice < item.price;
    const issue = quantityIssue(item, item.quantity, maxItemQuantity);
    const max = maxQuantityForItem(item, maxItemQuantity);
    const limitReached = item.quantity >= max;
    const hintId = `cart-item-hint-${item.menuId}`;
    const decrementLabel = item.quantity <= 1 ? `Hapus ${item.name}` : `Kurangi ${item.name}`;

    return (
        <Card as="article" className="cart-item" padding="none">
            <div className="cart-item__thumb">
                {item.image ? (
                    <img src={item.image} alt="" />
                ) : (
                    <Coffee size={24} strokeWidth={1.5} aria-hidden="true" />
                )}
            </div>

            <div className="cart-item__info">
                <CardTitle as="h3" size="sm" className="cart-item__name">
                    {item.name}
                </CardTitle>
                <div className="cart-item__pricing">
                    {hasUnitDiscount && (
                        <p className="cart-item__original">
                            <MoneyText value={item.price} />
                        </p>
                    )}
                    {item.quantity > 1 && (
                        <p className="cart-item__meta">
                            <MoneyText value={unitPrice} /> × {item.quantity}
                        </p>
                    )}
                    <p className="type-price type-price--strong cart-item__subtotal">
                        <MoneyText className="type-price--strong" value={unitPrice * item.quantity} />
                    </p>
                </div>
            </div>

            <div className="cart-item__actions">
                <div
                    className="ds-stepper cart-qty"
                    data-size="sm"
                    role="group"
                    aria-label={`Jumlah ${item.name}: ${item.quantity}`}
                >
                    <button
                        type="button"
                        className="ds-stepper__btn cart-qty__btn"
                        data-action="decrement"
                        onClick={() => onDecrement(item)}
                        aria-disabled={loading || undefined}
                        aria-label={decrementLabel}
                    >
                        <Minus size={14} aria-hidden="true" />
                    </button>
                    <span className="ds-stepper__value" aria-live="polite">
                        {item.quantity}
                    </span>
                    <button
                        type="button"
                        className="ds-stepper__btn cart-qty__btn"
                        data-action="increment"
                        onClick={() => onIncrement(item)}
                        aria-disabled={loading || limitReached || undefined}
                        aria-describedby={issue ? hintId : undefined}
                        aria-label={`Tambah ${item.name}`}
                    >
                        <Plus size={14} aria-hidden="true" />
                    </button>
                </div>

                {issue && (
                    <p id={hintId} className="cart-item__hint" data-tone={issue.tone} role="status" aria-live="polite">
                        {issue.message}
                    </p>
                )}
            </div>
        </Card>
    );
}
