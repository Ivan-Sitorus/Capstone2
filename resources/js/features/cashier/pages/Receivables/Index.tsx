/**
 * Daftar piutang kasir: pencarian, filter status, rentang tanggal pesanan,
 * dan pembayaran.
 *
 * Desktop memakai tabel yang sama tipografinya dengan riwayat pesanan;
 * mobile memakai daftar kartu agar tidak ada tabel yang terpotong.
 *
 * Data: props Inertia (orders, filters).
 * Side effects: query string Inertia via filter dan pagination.
 */
import { useState } from 'react';
import { Head } from '@inertiajs/react';
import Pagination from '@/Components/Common/Pagination';
import PaymentModal from './PaymentModal';
import ReceivableCard from './ReceivableCard';
import ReceivableFilters from './Filters';
import ReceivableRow from './ReceivableRow';
import type { Receivable } from '@/types/models';
import type { CashierReceivablesPageProps } from '@/types/pages';

const COLUMNS = ['ID Pesanan', 'Pelanggan', 'Total', 'Dibayar', 'Sisa', 'Kasir', 'Status', 'Aksi'];

export default function ReceivablesIndex({ orders, filters }: CashierReceivablesPageProps) {
    const [expandedId, setExpandedId] = useState<number | null>(null);
    const [payTarget, setPayTarget] = useState<Receivable | null>(null);
    const rows = orders?.data ?? [];

    function toggleRow(orderId: number) {
        setExpandedId((current) => (current === orderId ? null : orderId));
    }

    return (
        <>
            <Head title="Piutang | MinePOS" />
            <div className="cashier-page">
                <div className="cashier-page__card">
                    <div className="cashier-page__header">
                        <h1 className="cashier-page__title">Piutang</h1>
                        <p className="cashier-page__subtitle">Daftar pesanan bayar nanti dan riwayat pembayarannya</p>
                    </div>

                    <ReceivableFilters filters={filters} />

                    {rows.length === 0 ? (
                        <div className="receivables-empty">Belum ada piutang.</div>
                    ) : (
                        <>
                            <div className="cashier-table-wrap receivables-table-wrap">
                                <table className="history-table receivables-table">
                                    <thead>
                                        <tr>
                                            {COLUMNS.map((label) => (
                                                <th key={label}>{label}</th>
                                            ))}
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {rows.map((order) => (
                                            <ReceivableRow
                                                key={order.id}
                                                order={order}
                                                expanded={expandedId === order.id}
                                                onToggle={() => toggleRow(order.id)}
                                                onPay={setPayTarget}
                                            />
                                        ))}
                                    </tbody>
                                </table>
                            </div>

                            <div className="receivables-cards">
                                {rows.map((order) => (
                                    <ReceivableCard
                                        key={order.id}
                                        order={order}
                                        expanded={expandedId === order.id}
                                        onToggle={() => toggleRow(order.id)}
                                        onPay={setPayTarget}
                                    />
                                ))}
                            </div>
                        </>
                    )}

                    <Pagination paginator={orders} className="cashier-pagination" />
                </div>
            </div>

            {payTarget && <PaymentModal order={payTarget} onClose={() => setPayTarget(null)} />}
        </>
    );
}
