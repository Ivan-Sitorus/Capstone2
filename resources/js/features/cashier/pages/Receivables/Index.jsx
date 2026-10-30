/**
 * Daftar piutang kasir: pencarian, filter status, dan pembayaran.
 *
 * Data: props Inertia.
 * Side effects: POST pembayaran piutang, query string Inertia.
 */
import { useState } from 'react';
import { Head, router, useForm } from '@inertiajs/react';
import { ChevronDown, ChevronUp, HandCoins, Search, Wallet, X } from 'lucide-react';
import { formatDate, formatRupiah, formatTime } from '@/helpers';
import {
    BLUE,
    BLUE_50,
    GREEN_50,
    GREEN_600,
    RED,
    RED_50,
    SLATE_100,
    SLATE_200,
    SLATE_50,
    SLATE_500,
    SLATE_700,
    SLATE_900,
    WHITE,
} from '@/theme';

const METHOD_LABEL = { cash: 'Tunai', qris: 'QRIS', transfer: 'Transfer' };

function StatusBadge({ paid }) {
    return (
        <span style={{
            display: 'inline-flex', alignItems: 'center', gap: 5,
            padding: '4px 10px', borderRadius: 100,
            fontSize: 11, fontWeight: 700,
            background: paid ? GREEN_50 : RED_50,
            color: paid ? GREEN_600 : RED,
            fontFamily: 'Outfit, system-ui',
        }}>
            {paid ? 'Lunas' : 'Belum Lunas'}
        </span>
    );
}

function PaymentModal({ order, onClose }) {
    const form = useForm({
        amount: order.remaining_amount,
        payment_method: 'cash',
        payment_date: new Date().toISOString().slice(0, 10),
        note: '',
    });

    function submit(event) {
        event.preventDefault();
        form.post(route('kasir.receivables.pay', { order: order.id }), {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    }

    return (
        <div style={{
            position: 'fixed', inset: 0, zIndex: 400,
            background: 'rgba(15,23,42,0.45)',
            display: 'flex', alignItems: 'center', justifyContent: 'center', padding: 16,
        }}>
            <form
                onSubmit={submit}
                style={{
                    width: '100%', maxWidth: 440,
                    background: WHITE, borderRadius: 18,
                    boxShadow: '0 16px 48px rgba(15,23,42,0.20)',
                    overflow: 'hidden',
                }}
            >
                <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', padding: '18px 22px', borderBottom: `1px solid ${SLATE_200}` }}>
                    <div>
                        <div style={{ fontSize: 17, fontWeight: 700, color: SLATE_900, fontFamily: '"DM Sans", system-ui' }}>Catat Pembayaran</div>
                        <div style={{ fontSize: 12, color: SLATE_500, fontFamily: 'Outfit, system-ui' }}>#{order.order_code} · Sisa {formatRupiah(order.remaining_amount)}</div>
                    </div>
                    <button type="button" onClick={onClose} aria-label="Tutup" style={{ width: 32, height: 32, borderRadius: 8, border: 'none', background: SLATE_100, cursor: 'pointer', display: 'flex', alignItems: 'center', justifyContent: 'center', color: SLATE_500 }}>
                        <X size={16} />
                    </button>
                </div>

                <div style={{ padding: '18px 22px', display: 'flex', flexDirection: 'column', gap: 14 }}>
                    <label style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
                        <span style={{ fontSize: 12, fontWeight: 600, color: SLATE_700, fontFamily: 'Outfit, system-ui' }}>Jumlah (Rp)</span>
                        <input
                            type="number"
                            min="1"
                            max={order.remaining_amount}
                            value={form.data.amount}
                            onChange={(e) => form.setData('amount', e.target.value)}
                            style={{ height: 42, borderRadius: 10, border: `1px solid ${form.errors.amount ? RED : SLATE_200}`, padding: '0 12px', fontSize: 14, color: SLATE_900, outline: 'none' }}
                        />
                        {form.errors.amount && <span style={{ fontSize: 12, color: RED }}>{form.errors.amount}</span>}
                    </label>

                    <label style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
                        <span style={{ fontSize: 12, fontWeight: 600, color: SLATE_700, fontFamily: 'Outfit, system-ui' }}>Metode</span>
                        <select
                            value={form.data.payment_method}
                            onChange={(e) => form.setData('payment_method', e.target.value)}
                            style={{ height: 42, borderRadius: 10, border: `1px solid ${SLATE_200}`, padding: '0 12px', fontSize: 14, color: SLATE_900, background: WHITE }}
                        >
                            <option value="cash">Tunai</option>
                            <option value="qris">QRIS</option>
                            <option value="transfer">Transfer</option>
                        </select>
                    </label>

                    <label style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
                        <span style={{ fontSize: 12, fontWeight: 600, color: SLATE_700, fontFamily: 'Outfit, system-ui' }}>Tanggal Bayar</span>
                        <input
                            type="date"
                            value={form.data.payment_date}
                            onChange={(e) => form.setData('payment_date', e.target.value)}
                            style={{ height: 42, borderRadius: 10, border: `1px solid ${SLATE_200}`, padding: '0 12px', fontSize: 14, color: SLATE_900 }}
                        />
                    </label>

                    <label style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
                        <span style={{ fontSize: 12, fontWeight: 600, color: SLATE_700, fontFamily: 'Outfit, system-ui' }}>Catatan (opsional)</span>
                        <input
                            type="text"
                            maxLength={255}
                            value={form.data.note}
                            onChange={(e) => form.setData('note', e.target.value)}
                            placeholder="Mis. dibayar sebagian"
                            style={{ height: 42, borderRadius: 10, border: `1px solid ${SLATE_200}`, padding: '0 12px', fontSize: 14, color: SLATE_900 }}
                        />
                    </label>
                </div>

                <div style={{ display: 'flex', gap: 10, padding: '0 22px 20px' }}>
                    <button type="button" onClick={onClose} disabled={form.processing} style={{ flex: 1, height: 42, borderRadius: 10, border: 'none', background: SLATE_100, color: SLATE_700, fontWeight: 600, cursor: 'pointer' }}>
                        Batal
                    </button>
                    <button type="submit" disabled={form.processing} style={{ flex: 1, height: 42, borderRadius: 10, border: 'none', background: BLUE, color: WHITE, fontWeight: 700, cursor: form.processing ? 'not-allowed' : 'pointer' }}>
                        {form.processing ? 'Menyimpan...' : 'Simpan Pembayaran'}
                    </button>
                </div>
            </form>
        </div>
    );
}

function OrderRow({ order, expanded, onToggle, onPay }) {
    return (
        <div style={{ border: `1px solid ${SLATE_200}`, borderRadius: 14, background: WHITE, overflow: 'hidden' }}>
            <button
                type="button"
                onClick={onToggle}
                style={{ width: '100%', display: 'grid', gridTemplateColumns: '1.3fr 1.2fr 1fr 1fr 1fr 0.9fr 32px', gap: 12, alignItems: 'center', padding: '16px 18px', background: 'transparent', border: 'none', cursor: 'pointer', textAlign: 'left' }}
            >
                <div>
                    <div style={{ fontSize: 14, fontWeight: 700, color: SLATE_900, fontFamily: 'Outfit, system-ui' }}>#{order.order_code}</div>
                    <div style={{ fontSize: 12, color: SLATE_500 }}>{formatDate(order.created_at)} · {formatTime(order.created_at)}</div>
                </div>
                <div>
                    <div style={{ fontSize: 13, fontWeight: 600, color: SLATE_900 }}>{order.customer_name || '-'}</div>
                    <div style={{ fontSize: 12, color: SLATE_500 }}>{order.phone || '-'}</div>
                </div>
                <div style={{ fontSize: 13, color: SLATE_700 }}>{formatRupiah(order.total_amount)}</div>
                <div style={{ fontSize: 13, color: GREEN_600 }}>{formatRupiah(order.paid_amount)}</div>
                <div style={{ fontSize: 13, fontWeight: 700, color: order.remaining_amount > 0 ? RED : GREEN_600 }}>{formatRupiah(order.remaining_amount)}</div>
                <div style={{ display: 'flex', flexDirection: 'column', gap: 4 }}>
                    <StatusBadge paid={order.is_paid} />
                    <span style={{ fontSize: 11, color: SLATE_500 }}>{order.cashier_name || '-'}</span>
                </div>
                <div style={{ display: 'flex', justifyContent: 'flex-end', color: SLATE_500 }}>
                    {expanded ? <ChevronUp size={18} /> : <ChevronDown size={18} />}
                </div>
            </button>

            {expanded && (
                <div style={{ borderTop: `1px solid ${SLATE_200}`, background: SLATE_50, padding: 18, display: 'grid', gridTemplateColumns: '1fr 1.2fr', gap: 18 }}>
                    <div>
                        <div style={{ fontSize: 12, fontWeight: 700, color: SLATE_500, letterSpacing: 0.4, marginBottom: 8 }}>ITEM PESANAN</div>
                        <div style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
                            {order.items.map((item) => (
                                <div key={item.id} style={{ display: 'flex', justifyContent: 'space-between', fontSize: 13, color: SLATE_900 }}>
                                    <span>{item.quantity}x {item.name}</span>
                                    <span style={{ color: SLATE_500 }}>{formatRupiah(item.subtotal)}</span>
                                </div>
                            ))}
                            {order.items.length === 0 && <span style={{ fontSize: 13, color: SLATE_500 }}>Tidak ada item.</span>}
                        </div>

                        <div style={{ marginTop: 14, fontSize: 12, color: SLATE_500 }}>
                            Pembayaran terakhir: {order.last_payment_date ? `${formatDate(order.last_payment_date)} ${formatTime(order.last_payment_date)}` : '-'}
                        </div>

                        {!order.is_paid && (
                            <button
                                type="button"
                                onClick={() => onPay(order)}
                                style={{ marginTop: 14, height: 40, padding: '0 16px', border: 'none', borderRadius: 10, background: BLUE, color: WHITE, fontWeight: 700, fontSize: 13, cursor: 'pointer', display: 'inline-flex', alignItems: 'center', gap: 8 }}
                            >
                                <Wallet size={16} /> Catat Pembayaran
                            </button>
                        )}
                    </div>

                    <div>
                        <div style={{ fontSize: 12, fontWeight: 700, color: SLATE_500, letterSpacing: 0.4, marginBottom: 8 }}>RIWAYAT PEMBAYARAN</div>
                        {order.payments.length === 0 ? (
                            <div style={{ fontSize: 13, color: SLATE_500 }}>Belum ada pembayaran.</div>
                        ) : (
                            <div style={{ display: 'flex', flexDirection: 'column', gap: 8 }}>
                                {order.payments.map((payment) => (
                                    <div key={payment.id} style={{ display: 'grid', gridTemplateColumns: '1fr 0.8fr 0.8fr', gap: 8, padding: '8px 10px', background: WHITE, border: `1px solid ${SLATE_200}`, borderRadius: 8, opacity: payment.voided_at ? 0.6 : 1 }}>
                                        <div>
                                            <div style={{ fontSize: 13, fontWeight: 600, color: SLATE_900, textDecoration: payment.voided_at ? 'line-through' : 'none' }}>
                                                {formatRupiah(payment.amount)}
                                            </div>
                                            <div style={{ fontSize: 11, color: SLATE_500 }}>{METHOD_LABEL[payment.payment_method] || payment.payment_method}</div>
                                        </div>
                                        <div style={{ fontSize: 11, color: SLATE_500 }}>
                                            {formatDate(payment.payment_date)}<br />{formatTime(payment.payment_date)}
                                        </div>
                                        <div style={{ fontSize: 11, color: SLATE_500 }}>
                                            {payment.cashier_name || '-'}
                                            {payment.voided_at ? <div style={{ color: RED }}>Void</div> : null}
                                            {payment.note ? <div>{payment.note}</div> : null}
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}

export default function ReceivablesIndex({ orders, filters }) {
    const [search, setSearch] = useState(filters?.search ?? '');
    const [status, setStatus] = useState(filters?.status ?? '');
    const [expandedId, setExpandedId] = useState(null);
    const [payTarget, setPayTarget] = useState(null);
    const rows = orders?.data ?? [];

    function applyFilters(event) {
        event?.preventDefault();
        router.get(route('kasir.receivables.index'), { search: search || undefined, status: status || undefined }, { preserveState: true, preserveScroll: true, replace: true });
    }

    return (
        <>
            <Head title="Piutang | MinePOS" />
            <div style={{ flex: 1, overflowY: 'auto', padding: 32, background: SLATE_50 }}>
                <div style={{ background: WHITE, borderRadius: 12, padding: 24, border: `1px solid ${SLATE_200}`, boxShadow: '0 2px 8px rgba(15,23,42,0.03)' }}>
                    <div style={{ display: 'flex', alignItems: 'center', gap: 12, marginBottom: 20 }}>
                        <div style={{ width: 42, height: 42, borderRadius: 12, background: BLUE_50, display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
                            <HandCoins size={22} color={BLUE} />
                        </div>
                        <div>
                            <h1 style={{ fontSize: 24, fontWeight: 700, color: SLATE_900, margin: 0, letterSpacing: '-0.5px', fontFamily: '"DM Sans", system-ui' }}>Piutang</h1>
                            <p style={{ margin: 0, fontSize: 13, color: SLATE_500, fontFamily: 'Outfit, system-ui' }}>Daftar pesanan bayar nanti dan riwayat pembayarannya</p>
                        </div>
                    </div>

                    <form onSubmit={applyFilters} style={{ display: 'flex', gap: 10, marginBottom: 18, flexWrap: 'wrap' }}>
                        <div style={{ position: 'relative', flex: '1 1 260px' }}>
                            <Search size={16} style={{ position: 'absolute', left: 12, top: '50%', transform: 'translateY(-50%)', color: SLATE_500 }} />
                            <input
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Cari kode, nama, atau nomor HP..."
                                style={{ width: '100%', height: 40, boxSizing: 'border-box', borderRadius: 10, border: `1px solid ${SLATE_200}`, padding: '0 12px 0 36px', fontSize: 13, color: SLATE_900 }}
                            />
                        </div>
                        <select
                            value={status}
                            onChange={(e) => setStatus(e.target.value)}
                            style={{ height: 40, borderRadius: 10, border: `1px solid ${SLATE_200}`, padding: '0 12px', fontSize: 13, color: SLATE_900, background: WHITE }}
                        >
                            <option value="">Semua Status</option>
                            <option value="unpaid">Belum Lunas</option>
                            <option value="paid">Lunas</option>
                        </select>
                        <button type="submit" style={{ height: 40, padding: '0 18px', borderRadius: 10, border: 'none', background: BLUE, color: WHITE, fontWeight: 700, fontSize: 13, cursor: 'pointer' }}>
                            Cari
                        </button>
                    </form>

                    <div style={{ display: 'grid', gridTemplateColumns: '1.3fr 1.2fr 1fr 1fr 1fr 0.9fr 32px', gap: 12, padding: '0 18px 8px', fontSize: 11, fontWeight: 700, color: SLATE_500, letterSpacing: 0.3 }}>
                        <span>PESANAN</span>
                        <span>PELANGGAN</span>
                        <span>TOTAL</span>
                        <span>DIBAYAR</span>
                        <span>SISA</span>
                        <span>STATUS / KASIR</span>
                        <span />
                    </div>

                    <div style={{ display: 'flex', flexDirection: 'column', gap: 10 }}>
                        {rows.length === 0 ? (
                            <div style={{ padding: 48, textAlign: 'center', color: SLATE_500, fontSize: 14 }}>Belum ada piutang.</div>
                        ) : rows.map((order) => (
                            <OrderRow
                                key={order.id}
                                order={order}
                                expanded={expandedId === order.id}
                                onToggle={() => setExpandedId(expandedId === order.id ? null : order.id)}
                                onPay={setPayTarget}
                            />
                        ))}
                    </div>

                    {orders?.links?.length > 3 && (
                        <div style={{ display: 'flex', gap: 6, justifyContent: 'flex-end', marginTop: 18, flexWrap: 'wrap' }}>
                            {orders.links.map((link, index) => (
                                link.url ? (
                                    <button
                                        key={index}
                                        type="button"
                                        onClick={() => router.get(link.url, {}, { preserveState: true, preserveScroll: true })}
                                        disabled={!link.url}
                                        style={{
                                            minWidth: 34, height: 34, padding: '0 10px', borderRadius: 8, cursor: 'pointer',
                                            border: `1px solid ${link.active ? BLUE : SLATE_200}`,
                                            background: link.active ? BLUE : WHITE,
                                            color: link.active ? WHITE : SLATE_700,
                                            fontSize: 12, fontWeight: 600,
                                        }}
                                        dangerouslySetInnerHTML={{ __html: link.label }}
                                    />
                                ) : (
                                    <span key={index} style={{ minWidth: 34, height: 34, padding: '0 10px', display: 'inline-flex', alignItems: 'center', justifyContent: 'center', color: SLATE_500, fontSize: 12 }} dangerouslySetInnerHTML={{ __html: link.label }} />
                                )
                            ))}
                        </div>
                    )}
                </div>
            </div>

            {payTarget && (
                <PaymentModal order={payTarget} onClose={() => setPayTarget(null)} />
            )}
        </>
    );
}
