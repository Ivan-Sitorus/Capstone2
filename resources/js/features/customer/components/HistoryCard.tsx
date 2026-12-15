import { Badge, Card, CardTitle, MoneyText, SectionLabel, Subtitle } from '@/Components/ui/ds';
import type { BadgeTone } from '@/Components/ui/ds';
import type { PaymentMethod } from '@/types/models';
import type { CustomerHistoryRow } from '@/types/pages';

interface StatusBadge {
    label: string;
    tone: BadgeTone;
}

const STATUS_MAP: Record<string, StatusBadge> = {
    submitted: { label: 'Menunggu Kasir', tone: 'warning' },
    pending: { label: 'Pending', tone: 'warning' },
    diproses: { label: 'Diproses', tone: 'info' },
    processing: { label: 'Diproses', tone: 'info' },
    selesai: { label: 'Selesai', tone: 'success' },
    completed: { label: 'Selesai', tone: 'success' },
    cancelled: { label: 'Dibatalkan', tone: 'danger' },
};

function getPaymentLabel(method: PaymentMethod | null): string {
    if (method === 'cash') return 'Tunai';
    if (method === 'qris') return 'QRIS';
    return '';
}

export interface HistoryCardProps {
    order: CustomerHistoryRow;
    onDetail: (order: CustomerHistoryRow) => void;
}

export default function HistoryCard({ order, onDetail }: HistoryCardProps) {
    const status: StatusBadge = STATUS_MAP[order.status] ?? {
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
                    <CardTitle as="h3" className="history-card__code">
                        {order.order_code}
                    </CardTitle>
                    <Subtitle className="history-card__meta">{subtitle}</Subtitle>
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
                    <SectionLabel as="p" className="history-card__total-label">
                        TOTAL
                    </SectionLabel>
                    <p className="type-price type-price--lg type-price--strong history-card__total">
                        <MoneyText className="type-price--strong" value={order.total_amount} />
                    </p>
                </div>
                <button type="button" className="history-card__detail" onClick={() => onDetail(order)}>
                    Detail
                </button>
            </div>
        </Card>
    );
}
