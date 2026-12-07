/**
 * Keadaan keranjang kosong bersama untuk halaman mobile dan aside desktop.
 *
 * Struktur mengikuti kartu ringkasan, bukan empty-state bergambar kopi:
 * heading (aside saja, halaman punya PageHeader), ikon troli yang sama dengan
 * navigasi, Total Rp0, dan CTA pembayaran nonaktif.
 */
import { ShoppingCart } from 'lucide-react';
import { Button, CardTitle } from '@/Components/ui/ds';
import { formatRupiah } from '@/helpers';
import CartSummary from '@/features/customer/components/CartSummary';
import type { CartPanelVariant } from '@/features/customer/types';

export interface CartEmptyProps {
    variant?: CartPanelVariant;
    className?: string;
}

export default function CartEmpty({ variant = 'page', className }: CartEmptyProps) {
    return (
        <div className={['cart-panel', className].filter(Boolean).join(' ')} data-variant={variant}>
            {variant === 'aside' && (
                <header className="cart-panel__head">
                    <CardTitle as="h2" className="cart-panel__title">
                        Keranjang
                    </CardTitle>
                </header>
            )}

            <div className="cart-empty">
                <span className="cart-empty__icon" aria-hidden="true">
                    <ShoppingCart size={30} strokeWidth={1.5} />
                </span>
                <span className="visually-hidden">Keranjang kosong</span>
            </div>

            <CartSummary variant={variant} subtotal={0} discountTotal={0} />

            <div className="page-cta">
                <Button size="lg" block disabled>
                    Lanjut Pembayaran {formatRupiah(0)}
                </Button>
            </div>
        </div>
    );
}
