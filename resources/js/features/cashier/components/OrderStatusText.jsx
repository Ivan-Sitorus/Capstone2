import StatusText from '@/Components/Common/StatusText';

// Order status shown as plain text: the tone supplies an AA-readable color
// while the label carries the state, so no badge or icon is needed.
const STATUS_META = {
    pending: { tone: 'warning', label: 'Pending' },
    processing: { tone: 'info', label: 'Diproses' },
    completed: { tone: 'success', label: 'Selesai' },
    cancelled: { tone: 'danger', label: 'Dibatalkan' },
    unpaid: { tone: 'danger', label: 'Belum Lunas' },
};

export default function OrderStatusText({ status, className, style }) {
    const meta = STATUS_META[status] ?? { tone: 'neutral', label: status ?? '-' };

    return (
        <StatusText
            tone={meta.tone}
            className={className}
            style={{ fontWeight: 600, ...style }}
        >
            {meta.label}
        </StatusText>
    );
}
