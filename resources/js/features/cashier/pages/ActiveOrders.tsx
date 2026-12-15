/**
 * Halaman pesanan aktif kasir dengan polling dan aksi status.
 *
 * Data: props Inertia + poll 30 detik (orders, counts).
 * Side effects: PATCH order status, POST cancel, POST QRIS decision.
 */
import { useState, useEffect, useRef } from 'react';
import type { ChangeEvent } from 'react';
import { router, Head, usePoll } from '@inertiajs/react';
import axios from 'axios';
import { X, QrCode, Calendar, CreditCard, ChevronDown } from 'lucide-react';
import OrderCard from '@/features/cashier/components/OrderCard';
import type { ConfirmPaymentMethod } from '@/features/cashier/components/OrderCard';
import OrderStatusText from '@/features/cashier/components/OrderStatusText';
import Pagination from '@/Components/Common/Pagination';
import SearchBox from '@/Components/Common/SearchBox';
import { formatRupiah, formatDate, formatTime } from '@/helpers';
import type { ActiveOrderStatus, ActiveOrderMethod } from '@/types/api';
import type { OrderStatus } from '@/types/models';
import type { ActiveOrderRow, CashierActiveOrdersPageProps } from '@/types/pages';

/** Tab UI: `all` bukan nilai filter server, hanya penanda tanpa filter. */
type ActiveOrderTab = 'all' | ActiveOrderStatus;

type MethodFilter = ActiveOrderMethod | '';

type FilterOverride = Partial<{
    search: string;
    date: string;
    method: MethodFilter;
    status: ActiveOrderTab;
}>;

const TABS: readonly { key: ActiveOrderTab; tone: 'neutral' | 'warning' | 'info' | 'danger' }[] = [
    { key: 'all', tone: 'neutral' },
    { key: 'pending', tone: 'warning' },
    { key: 'processing', tone: 'info' },
    { key: 'unpaid', tone: 'danger' },
];

export default function ActiveOrders({ orders: initialOrders, counts, filters }: CashierActiveOrdersPageProps) {
    // Backend mengirim cursor paginator Laravel: { data, next_page_url, ... }.
    const initialRows = initialOrders?.data ?? [];

    const [activeTab, setActiveTab] = useState<ActiveOrderTab>(filters.status ?? 'all');
    const [search, setSearch] = useState(filters.search ?? '');
    const [date, setDate] = useState(filters.date ?? '');
    const [method, setMethod] = useState<MethodFilter>(filters.method ?? '');
    const [qrisOrder, setQrisOrder] = useState<ActiveOrderRow | null>(null);
    const [rejectNote, setRejectNote] = useState('');
    const [cancelTarget, setCancelTarget] = useState<ActiveOrderRow | null>(null);
    const [cancelReason, setCancelReason] = useState('');
    const [processing, setProcessing] = useState(false);
    const [localOrders, setLocalOrders] = useState<ActiveOrderRow[]>(initialRows);
    const pendingRemoveRef = useRef(new Set<number>());
    const pendingStatusRef = useRef(new Map<number, OrderStatus>()); // orderId → optimistic status
    const searchTimer = useRef<ReturnType<typeof setTimeout> | null>(null);

    // Sync saat Inertia reload: jaga optimistic state agar polling tidak timpa perubahan in-flight
    useEffect(() => {
        setLocalOrders(
            initialOrders.data
                .filter((order) => !pendingRemoveRef.current.has(order.id))
                .map((order) => {
                    const optimisticStatus = pendingStatusRef.current.get(order.id);
                    return optimisticStatus ? { ...order, status: optimisticStatus } : order;
                }),
        );
    }, [initialOrders]);

    usePoll(30_000, { only: ['orders', 'counts'] }, { keepAlive: false });

    // `usePoll` baru memicu reload setelah interval pertama. Muat sekali saat
    // mount agar perilaku `immediate: true` milik usePolling lama tetap sama.
    useEffect(() => {
        router.reload({ only: ['orders', 'counts'] });
    }, []);

    /* ── Filter ── */
    const tabs = TABS.map((tab) => {
        const label =
            tab.key === 'all'
                ? `Semua (${counts.all})`
                : tab.key === 'pending'
                  ? `Pending (${counts.pending})`
                  : tab.key === 'processing'
                    ? `Diproses (${counts.processing})`
                    : `Belum Bayar (${counts.belum_bayar ?? 0})`;
        return { ...tab, label };
    });

    // Pencarian/tanggal/metode dan tab status dikerjakan server; URL halaman
    // ini adalah sumber filter sehingga polling dan pagination tetap konsisten.
    function apply(overrides: FilterOverride = {}) {
        const params: Record<string, string> = { search, date, method, status: activeTab, ...overrides };
        Object.keys(params).forEach((key) => {
            const value = params[key];
            if (value === '' || value === null) delete params[key];
        });
        if (params.status === 'all') delete params.status;

        router.get(route('kasir.active-orders'), params, {
            preserveState: true,
            replace: true,
            preserveScroll: true,
        });
    }

    function handleSearch(value: string) {
        setSearch(value);
        if (searchTimer.current !== null) clearTimeout(searchTimer.current);
        searchTimer.current = setTimeout(() => apply({ search: value }), 400);
    }

    function handleDate(event: ChangeEvent<HTMLInputElement>) {
        const value = event.target.value;
        setDate(value);
        apply({ date: value });
    }

    function handleMethod(event: ChangeEvent<HTMLSelectElement>) {
        const value = event.target.value as MethodFilter;
        setMethod(value);
        apply({ method: value });
    }

    function handleTab(key: ActiveOrderTab) {
        if (searchTimer.current !== null) clearTimeout(searchTimer.current);
        setActiveTab(key);
        apply({ status: key });
    }

    /* ── Actions ── */
    async function handleConfirmQris() {
        if (processing || !qrisOrder) return;
        const orderId = qrisOrder.id;
        const publicId = qrisOrder.public_id;
        setProcessing(true);

        // Optimistic: tutup modal + tampilkan sebagai pending (QRIS diterima
        // kasir); proses ke dapur adalah langkah terpisah.
        pendingStatusRef.current.set(orderId, 'pending');
        setLocalOrders((prev) =>
            prev.map((order) =>
                order.id === orderId
                    ? { ...order, status: 'pending', qris_status: 'accepted', payment_proof_url: null }
                    : order,
            ),
        );
        setQrisOrder(null);

        try {
            await axios.post(route('kasir.order.qris.accept', { order: publicId }));
            router.reload({
                only: ['orders', 'counts'],
                onFinish: () => pendingStatusRef.current.delete(orderId),
            });
        } catch (_) {
            pendingStatusRef.current.delete(orderId);
            router.reload({ only: ['orders', 'counts'] });
        } finally {
            setProcessing(false);
        }
    }

    async function handleRejectQris() {
        if (processing || !qrisOrder) return;
        setProcessing(true);
        try {
            await axios.post(route('kasir.order.qris.reject', { order: qrisOrder.public_id }), { reason: rejectNote });
            setQrisOrder(null);
            setRejectNote('');
            router.reload({ only: ['orders', 'counts'] });
        } finally {
            setProcessing(false);
        }
    }

    async function handleMarkDone(orderId: number, publicId: string, targetStatus: OrderStatus) {
        if (processing) return;
        setProcessing(true);

        if (targetStatus === 'completed') {
            pendingRemoveRef.current.add(orderId);
            setLocalOrders((prev) => prev.filter((order) => order.id !== orderId));
        } else {
            pendingStatusRef.current.set(orderId, targetStatus);
            setLocalOrders((prev) =>
                prev.map((order) => (order.id === orderId ? { ...order, status: targetStatus } : order)),
            );
        }

        try {
            await axios.patch(route('kasir.order.update-status', { order: publicId }), { status: targetStatus });
            router.reload({
                only: ['orders', 'counts'],
                onFinish: () => {
                    pendingRemoveRef.current.delete(orderId);
                    pendingStatusRef.current.delete(orderId);
                },
            });
        } catch (_) {
            pendingRemoveRef.current.delete(orderId);
            pendingStatusRef.current.delete(orderId);
            router.reload({ only: ['orders', 'counts'] });
        } finally {
            setProcessing(false);
        }
    }

    async function handleCancelOrder() {
        if (processing || !cancelTarget) return;
        const orderId = cancelTarget.id;
        const publicId = cancelTarget.public_id;
        const reason = cancelReason.trim();
        setProcessing(true);

        // Optimistic: hapus card dari daftar aktif
        pendingRemoveRef.current.add(orderId);
        setLocalOrders((prev) => prev.filter((order) => order.id !== orderId));
        setCancelTarget(null);
        setCancelReason('');

        try {
            await axios.patch(route('kasir.order.cancel', { order: publicId }), { reason: reason || null });
            router.reload({
                only: ['orders', 'counts'],
                onFinish: () => pendingRemoveRef.current.delete(orderId),
            });
        } catch (_) {
            pendingRemoveRef.current.delete(orderId);
            router.reload({ only: ['orders', 'counts'] });
        } finally {
            setProcessing(false);
        }
    }

    async function handleConfirmPayment(orderId: number, publicId: string, paymentMethod: ConfirmPaymentMethod) {
        if (processing) return;
        setProcessing(true);
        try {
            await axios.patch(route('kasir.order.confirm-payment', { order: publicId }), {
                payment_method: paymentMethod,
            });
            router.reload({ only: ['orders', 'counts'] });
        } finally {
            setProcessing(false);
        }
    }

    const qrisProofUrl = qrisOrder?.payment_proof_url ?? null;

    return (
        <>
            <Head title="Pesanan Aktif | MinePOS" />
            <div className="cashier-page">
                <div className="cashier-page__card">
                    {/* ── Header ── */}
                    <div className="cashier-page__header">
                        <h1 className="cashier-page__title">Pesanan Aktif</h1>
                        <p className="cashier-page__subtitle">Kelola semua pesanan yang sedang diproses</p>
                    </div>

                    {/* ── Filter Bilah Alat ── */}
                    <div className="history__toolbar">
                        <SearchBox
                            className="history__search"
                            value={search}
                            onChange={handleSearch}
                            placeholder="Cari ID pesanan"
                            label="Cari ID pesanan"
                        />

                        <div className="history__field">
                            <span className="history__icon" aria-hidden="true">
                                <Calendar size={16} />
                            </span>
                            <input
                                type="date"
                                value={date}
                                onChange={handleDate}
                                aria-label="Tanggal pesanan"
                                className="cashier-input"
                            />
                        </div>

                        <div className="history__field">
                            <span className="history__icon" aria-hidden="true">
                                <CreditCard size={16} />
                            </span>
                            <select
                                value={method}
                                onChange={handleMethod}
                                aria-label="Metode pembayaran"
                                className="cashier-select"
                            >
                                <option value="">Semua Metode</option>
                                <option value="cash">Tunai</option>
                                <option value="qris">QRIS</option>
                                <option value="pay_later">Bayar Nanti</option>
                            </select>
                            <span className="history__chevron" aria-hidden="true">
                                <ChevronDown size={14} />
                            </span>
                        </div>
                    </div>

                    {/* ── Filter Tabs ── */}
                    <div className="cashier-tabs">
                        {tabs.map((tab) => (
                            <button
                                key={tab.key}
                                type="button"
                                onClick={() => handleTab(tab.key)}
                                className="cashier-tab"
                                data-tone={tab.tone}
                                data-active={activeTab === tab.key ? 'true' : 'false'}
                                aria-pressed={activeTab === tab.key}
                            >
                                {tab.label}
                            </button>
                        ))}
                    </div>

                    {/* ── Order Grid ── */}
                    {localOrders.length === 0 ? (
                        <div className="active-orders__empty">Tidak ada pesanan aktif</div>
                    ) : (
                        <div className="active-orders__grid">
                            {localOrders.map((order) => (
                                <OrderCard
                                    key={order.id}
                                    order={order}
                                    onDetail={(publicId) =>
                                        router.visit(route('kasir.order.show', { order: publicId }))
                                    }
                                    onOpenQrisModal={(target) => {
                                        setQrisOrder(target);
                                        setRejectNote('');
                                    }}
                                    onMarkDone={handleMarkDone}
                                    onConfirmPayment={handleConfirmPayment}
                                    onCancel={(target) => {
                                        setCancelTarget(target);
                                        setCancelReason('');
                                    }}
                                />
                            ))}
                        </div>
                    )}

                    <Pagination paginator={initialOrders} variant="cursor" className="cashier-pagination" />

                    {/* ── Modal Konfirmasi Pembatalan ── */}
                    {cancelTarget && (
                        <div className="cashier-modal">
                            <div className="cashier-modal__dialog cancel-modal">
                                <div className="cancel-modal__body">
                                    <h3 className="cashier-modal__title">Batalkan Pesanan?</h3>
                                    <p className="cancel-modal__text">
                                        Pesanan <strong>{cancelTarget.order_code}</strong>
                                        {cancelTarget.table_number ? ` · Meja ${cancelTarget.table_number}` : ''} akan
                                        dibatalkan. Tindakan ini tidak dapat dibatalkan kembali.
                                    </p>

                                    <label className="cancel-modal__label" htmlFor="cancel-reason">
                                        Alasan pembatalan (opsional)
                                    </label>
                                    <textarea
                                        id="cancel-reason"
                                        value={cancelReason}
                                        onChange={(event) => setCancelReason(event.target.value)}
                                        placeholder="Mis. menu habis, pelanggan batal..."
                                        rows={2}
                                        maxLength={255}
                                        className="cashier-textarea"
                                    />
                                </div>
                                <div className="cashier-modal__footer">
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setCancelTarget(null);
                                            setCancelReason('');
                                        }}
                                        disabled={processing}
                                        className="cashier-btn"
                                        data-variant="secondary"
                                    >
                                        Kembali
                                    </button>
                                    <button
                                        type="button"
                                        onClick={handleCancelOrder}
                                        disabled={processing}
                                        className="cashier-btn"
                                        data-variant="danger"
                                    >
                                        {processing ? 'Membatalkan...' : 'Ya, Batalkan'}
                                    </button>
                                </div>
                            </div>
                        </div>
                    )}

                    {/* ── QRIS Konfirmasi Modal ── */}
                    {qrisOrder && (
                        <div className="cashier-modal">
                            <div className="cashier-modal__dialog" data-size="lg">
                                {/* Header */}
                                <div className="cashier-modal__header">
                                    <div className="cashier-modal__heading">
                                        <span className="cashier-modal__title">Konfirmasi Pembayaran QRIS</span>
                                        <span className="cashier-modal__subtitle">
                                            {qrisOrder.order_code}
                                            {qrisOrder.table_number ? ` · Meja ${qrisOrder.table_number}` : ''}
                                        </span>
                                    </div>
                                    <button
                                        type="button"
                                        onClick={() => setQrisOrder(null)}
                                        aria-label="Tutup modal"
                                        className="cashier-modal__close"
                                    >
                                        <X size={16} />
                                    </button>
                                </div>

                                {/* Body (scrollable) */}
                                <div className="cashier-modal__body qris-modal__body">
                                    {/* LEFT: Bukti gambar */}
                                    <div className="qris-modal__proof">
                                        <span className="qris-modal__eyebrow">BUKTI TRANSFER</span>
                                        <div className="qris-modal__proof-box">
                                            {qrisProofUrl ? (
                                                <>
                                                    <img
                                                        src={qrisProofUrl}
                                                        alt="Bukti QRIS"
                                                        className="qris-modal__proof-img"
                                                        onClick={() => window.open(qrisProofUrl, '_blank')}
                                                    />
                                                    <span className="qris-modal__proof-hint">
                                                        Klik untuk perbesar (tautan 5 menit)
                                                    </span>
                                                </>
                                            ) : (
                                                <span className="qris-modal__proof-empty">
                                                    Pelanggan melewati unggah bukti
                                                </span>
                                            )}
                                        </div>
                                    </div>

                                    {/* RIGHT: Info + items + textarea */}
                                    <div className="qris-modal__info-col">
                                        {/* Payment info */}
                                        <div className="qris-modal__info">
                                            <div className="qris-modal__info-row">
                                                <span>Metode</span>
                                                <span className="qris-modal__info-value">
                                                    <QrCode size={12} aria-hidden="true" />
                                                    QRIS
                                                </span>
                                            </div>
                                            <div className="qris-modal__info-row">
                                                <span>Waktu Bayar</span>
                                                <span className="qris-modal__info-value">
                                                    {formatTime(qrisOrder.created_at)} ·{' '}
                                                    {formatDate(qrisOrder.created_at)}
                                                </span>
                                            </div>
                                            <div className="qris-modal__info-row">
                                                <span>Status</span>
                                                <OrderStatusText status={qrisOrder.status} />
                                            </div>
                                            <div className="qris-modal__info-divider" />
                                            <div className="qris-modal__info-row">
                                                <span className="qris-modal__total-label">Total</span>
                                                <span className="qris-modal__total-value">
                                                    {formatRupiah(qrisOrder.total_amount)}
                                                </span>
                                            </div>
                                        </div>

                                        {/* Detail pesanan */}
                                        <div className="qris-modal__info">
                                            <span className="qris-modal__eyebrow">DETAIL PESANAN</span>
                                            {qrisOrder.items?.map((item, index) => (
                                                <div key={index} className="qris-modal__item">
                                                    <span className="qris-modal__item-main">
                                                        <span className="qris-modal__item-qty">{item.quantity}x</span>
                                                        <span className="qris-modal__item-name">{item.name}</span>
                                                    </span>
                                                    <span>{formatRupiah(item.subtotal)}</span>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                </div>

                                {/* Footer */}
                                <div className="qris-modal__footer">
                                    {/* Tolak hanya tersedia bila ada bukti */}
                                    {qrisProofUrl && (
                                        <button
                                            type="button"
                                            onClick={handleRejectQris}
                                            disabled={processing}
                                            className="cashier-btn"
                                            data-variant="danger"
                                        >
                                            Tolak
                                        </button>
                                    )}
                                    {/* Konfirmasi Pembayaran */}
                                    <button
                                        type="button"
                                        onClick={handleConfirmQris}
                                        disabled={processing}
                                        className="cashier-btn"
                                        data-variant="success"
                                        data-flex="2"
                                    >
                                        {qrisProofUrl ? 'Konfirmasi Pembayaran' : 'Terima Tanpa Bukti'}
                                    </button>
                                </div>
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </>
    );
}
