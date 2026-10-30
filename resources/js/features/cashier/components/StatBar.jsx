import { formatRupiah } from '@/helpers';

const metrics = (totalSales, transactionCount, activeOrders) => [
    { value: formatRupiah(totalSales), label: 'Total Penjualan Hari Ini' },
    { value: transactionCount,         label: 'Jumlah Transaksi' },
    { value: activeOrders,             label: 'Pesanan Aktif' },
];

export default function StatBar({ totalSales, transactionCount, activeOrders }) {
    return (
        <div className="stat-bar">
            {metrics(totalSales, transactionCount, activeOrders).map((metric, index) => (
                <div key={index} className="stat-card">
                    <div className="stat-card__value">{metric.value}</div>
                    <div className="stat-card__label">{metric.label}</div>
                </div>
            ))}
        </div>
    );
}
