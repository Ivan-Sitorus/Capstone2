/**
 * Kartu pesanan kasir dengan menu aksi dan popover pembayaran.
 *
 * Side effects: document mousedown listeners while a popover is open.
 */
import { useState, useRef, useEffect } from 'react';
import { MoreVertical, Banknote, QrCode, Check, Clock, Ban } from 'lucide-react';
import StatusBadge from '@/Components/Common/StatusBadge';
import { formatRupiah, formatDate, formatTime } from '@/helpers';

const METHOD_META = {
    cash: { label: 'Tunai', Icon: Banknote },
    qris: { label: 'QRIS', Icon: QrCode },
    pay_later: { label: 'Bayar Nanti', Icon: Clock },
};

const STATUS_META = {
    pending:    { label: 'Pending' },
    processing: { label: 'Diproses' },
    completed:  { label: 'Selesai' },
};

export default function OrderCard({ order, onDetail, onOpenQrisModal, onMarkDone, onConfirmPayment, onCancel }) {
    const [menuOpen,   setMenuOpen]   = useState(false);
    const [payPopover, setPayPopover] = useState(false);
    const menuRef = useRef(null);
    const payRef  = useRef(null);

    useEffect(() => {
        if (!menuOpen) return;
        function handler(e) {
            if (menuRef.current && !menuRef.current.contains(e.target)) setMenuOpen(false);
        }
        document.addEventListener('mousedown', handler);
        return () => document.removeEventListener('mousedown', handler);
    }, [menuOpen]);

    useEffect(() => {
        if (!payPopover) return;
        function handler(e) {
            if (payRef.current && !payRef.current.contains(e.target)) setPayPopover(false);
        }
        document.addEventListener('mousedown', handler);
        return () => document.removeEventListener('mousedown', handler);
    }, [payPopover]);

    const isQrisPending = order.status === 'pending' && order.payment_method === 'qris';
    const hasProof      = !!order.payment_proof_url;
    const notPaid       = order.is_paid === false;
    const ALL_STATUSES  = ['pending', 'processing', 'completed'];
    const statusIndex   = ALL_STATUSES.indexOf(order.status);

    return (
        <div className="order-card" data-unpaid={notPaid ? 'true' : 'false'}>
            {/* ── Baris atas: kode pesanan + badge pembayaran | status + elipsis ── */}
            <div className="order-card__top">
                {/* Kiri */}
                <div className="order-card__identity">
                    <span className="order-card__code">#{order.order_code}</span>
                    {order.payment_method && order.payment_method !== 'pay_later' && (() => {
                        const meta = METHOD_META[order.payment_method] ?? METHOD_META.cash;
                        const isQris = order.payment_method === 'qris';
                        return (
                            <span className="order-card__method" data-method={order.payment_method}>
                                {isQris
                                    ? <img src="/images/logo-qris.png" alt="QRIS" className="order-card__method-img" />
                                    : <><meta.Icon size={11} aria-hidden="true" />{meta.label}</>
                                }
                            </span>
                        );
                    })()}
                </div>

                {/* Kanan: badge status + elipsis */}
                <div className="order-card__right">
                    <StatusBadge status={order.status} />

                    {order.status !== 'completed' && (
                        <div ref={menuRef} className="order-card__menu-wrap">
                            <button
                                type="button"
                                onClick={() => setMenuOpen(v => !v)}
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
                                        const meta      = STATUS_META[status];
                                        const isCurrent = status === order.status;
                                        const isNext    = index === statusIndex + 1;
                                        const isDisabled = !isCurrent && !isNext;
                                        // Blok "Selesai" jika belum bayar
                                        const isBlocked = status === 'completed' && notPaid;

                                        return (
                                            <button
                                                key={status}
                                                type="button"
                                                disabled={isDisabled || isCurrent || isBlocked}
                                                data-current={isCurrent ? 'true' : 'false'}
                                                onClick={() => {
                                                    if (!isNext || isBlocked) return;
                                                    setMenuOpen(false);
                                                    onMarkDone(order.id, status);
                                                }}
                                                className="order-card__menu-item"
                                            >
                                                <span className="order-card__menu-item-main">
                                                    <span
                                                        className="order-card__menu-dot"
                                                        data-status={status}
                                                        aria-hidden="true"
                                                    />
                                                    {meta.label}
                                                </span>
                                                {isCurrent && (
                                                    <Check size={14} className="order-card__menu-check" strokeWidth={2.5} aria-hidden="true" />
                                                )}
                                            </button>
                                        );
                                    })}

                                    {/* Pembatas + Batalkan Pesanan */}
                                    <div className="order-card__menu-divider" aria-hidden="true" />
                                    <button
                                        type="button"
                                        onClick={() => { setMenuOpen(false); onCancel?.(order); }}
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
                <span>{formatTime(order.created_at)} · {formatDate(order.created_at)}</span>
                {order.table_number && (
                    <span>· Meja {order.table_number}</span>
                )}
                {notPaid && (
                    <span className="order-card__unpaid">Belum Bayar</span>
                )}
            </div>

            {/* ── Ringkasan item ── */}
            <div className="order-card__items">
                {order.itemsSummary || '-'}
            </div>

            {/* ── Bawah: total + tombol ── */}
            <div className="order-card__footer">
                <span className="order-card__total">{formatRupiah(order.total_amount)}</span>

                <div className="order-card__actions">
                    {isQrisPending && (
                        <button
                            type="button"
                            className="order-card__action"
                            data-variant="primary"
                            onClick={() => onOpenQrisModal(order)}
                        >
                            {hasProof ? 'Lihat Bukti' : 'Terima QRIS'}
                        </button>
                    )}

                    {/* Tombol Konfirmasi Lunas + Popover */}
                    {notPaid && order.status === 'processing' && (
                        <div ref={payRef} className="order-card__pay-wrap">
                            <button
                                type="button"
                                onClick={() => setPayPopover(v => !v)}
                                aria-expanded={payPopover}
                                className="order-card__action"
                                data-variant="danger"
                            >
                                Konfirmasi Lunas
                            </button>

                            {payPopover && (
                                <div className="order-card__pay-popover">
                                    <span className="order-card__pay-title">Metode Pembayaran</span>
                                    {[
                                        { method: 'cash', label: 'Tunai', Icon: Banknote },
                                        { method: 'qris', label: 'QRIS', Icon: QrCode },
                                    ].map(({ method, label, Icon }) => (
                                        <button
                                            key={method}
                                            type="button"
                                            onClick={() => {
                                                setPayPopover(false);
                                                onConfirmPayment(order.id, method);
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
                        onClick={() => onDetail(order.id)}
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
