/**
 * Ringkasan pesanan bersama untuk panel keranjang mobile dan aside desktop.
 *
 * Subtotal dan label "Ringkasan Pesanan" hanya muncul saat ada diskon; tanpa
 * diskon cukup baris Total supaya kartu tidak mengulang angka yang sama.
 * Keranjang kosong memakai prop yang sama dengan subtotal/total 0.
 */
import { Card, MoneyText, SectionLabel } from '@/Components/ui/ds';
import type { CartPanelVariant } from '@/features/customer/types';

export interface CartSummaryProps {
    subtotal?: number;
    discountTotal?: number;
    variant?: CartPanelVariant;
    className?: string;
}

export default function CartSummary({
    subtotal = 0,
    discountTotal = 0,
    variant = 'page',
    className,
}: CartSummaryProps) {
    const hasDiscount = discountTotal > 0;
    const total = Math.max(0, subtotal - discountTotal);

    return (
        <Card
            as="section"
            className={['summary', 'cart-panel__summary', className].filter(Boolean).join(' ')}
            padding="none"
        >
            {hasDiscount && (
                <>
                    <SectionLabel as={variant === 'aside' ? 'h3' : 'h2'} className="summary__title">
                        Ringkasan Pesanan
                    </SectionLabel>

                    <div className="summary__rows">
                        <div className="type-body summary__row">
                            <span>Subtotal</span>
                            <span>
                                <MoneyText value={subtotal} />
                            </span>
                        </div>
                        <div className="type-body summary__row summary__row--discount">
                            <span>Diskon</span>
                            <span>
                                − <MoneyText value={discountTotal} />
                            </span>
                        </div>
                    </div>
                </>
            )}

            <div className="type-price type-price--strong summary__total">
                <span>Total</span>
                <MoneyText className="type-price--strong" value={total} />
            </div>
        </Card>
    );
}
