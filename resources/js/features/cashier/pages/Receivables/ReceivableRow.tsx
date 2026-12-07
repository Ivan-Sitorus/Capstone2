/**
 * Desktop table row for a receivable, including the expandable detail row.
 *
 * Data: order payload and the expanded flag from the page.
 * Side effects: none; toggle and pay callbacks are owned by the page.
 */
import { ChevronDown, ChevronUp } from 'lucide-react';
import StatusText from '@/Components/Common/StatusText';
import { formatDate, formatRupiah, formatTime } from '@/helpers';
import ReceivableDetails from './ReceivableDetails';
import type { Receivable } from '@/types/models';

export interface ReceivableRowProps {
    order: Receivable;
    expanded: boolean;
    onToggle: () => void;
    onPay: (order: Receivable) => void;
}

export default function ReceivableRow({ order, expanded, onToggle, onPay }: ReceivableRowProps) {
    const detailsId = `receivable-row-details-${order.id}`;

    return (
        <>
            <tr>
                <td>
                    <span className="history-table__code">{order.order_code}</span>
                    <span className="receivable-row__meta">
                        {formatDate(order.created_at)} · {formatTime(order.created_at)}
                    </span>
                </td>
                <td>
                    <span className="receivable-row__customer">{order.customer_name || '-'}</span>
                    <span className="receivable-row__meta">{order.phone || '-'}</span>
                </td>
                <td className="history-table__strong">{formatRupiah(order.total_amount)}</td>
                <td>{formatRupiah(order.paid_amount)}</td>
                <td>
                    <span
                        className="receivable-row__remaining"
                        data-positive={order.remaining_amount > 0 ? 'true' : 'false'}
                    >
                        {formatRupiah(order.remaining_amount)}
                    </span>
                </td>
                <td>
                    <span className="history-table__cashier">{order.cashier_name || '-'}</span>
                </td>
                <td>
                    <StatusText tone={order.is_paid ? 'success' : 'danger'} className="receivable-row__status">
                        {order.is_paid ? 'Lunas' : 'Belum Lunas'}
                    </StatusText>
                </td>
                <td>
                    <button
                        type="button"
                        className="cashier-icon-btn receivable-row__toggle"
                        onClick={onToggle}
                        aria-expanded={expanded}
                        aria-controls={detailsId}
                        aria-label={`${expanded ? 'Sembunyikan' : 'Tampilkan'} detail ${order.order_code}`}
                    >
                        {expanded ? (
                            <ChevronUp size={18} aria-hidden="true" />
                        ) : (
                            <ChevronDown size={18} aria-hidden="true" />
                        )}
                    </button>
                </td>
            </tr>
            {expanded && (
                <tr className="receivable-row__details">
                    <td id={detailsId} colSpan={8}>
                        <ReceivableDetails order={order} onPay={onPay} />
                    </td>
                </tr>
            )}
        </>
    );
}
