/**
 * Detail pesanan kasir dengan aksi status dan keputusan bukti QRIS.
 *
 * Data: props Inertia (order).
 * Side effects: PATCH/POST status pesanan, reload props order.
 */
import { useState } from 'react';
import type { ReactNode } from 'react';
import { router } from '@inertiajs/react';
import axios from 'axios';
import { ArrowLeft } from 'lucide-react';
import OrderStatusText from '@/features/cashier/components/OrderStatusText';
import Money from '@/Components/Common/Money';
import { formatDate, formatTime } from '@/helpers';
import type { PaymentMethod } from '@/types/models';
import type { CashierOrderShowPageProps } from '@/types/pages';

const paymentLabel: Record<PaymentMethod, string> = {
    cash: 'Tunai (Cash)',
    qris: 'QRIS',
    transfer: 'Transfer',
    pay_later: 'Bayar Nanti',
};

interface InfoRowProps {
    label: string;
    value: ReactNode;
    bold?: boolean;
}

export default function OrderShow({ order }: CashierOrderShowPageProps) {
    const [processing, setProcessing] = useState(false);
    const [showRejectModal, setShowRejectModal] = useState(false);
    const [rejectNote, setRejectNote] = useState('');

    const isSubmittedCash = order.status === 'submitted' && order.payment_method === 'cash';
    const isCashPending = order.status === 'pending' && order.payment_method === 'cash';
    const isQrisAwaitingAcceptance =
        order.payment_method === 'qris' &&
        (order.status === 'submitted' || (order.status === 'pending' && order.qris_status !== 'accepted'));
    const isQrisAcceptedPending =
        order.status === 'pending' && order.payment_method === 'qris' && order.qris_status === 'accepted';
    const hasQrisProof = !!order.payment_proof_url;
    const canAdvance = order.status === 'processing';

    async function handleAction(
        url: string,
        body: Record<string, string | null> = {},
        method: 'patch' | 'post' = 'patch',
    ) {
        if (processing) return;
        setProcessing(true);
        try {
            if (method === 'post') {
                await axios.post(url, body);
            } else {
                await axios.patch(url, body);
            }
            router.reload({ only: ['order'] });
        } finally {
            setProcessing(false);
        }
    }

    // Kembali ke halaman asal (Riwayat atau Pesanan Aktif) sesuai jejak navigasi.
    // Fallback ke Pesanan Aktif bila tidak ada history (mis. buka link langsung).
    function handleBack() {
        if (typeof window !== 'undefined' && window.history.length > 1) {
            window.history.back();
        } else {
            router.visit(route('kasir.active-orders'));
        }
    }

    function handleAdvance() {
        void handleAction(route('kasir.order.update-status', { order: order.public_id }), { status: 'completed' });
    }
    function handleAcceptSubmitted() {
        void handleAction(route('kasir.order.update-status', { order: order.public_id }), { status: 'pending' });
    }
    function handleStartProcessing() {
        void handleAction(route('kasir.order.update-status', { order: order.public_id }), { status: 'processing' });
    }
    function handleConfirmCash() {
        void handleAction(route('kasir.order.confirm-cash', { order: order.public_id }));
    }
    function handleAcceptQris() {
        void handleAction(route('kasir.order.qris.accept', { order: order.public_id }), {}, 'post');
        setShowRejectModal(false);
    }
    function handleRejectQris() {
        void handleAction(route('kasir.order.qris.reject', { order: order.public_id }), { reason: rejectNote }, 'post');
        setShowRejectModal(false);
        setRejectNote('');
    }

    const paymentMethodLabel = order.payment_method ? paymentLabel[order.payment_method] : '-';

    return (
        <div className="cashier-page">
            <div className="cashier-page__card">
                {/* ── Header ── */}
                <div className="order-show__header">
                    <div className="order-show__heading">
                        <button type="button" onClick={handleBack} aria-label="Kembali" className="order-show__back">
                            <ArrowLeft size={18} />
                        </button>
                        <div>
                            <h1 className="order-show__title">Detail Pesanan {order.order_code}</h1>
                            <p className="order-show__meta">
                                {formatDate(order.created_at)}, {formatTime(order.created_at)} WIB
                            </p>
                        </div>
                    </div>

                    <div className="order-show__status-area">
                        {canAdvance && (
                            <button
                                type="button"
                                onClick={handleAdvance}
                                disabled={processing}
                                className="cashier-btn"
                                data-size="sm"
                            >
                                {processing ? 'Memproses...' : 'Tandai Selesai'}
                            </button>
                        )}
                        {isQrisAcceptedPending && (
                            <button
                                type="button"
                                onClick={handleStartProcessing}
                                disabled={processing}
                                className="cashier-btn"
                                data-size="sm"
                            >
                                {processing ? 'Memproses...' : 'Proses Pesanan'}
                            </button>
                        )}
                        <OrderStatusText status={order.status} />
                    </div>
                </div>

                {/* ── Submitted Cash: accept before processing ── */}
                {isSubmittedCash && (
                    <div className="order-show__cash-row">
                        <button
                            type="button"
                            onClick={handleAcceptSubmitted}
                            disabled={processing}
                            className="cashier-btn"
                        >
                            Terima
                        </button>
                    </div>
                )}

                {/* ── Cash Confirmation Button ── */}
                {isCashPending && (
                    <div className="order-show__cash-row">
                        <button type="button" onClick={handleConfirmCash} disabled={processing} className="cashier-btn">
                            Konfirmasi Pembayaran
                        </button>
                    </div>
                )}

                {/* ── QRIS Proof Banner ── */}
                {isQrisAwaitingAcceptance && (
                    <div className="order-show__qris-banner">
                        <div className="order-show__qris-text">
                            <span className="order-show__qris-title">
                                {hasQrisProof ? 'Bukti Pembayaran QRIS Diterima' : 'QRIS Tanpa Bukti'}
                            </span>
                            <span className="order-show__qris-desc">
                                {hasQrisProof
                                    ? 'Verifikasi bukti transfer pelanggan sebelum memproses pesanan'
                                    : 'Pelanggan melewati unggah bukti. Terima dengan catatan audit "diterima tanpa bukti".'}
                            </span>
                            {hasQrisProof && order.payment_proof_url && (
                                <a
                                    href={order.payment_proof_url}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="order-show__qris-link"
                                >
                                    Lihat bukti (tautan berlaku 5 menit)
                                </a>
                            )}
                        </div>
                        <div className="order-show__qris-actions">
                            {hasQrisProof && (
                                <button
                                    type="button"
                                    onClick={() => setShowRejectModal(true)}
                                    className="cashier-btn"
                                    data-variant="danger-outline"
                                    data-size="sm"
                                >
                                    Tolak
                                </button>
                            )}
                            <button
                                type="button"
                                onClick={handleAcceptQris}
                                disabled={processing}
                                className="cashier-btn"
                                data-size="sm"
                            >
                                {hasQrisProof ? '✓ Konfirmasi' : 'Terima Tanpa Bukti'}
                            </button>
                        </div>
                    </div>
                )}

                {/* ── 2-column content ── */}
                <div className="order-show__grid">
                    {/* LEFT: Items Card */}
                    <div className="order-show__items-col">
                        <div className="info-card">
                            {/* Card title */}
                            <div className="info-card__head">Daftar Item Pesanan</div>

                            <div className="items-table">
                                {/* Column headers */}
                                <div className="items-table__head">
                                    <div className="items-table__name">Nama Item</div>
                                    <div className="items-table__col-price">Harga</div>
                                    <div className="items-table__col-qty">Jumlah</div>
                                    <div className="items-table__col-subtotal">Subtotal</div>
                                </div>
                                {/* Rows */}
                                {order.items.map((item) => (
                                    <div key={item.id} className="items-table__row">
                                        <div className="items-table__name">{item.name}</div>
                                        <div className="items-table__col-price">
                                            <Money value={item.unit_price} />
                                        </div>
                                        <div className="items-table__col-qty">{item.quantity}</div>
                                        <div className="items-table__col-subtotal">
                                            <Money value={item.subtotal} />
                                        </div>
                                    </div>
                                ))}
                            </div>

                            {/* Total row */}
                            <div className="items-table__total">
                                <span className="items-table__total-label">Total Pembayaran</span>
                                <span className="items-table__total-value">
                                    <Money value={order.total_amount} />
                                </span>
                            </div>
                        </div>
                    </div>

                    {/* RIGHT: Info Card */}
                    <div className="order-show__info-col">
                        <div className="info-card">
                            <div className="info-card__head">Informasi Pesanan</div>
                            <div className="info-card__body">
                                <InfoRow label="ID Pesanan" value={order.order_code} bold />
                                <InfoRow label="Nama Pelanggan" value={order.customer_name} bold />
                                {/* Kontrak server mengirim nomor telepon sebagai `phone`. */}
                                <InfoRow label="No. Telepon" value={order.phone} />
                                <InfoRow label="Meja" value={order.table_number ? `No. ${order.table_number}` : '-'} />
                                <InfoRow label="Tanggal" value={formatDate(order.created_at)} />
                                <InfoRow label="Waktu" value={`${formatTime(order.created_at)} WIB`} />
                                <InfoRow label="Metode Pembayaran" value={paymentMethodLabel} bold />
                                <InfoRow label="Kasir" value={order.cashier_name ?? '-'} />
                                <div className="info-row">
                                    <span className="info-row__label">Status</span>
                                    <OrderStatusText status={order.status} />
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                {/* ── Reject Modal ── */}
                {showRejectModal && (
                    <div className="cashier-modal">
                        <div className="cashier-modal__dialog">
                            <div className="cashier-modal__header">
                                <div className="cashier-modal__heading">
                                    <h3 className="cashier-modal__title">Tolak Bukti QRIS</h3>
                                </div>
                                <button
                                    type="button"
                                    onClick={() => setShowRejectModal(false)}
                                    aria-label="Tutup"
                                    className="cashier-modal__close"
                                >
                                    <span aria-hidden="true">×</span>
                                </button>
                            </div>
                            <div className="cashier-modal__body">
                                <p className="cancel-modal__text">
                                    Isi alasan penolakan (opsional). Pelanggan dapat upload ulang.
                                </p>
                                <label className="cancel-modal__label" htmlFor="reject-note">
                                    Alasan penolakan
                                </label>
                                <textarea
                                    id="reject-note"
                                    value={rejectNote}
                                    onChange={(e) => setRejectNote(e.target.value)}
                                    placeholder="Contoh: Nominal tidak sesuai / Bukti tidak jelas"
                                    rows={3}
                                    className="cashier-textarea"
                                />
                            </div>
                            <div className="cashier-modal__footer">
                                <button
                                    type="button"
                                    onClick={() => setShowRejectModal(false)}
                                    className="cashier-btn"
                                    data-variant="secondary"
                                >
                                    Batal
                                </button>
                                <button
                                    type="button"
                                    onClick={handleRejectQris}
                                    className="cashier-btn"
                                    data-variant="danger"
                                >
                                    Konfirmasi Tolak
                                </button>
                            </div>
                        </div>
                    </div>
                )}
            </div>
        </div>
    );
}

function InfoRow({ label, value, bold }: InfoRowProps) {
    return (
        <div className="info-row">
            <span className="info-row__label">{label}</span>
            <span className="info-row__value" data-bold={bold ? 'true' : 'false'}>
                {value}
            </span>
        </div>
    );
}
