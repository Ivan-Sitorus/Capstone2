/**
 * Filter bar for daftar piutang kasir.
 *
 * Data: props Inertia (`filters`).
 * Side effects: query string Inertia (router.get).
 */
import { useState } from 'react';
import { router } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { BLUE, SLATE_200, SLATE_500, SLATE_900, WHITE } from '@/theme';

const DATE_GROUP_STYLE = { display: 'flex', flexDirection: 'column', gap: 4 };
const DATE_LABEL_STYLE = { fontSize: 11, fontWeight: 700, color: SLATE_500, letterSpacing: 0.3 };
const DATE_INPUT_STYLE = {
    height: 40,
    boxSizing: 'border-box',
    borderRadius: 10,
    border: `1px solid ${SLATE_200}`,
    padding: '0 10px',
    fontSize: 12,
    color: SLATE_900,
    background: WHITE,
};

export default function ReceivableFilters({ filters }) {
    const [search, setSearch] = useState(filters?.search ?? '');
    const [status, setStatus] = useState(filters?.status ?? '');
    const [orderFrom, setOrderFrom] = useState(filters?.order_from ?? '');
    const [orderTo, setOrderTo] = useState(filters?.order_to ?? '');
    const [paymentFrom, setPaymentFrom] = useState(filters?.payment_from ?? '');
    const [paymentTo, setPaymentTo] = useState(filters?.payment_to ?? '');

    function applyFilters(event) {
        event?.preventDefault();
        router.get(
            route('kasir.receivables.index'),
            {
                search: search || undefined,
                status: status || undefined,
                order_from: orderFrom || undefined,
                order_to: orderTo || undefined,
                payment_from: paymentFrom || undefined,
                payment_to: paymentTo || undefined,
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    }

    return (
        <form onSubmit={applyFilters} style={{ display: 'flex', gap: 10, marginBottom: 18, flexWrap: 'wrap' }}>
            <div style={{ position: 'relative', flex: '1 1 260px' }}>
                <Search size={16} style={{ position: 'absolute', left: 12, top: '50%', transform: 'translateY(-50%)', color: SLATE_500 }} />
                <input
                    value={search}
                    onChange={(e) => setSearch(e.target.value)}
                    placeholder="Cari ID pesanan"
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
            <div style={DATE_GROUP_STYLE}>
                <span style={DATE_LABEL_STYLE}>Tanggal Pesanan</span>
                <div style={{ display: 'flex', gap: 6 }}>
                    <input
                        type="date"
                        value={orderFrom}
                        onChange={(e) => setOrderFrom(e.target.value)}
                        aria-label="Tanggal pesanan dari"
                        style={DATE_INPUT_STYLE}
                    />
                    <input
                        type="date"
                        value={orderTo}
                        onChange={(e) => setOrderTo(e.target.value)}
                        aria-label="Tanggal pesanan sampai"
                        style={DATE_INPUT_STYLE}
                    />
                </div>
            </div>
            <div style={DATE_GROUP_STYLE}>
                <span style={DATE_LABEL_STYLE}>Tanggal Pembayaran</span>
                <div style={{ display: 'flex', gap: 6 }}>
                    <input
                        type="date"
                        value={paymentFrom}
                        onChange={(e) => setPaymentFrom(e.target.value)}
                        aria-label="Tanggal pembayaran dari"
                        style={DATE_INPUT_STYLE}
                    />
                    <input
                        type="date"
                        value={paymentTo}
                        onChange={(e) => setPaymentTo(e.target.value)}
                        aria-label="Tanggal pembayaran sampai"
                        style={DATE_INPUT_STYLE}
                    />
                </div>
            </div>
            <button type="submit" style={{ height: 40, padding: '0 18px', borderRadius: 10, border: 'none', background: BLUE, color: WHITE, fontWeight: 700, fontSize: 13, cursor: 'pointer', alignSelf: 'flex-end' }}>
                Cari
            </button>
        </form>
    );
}
