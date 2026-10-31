import { Coffee, Minus, Plus, Trash2 } from 'lucide-react';
import {
    effectiveUnitPrice,
    maxQuantityForItem,
    quantityIssue,
} from '@/features/customer/lib/cartRules';
import { Card, CardTitle, IconButton, MoneyText } from '@/Components/ui/ds';

export default function CartItemRow({
    item,
    discountAccess,
    maxItemQuantity,
    loading,
    onIncrement,
    onDecrement,
    onRemove,
}) {
    const unitPrice = effectiveUnitPrice(item, discountAccess);
    const issue = quantityIssue(item, item.quantity, maxItemQuantity);
    const max = maxQuantityForItem(item, maxItemQuantity);
    const limitReached = item.quantity >= max;
    const hintId = `cart-item-hint-${item.menuId}`;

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
                <p className="cart-item__meta">
                    <MoneyText value={unitPrice} /> × {item.quantity}
                </p>
                <p className="type-price cart-item__subtotal">
                    <MoneyText value={unitPrice * item.quantity} />
                </p>
                {issue && (
                    <p
                        id={hintId}
                        className="cart-item__hint"
                        data-tone={issue.tone}
                        role="status"
                        aria-live="polite"
                    >
                        {issue.message}
                    </p>
                )}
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
                        aria-label={`Kurangi ${item.name}`}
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

                <IconButton
                    label={`Hapus ${item.name}`}
                    variant="ghost"
                    size="sm"
                    onClick={() => onRemove(item)}
                    disabled={loading}
                >
                    <Trash2 size={16} strokeWidth={1.8} aria-hidden="true" />
                </IconButton>
            </div>
        </Card>
    );
}
