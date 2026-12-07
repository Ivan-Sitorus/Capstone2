/**
 * Mobile card for a receivable. Uses the same expansion contract as the
 * desktop table row so both share one state in the page.
 *
 * Data: order payload and the expanded flag from the page.
 * Side effects: none; toggle and pay callbacks are owned by the page.
 */
import { ChevronDown, ChevronUp } from 'lucide-react';
import StatusText from '@/Components/Common/StatusText';
import { formatDate, formatRupiah, formatTime } from '@/helpers';
import ReceivableDetails from './ReceivableDetails';
import type { Receivable } from '@/types/models';

export interface ReceivableCardProps {
    order: Receivable;
    expanded: boolean;
    onToggle: () => void;
    onPay: (order: Receivable) => void;
}

export default function ReceivableCard({ order, expanded, onToggle, onPay }: ReceivableCardProps) {
    const detailsId = `receivable-card-details-${order.id}`;

    return (
        <article className="receivable-card">
            <button
                type="button"
                className="receivable-card__header"
                onClick={onToggle}
                aria-expanded={expanded}
                aria-controls={detailsId}
            >
                <span className="receivable-card__identity">
                    <span className="receivable-card__code">{order.order_code}</span>
                    <span className="receivable-card__customer">{order.customer_name || '-'}</span>
                </span>
                <span className="receivable-card__end">
                    <StatusText tone={order.is_paid ? 'success' : 'danger'} className="receivable-card__status">
                        {order.is_paid ? 'Lunas' : 'Belum Lunas'}
                    </StatusText>
                    {expanded ? (
                        <ChevronUp size={18} aria-hidden="true" />
                    ) : (
                        <ChevronDown size={18} aria-hidden="true" />
                    )}
                </span>
            </button>

            <dl className="receivable-card__grid">
                <div className="receivable-card__field">
                    <dt>Total</dt>
                    <dd>{formatRupiah(order.total_amount)}</dd>
                </div>
                <div className="receivable-card__field">
                    <dt>Dibayar</dt>
                    <dd>{formatRupiah(order.paid_amount)}</dd>
                </div>
                <div className="receivable-card__field">
                    <dt>Sisa</dt>
                    <dd data-positive={order.remaining_amount > 0 ? 'true' : 'false'}>
                        {formatRupiah(order.remaining_amount)}
                    </dd>
                </div>
                <div className="receivable-card__field">
                    <dt>Kasir</dt>
                    <dd>{order.cashier_name || '-'}</dd>
                </div>
                <div className="receivable-card__field receivable-card__field--wide">
                    <dt>Tanggal Pesanan</dt>
                    <dd>
                        {formatDate(order.created_at)} · {formatTime(order.created_at)}
                    </dd>
                </div>
            </dl>

            {expanded && (
                <div id={detailsId} className="receivable-card__details">
                    <ReceivableDetails order={order} onPay={onPay} />
                </div>
            )}
        </article>
    );
}
