import type { CSSProperties } from 'react';
import StatusText from '@/Components/Common/StatusText';
import type { StatusTone } from '@/Components/Common/StatusText';
import type { OrderStatus } from '@/types/models';

interface StatusMeta {
    tone: StatusTone;
    label: string;
}

// Order status shown as plain text: the tone supplies an AA-readable color
// while the label carries the state, so no badge or icon is needed.
const STATUS_META: Record<OrderStatus, StatusMeta> = {
    draft: { tone: 'neutral', label: 'Belum Dikonfirmasi' },
    submitted: { tone: 'warning', label: 'Menunggu Kasir' },
    pending: { tone: 'warning', label: 'Pending' },
    processing: { tone: 'info', label: 'Diproses' },
    completed: { tone: 'success', label: 'Selesai' },
    cancelled: { tone: 'danger', label: 'Dibatalkan' },
    unpaid: { tone: 'danger', label: 'Belum Lunas' },
};

export interface OrderStatusTextProps {
    status?: OrderStatus | null;
    className?: string;
    style?: CSSProperties;
}

export default function OrderStatusText({ status, className, style }: OrderStatusTextProps) {
    const meta = (status ? STATUS_META[status] : undefined) ?? { tone: 'neutral' as const, label: status ?? '-' };
    const classes = className ? `order-status-text ${className}` : 'order-status-text';

    return (
        <StatusText tone={meta.tone} className={classes} style={style}>
            {meta.label}
        </StatusText>
    );
}
