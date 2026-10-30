import { Coffee } from 'lucide-react';
import { Badge, Card, MoneyText } from '@/Components/ui/ds';

const STATUS_MAP = {
    pending: { label: 'Pending', tone: 'warning' },
    diproses: { label: 'Diproses', tone: 'info' },
    processing: { label: 'Diproses', tone: 'info' },
    selesai: { label: 'Selesai', tone: 'success' },
    completed: { label: 'Selesai', tone: 'success' },
    cancelled: { label: 'Dibatalkan', tone: 'danger' },
};

function getPaymentLabel(method) {
    if (method === 'cash') return 'Tunai';
    if (method === 'qris') return 'QRIS';
    return '';
}

export default function HistoryCard({ order, onDetail }) {
    const status = STATUS_MAP[order.status] ?? {
        label: order.status,
        tone: 'neutral',
    };
    const payLabel = getPaymentLabel(order.payment_method);
    const itemCount = order.items?.length ?? 0;
    const subtitle = [payLabel, itemCount ? `${itemCount} item` : ''].filter(Boolean).join(' • ');
    const hasItems = Array.isArray(order.items) && order.items.length > 0;

    return (
        <Card as="article" className="history-card" padding="none">
            <div className="history-card__top">
                <div className="history-card__identity">
                    <div className="history-card__icon" aria-hidden="true">
                        <Coffee size={18} strokeWidth={1.75} />
                    </div>
                    <div>
                        <h3 className="history-card__code">{order.order_code}</h3>
                        <p className="history-card__meta">{subtitle}</p>
                    </div>
                </div>

                <Badge tone={status.tone}>{status.label}</Badge>
            </div>

            <div className="history-card__items">
                {hasItems ? (
                    order.items.map((item, index) => (
                        <div className="history-card__item" key={`${item.name}-${index}`}>
                            <span className="history-card__item-name">
                                <strong>{item.quantity}×</strong> {item.name}
                            </span>
                            <span className="history-card__item-price">
                                <MoneyText value={item.subtotal} />
                            </span>
                        </div>
                    ))
                ) : (
                    <span className="history-card__item-name">{order.itemsSummary}</span>
                )}
            </div>

            <div className="history-card__foot">
                <div>
                    <p className="history-card__total-label">TOTAL</p>
                    <p className="history-card__total">
                        <MoneyText value={order.total_amount} />
                    </p>
                </div>
                <button
                    type="button"
                    className="history-card__detail"
                    onClick={() => onDetail(order)}
                >
                    Detail
                </button>
            </div>
        </Card>
    );
}
