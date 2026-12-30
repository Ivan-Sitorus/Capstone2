/**
 * Kartu pesanan kasir dengan menu aksi dan popover pembayaran.
 *
 * Side effects: document mousedown listeners while a popover is open.
 */
import { useState, useRef, useEffect } from 'react';
import { MoreVertical, Banknote, QrCode, Check, Clock, Ban } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { Badge } from '@/Components/ui/ds';
import type { BadgeTone } from '@/Components/ui/ds';
import { formatRupiah, formatDate, formatTime } from '@/helpers';
import type { OrderStatus, PaymentMethod } from '@/types/models';
import type { ActiveOrderRow } from '@/types/pages';

interface MethodMeta {
    label: string;
    Icon: LucideIcon;
}

interface StatusMeta {
    tone: BadgeTone;
    label: string;
}

/** Metode pembayaran yang bisa dikonfirmasi dari kartu pesanan aktif. */
export type ConfirmPaymentMethod = Extract<PaymentMethod, 'cash' | 'qris'>;

const CASH_META: MethodMeta = { label: 'Tunai', Icon: Banknote };

const METHOD_META: Partial<Record<PaymentMethod, MethodMeta>> = {
    cash: CASH_META,
    qris: { label: 'QRIS', Icon: QrCode },
    pay_later: { label: 'Bayar Nanti', Icon: Clock },
};

const STATUS_META: Record<OrderStatus, StatusMeta> = {
    draft: { tone: 'neutral', label: 'Belum Dikonfirmasi' },
    submitted: { tone: 'warning', label: 'Menunggu Kasir' },
    pending: { tone: 'warning', label: 'Pending' },
    processing: { tone: 'info', label: 'Diproses' },
    completed: { tone: 'success', label: 'Selesai' },
    cancelled: { tone: 'danger', label: 'Dibatalkan' },
    unpaid: { tone: 'danger', label: 'Belum Lunas' },
};

const ALL_STATUSES: OrderStatus[] = ['submitted', 'pending', 'processing', 'completed'];

const PAY_METHODS: readonly { method: ConfirmPaymentMethod; label: string; Icon: LucideIcon }[] = [
    { method: 'cash', label: 'Tunai', Icon: Banknote },
    { method: 'qris', label: 'QRIS', Icon: QrCode },
];

export interface OrderCardProps {
    order: ActiveOrderRow;
    /** Route-safe public ID, bukan primary key numerik. */
    onDetail: (publicId: string) => void;
    onOpenQrisModal: (order: ActiveOrderRow) => void;
    /** `orderId` numerik hanya untuk state optimistic; URL memakai `publicId`. */
    onMarkDone: (orderId: number, publicId: string, status: OrderStatus) => void;
    /** `orderId` numerik hanya untuk state optimistic; URL memakai `publicId`. */
    onConfirmPayment: (orderId: number, publicId: string, method: ConfirmPaymentMethod) => void;
    onCancel?: (order: ActiveOrderRow) => void;
}

export default function OrderCard({
    order,
    onDetail,
    onOpenQrisModal,
    onMarkDone,
    onConfirmPayment,
    onCancel,
}: OrderCardProps) {
    const [menuOpen, setMenuOpen] = useState(false);
    const [payPopover, setPayPopover] = useState(false);
    const menuRef = useRef<HTMLDivElement>(null);
    const payRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        if (!menuOpen) return undefined;
        function handler(event: MouseEvent) {
            if (menuRef.current && event.target instanceof Node && !menuRef.current.contains(event.target)) {
                setMenuOpen(false);
            }
        }
        document.addEventListener('mousedown', handler);
        return () => document.removeEventListener('mousedown', handler);
    }, [menuOpen]);

    useEffect(() => {
        if (!payPopover) return undefined;
        function handler(event: MouseEvent) {
            if (payRef.current && event.target instanceof Node && !payRef.current.contains(event.target)) {
                setPayPopover(false);
            }
        }
        document.addEventListener('mousedown', handler);
        return () => document.removeEventListener('mousedown', handler);
    }, [payPopover]);

    // QRIS submitted menunggu penerimaan kasir; pending QRIS yang sudah
    // accepted berlanjut lewat langkah Diproses biasa.
    const isQrisAwaitingAcceptance =
        order.payment_method === 'qris' &&
        (order.status === 'submitted' || (order.status === 'pending' && order.qris_status !== 'accepted'));
    // QRIS submitted wajib diterima lewat aksi Terima QRIS/Lihat Bukti, bukan
    // transisi generik submitted → pending yang ditolak backend.
    const isSubmittedQris = order.payment_method === 'qris' && order.status === 'submitted';
    const hasProof = !!order.payment_proof_url;
    const notPaid = order.is_paid === false;
    const statusIndex = ALL_STATUSES.indexOf(order.status);
    const statusMeta = STATUS_META[order.status] ?? { tone: 'neutral' as const, label: order.status ?? '-' };

    return (
        <div className="order-card" data-status={order.status} data-unpaid={notPaid ? 'true' : 'false'}>
            {/* ── Baris atas: kode pesanan + badge pembayaran | status + elipsis ── */}
            <div className="order-card__top">
                {/* Kiri */}
                <div className="order-card__identity">
                    <span className="order-card__code">{order.order_code}</span>
                    {order.payment_method &&
                        order.payment_method !== 'pay_later' &&
                        (() => {
                            const meta = METHOD_META[order.payment_method] ?? CASH_META;
                            return (
                                <span className="order-card__method" data-method={order.payment_method}>
                                    <meta.Icon size={11} aria-hidden="true" />
                                    {meta.label}
                                </span>
                            );
                        })()}
                </div>

                {/* Kanan: status + elipsis */}
                <div className="order-card__right">
                    <Badge tone={statusMeta.tone} className="order-card__status">
                        {statusMeta.label}
                    </Badge>

                    {order.status !== 'completed' && (
                        <div ref={menuRef} className="order-card__menu-wrap">
                            <button
                                type="button"
                                onClick={() => setMenuOpen((v) => !v)}
                                aria-label="Opsi pesanan"
                                aria-expanded={menuOpen}
                                className="order-card__menu-btn"
                            >
                                <MoreVertical size={16} aria-hidden="true" />
                            </button>

                            {menuOpen && (
                                <div className="order-card__menu">
                                    <div className="order-card__menu-title">Ubah Status</div>

                                    {ALL_STATUSES.map((status, index) => {
                                        if (isSubmittedQris && status === 'pending') return null;

                                        const meta = STATUS_META[status];
                                        const isCurrent = status === order.status;
                                        const isNext = index === statusIndex + 1;
                                        const isDisabled = !isCurrent && !isNext;
                                        // QRIS yang belum diterima wajib lewat Terima QRIS; backend
                                        // menolak transisi pending → processing (422).
                                        const isBlocked =
                                            (status === 'completed' && notPaid) ||
                                            (isQrisAwaitingAcceptance && status === 'processing');

                                        return (
                                            <button
                                                key={status}
                                                type="button"
                                                disabled={isDisabled || isCurrent || isBlocked}
                                                data-current={isCurrent ? 'true' : 'false'}
                                                onClick={() => {
                                                    if (!isNext || isBlocked) return;
                                                    setMenuOpen(false);
                                                    onMarkDone(order.id, order.public_id, status);
                                                }}
                                                className="order-card__menu-item"
                                            >
                                                <span className="order-card__menu-item-main">{meta.label}</span>
                                                {isCurrent && (
                                                    <Check
                                                        size={14}
                                                        className="order-card__menu-check"
                                                        strokeWidth={2.5}
                                                        aria-hidden="true"
                                                    />
                                                )}
                                            </button>
                                        );
                                    })}

                                    {/* Pembatas + Batalkan Pesanan */}
                                    <div className="order-card__menu-divider" aria-hidden="true" />
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setMenuOpen(false);
                                            onCancel?.(order);
                                        }}
                                        className="order-card__cancel"
                                    >
                                        <Ban size={15} strokeWidth={2.2} aria-hidden="true" />
                                        Batalkan Pesanan
                                    </button>
                                </div>
                            )}
                        </div>
                    )}
                </div>
            </div>

            {/* ── Waktu ── */}
            <div className="order-card__meta">
                <span>
                    {formatTime(order.created_at)} · {formatDate(order.created_at)}
                </span>
                {order.table_number && <span>· Meja {order.table_number}</span>}
                {notPaid && <span className="order-card__unpaid">Belum Bayar</span>}
            </div>

            {/* ── Ringkasan item ── */}
            <div className="order-card__items">{order.itemsSummary || '-'}</div>

            {/* ── Bawah: total + tombol ── */}
            <div className="order-card__footer">
                <span className="order-card__total">{formatRupiah(order.total_amount)}</span>

                <div className="order-card__actions">
                    {isQrisAwaitingAcceptance && (
                        <button
                            type="button"
                            className="order-card__action"
                            data-variant="primary"
                            onClick={() => onOpenQrisModal(order)}
                        >
                            {hasProof ? 'Lihat Bukti' : 'Terima QRIS'}
                        </button>
                    )}

                    {order.status === 'submitted' && !isQrisAwaitingAcceptance && (
                        <button
                            type="button"
                            className="order-card__action"
                            data-variant="primary"
                            onClick={() => onMarkDone(order.id, order.public_id, 'pending')}
                        >
                            Terima
                        </button>
                    )}

                    {/* Tombol Konfirmasi Lunas + Popover */}
                    {notPaid && order.status === 'processing' && (
                        <div ref={payRef} className="order-card__pay-wrap">
                            <button
                                type="button"
                                onClick={() => setPayPopover((v) => !v)}
                                aria-expanded={payPopover}
                                className="order-card__action"
                                data-variant="danger"
                            >
                                Konfirmasi Lunas
                            </button>

                            {payPopover && (
                                <div className="order-card__pay-popover">
                                    <span className="order-card__pay-title">Metode Pembayaran</span>
                                    {PAY_METHODS.map(({ method, label, Icon }) => (
                                        <button
                                            key={method}
                                            type="button"
                                            onClick={() => {
                                                setPayPopover(false);
                                                onConfirmPayment(order.id, order.public_id, method);
                                            }}
                                            className="order-card__pay-item"
                                        >
                                            <Icon size={15} aria-hidden="true" />
                                            {label}
                                        </button>
                                    ))}
                                </div>
                            )}
                        </div>
                    )}

                    <button
                        type="button"
                        onClick={() => onDetail(order.public_id)}
                        className="order-card__action"
                        data-variant="secondary"
                    >
                        Detail
                    </button>
                </div>
            </div>
        </div>
    );
}
