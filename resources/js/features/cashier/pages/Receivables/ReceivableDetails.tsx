/**
 * Expanded receivable detail shared by the desktop table row and the mobile
 * card.
 *
 * Data: order payload from the receivables index, including items and ledger
 * payments.
 * Side effects: none; `onPay` is forwarded to the payment modal owner.
 */
import { Wallet } from 'lucide-react';
import StatusText from '@/Components/Common/StatusText';
import { formatDate, formatRupiah, formatTime } from '@/helpers';
import type { Receivable, ReceivablePaymentMethod } from '@/types/models';

const METHOD_LABEL: Record<ReceivablePaymentMethod, string> = {
    cash: 'Tunai',
    qris: 'QRIS',
    transfer: 'Transfer',
};

export interface ReceivableDetailsProps {
    order: Receivable;
    onPay: (order: Receivable) => void;
}

export default function ReceivableDetails({ order, onPay }: ReceivableDetailsProps) {
    return (
        <div className="receivable-details">
            <section className="receivable-details__col">
                <h3 className="receivable-details__heading">Item Pesanan</h3>
                <ul className="receivable-details__items">
                    {order.items.map((item) => (
                        <li key={item.id} className="receivable-details__item">
                            <span>
                                {item.quantity}x {item.name}
                            </span>
                            <span className="receivable-details__muted">{formatRupiah(item.subtotal)}</span>
                        </li>
                    ))}
                    {order.items.length === 0 && <li className="receivable-details__muted">Tidak ada item.</li>}
                </ul>

                <p className="receivable-details__meta">
                    Pembayaran terakhir:{' '}
                    {order.last_payment_date
                        ? `${formatDate(order.last_payment_date)} ${formatTime(order.last_payment_date)}`
                        : '-'}
                </p>

                {!order.is_paid && (
                    <button type="button" onClick={() => onPay(order)} className="cashier-btn receivable-details__pay">
                        <Wallet size={16} aria-hidden="true" />
                        Catat Pembayaran
                    </button>
                )}
            </section>

            <section className="receivable-details__col">
                <h3 className="receivable-details__heading">Riwayat Pembayaran</h3>
                {order.payments.length === 0 ? (
                    <p className="receivable-details__muted">Belum ada pembayaran.</p>
                ) : (
                    <ul className="receivable-details__payments">
                        {order.payments.map((payment) => (
                            <li
                                key={payment.id}
                                className="receivable-details__payment"
                                data-voided={payment.voided_at ? 'true' : 'false'}
                            >
                                <div>
                                    <div
                                        className="receivable-details__amount"
                                        data-voided={payment.voided_at ? 'true' : 'false'}
                                    >
                                        {formatRupiah(payment.amount)}
                                    </div>
                                    <div className="receivable-details__muted">
                                        {METHOD_LABEL[payment.payment_method] || payment.payment_method}
                                    </div>
                                </div>
                                <div className="receivable-details__muted">
                                    {formatDate(payment.payment_date)}
                                    <br />
                                    {formatTime(payment.payment_date)}
                                </div>
                                <div className="receivable-details__muted">
                                    {payment.cashier_name || '-'}
                                    {payment.voided_at ? (
                                        <StatusText tone="danger" className="receivable-details__void">
                                            Dibatalkan
                                        </StatusText>
                                    ) : null}
                                    {payment.note ? <div>{payment.note}</div> : null}
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </section>
        </div>
    );
}
