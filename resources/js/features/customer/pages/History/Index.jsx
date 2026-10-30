/**
 * Riwayat pesanan pelanggan dengan pencarian nomor telepon dan polling status.
 *
 * Data: props Inertia + poll 30 detik + sessionStorage.
 * Side effects: query string Inertia (router.visit).
 */
import { useState, useEffect } from 'react';
import { router, Head, usePoll } from '@inertiajs/react';
import { ClipboardList } from 'lucide-react';
import CustomerLayout from '@/Layouts/CustomerLayout';
import HistoryCard from '@/features/customer/components/HistoryCard';
import { formatDate, formatTime } from '@/helpers';
import { Button, EmptyState, MoneyText, Tabs } from '@/Components/ui/ds';
import Modal from '@/Components/ui/ds/Modal';

const TABS = [
    { key: 'all', label: 'Semua' },
    { key: 'pending', label: 'Pending' },
    { key: 'processing', label: 'Diproses' },
    { key: 'completed', label: 'Selesai' },
];

const METHOD_LABEL = { cash: 'Tunai', qris: 'QRIS' };

function groupByDate(orders, fmtDate) {
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    const yesterday = new Date(today);
    yesterday.setDate(yesterday.getDate() - 1);
    const groups = new Map();

    orders.forEach((order) => {
        const date = new Date(order.created_at);
        date.setHours(0, 0, 0, 0);
        const time = date.getTime();
        const key =
            time === today.getTime()
                ? 'HARI INI'
                : time === yesterday.getTime()
                  ? 'KEMARIN'
                  : fmtDate(order.created_at).toUpperCase();
        if (!groups.has(key)) groups.set(key, []);
        groups.get(key).push(order);
    });

    return groups;
}

export default function CustomerRiwayat({ orders = [] }) {
    const [activeTab, setActiveTab] = useState('all');
    const [receiptOrder, setReceiptOrder] = useState(null);

    const sessionName = (() => {
        try {
            const saved = sessionStorage.getItem('minepos_customer');
            return saved ? (JSON.parse(saved)?.name ?? null) : null;
        } catch (_) {
            return null;
        }
    })();

    useEffect(() => {
        const params = new URLSearchParams(window.location.search);
        if (!params.get('phone')) {
            try {
                const saved = sessionStorage.getItem('minepos_customer');
                if (saved) {
                    const data = JSON.parse(saved);
                    if (data?.phone) {
                        router.visit(route('customer.history', { phone: data.phone }), {
                            preserveState: true,
                            replace: true,
                        });
                    }
                }
            } catch (_) {
                /* sesi tidak terbaca: tetap tampilkan riwayat */
            }
        }
    }, []);

    const shouldPoll = orders.some((order) => order.status !== 'completed');
    const { start, stop } = usePoll(
        30_000,
        { only: ['orders'], preserveState: true },
        { autoStart: false, keepAlive: false },
    );

    useEffect(() => {
        if (shouldPoll) start();
        else stop();
    }, [shouldPoll, start, stop]);

    const filteredOrders = orders.filter((order) =>
        activeTab === 'all' ? true : order.status === activeTab,
    );

    const grouped = groupByDate(filteredOrders, formatDate);

    return (
        <CustomerLayout activeTab="riwayat">
            <Head>
                <title>Riwayat Pesanan - MinePOS</title>
                <link rel="preconnect" href="https://fonts.googleapis.com" />
                <link rel="preconnect" href="https://fonts.gstatic.com" crossOrigin="anonymous" />
                <link
                    rel="stylesheet"
                    href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap"
                />
            </Head>

            <div className="history-page">
                <section className="history-total">
                    <p className="history-total__label">TOTAL ORDER</p>
                    <p className="history-total__value">{orders.length}</p>
                </section>

                <Tabs
                    items={TABS}
                    value={activeTab}
                    onChange={setActiveTab}
                    className="history-tabs"
                    label="Filter status pesanan"
                />

                {filteredOrders.length === 0 ? (
                    <EmptyState
                        icon={<ClipboardList size={30} strokeWidth={1.5} />}
                        title="Belum ada pesanan"
                        description="Pesanan kamu akan muncul di sini"
                    />
                ) : (
                    Array.from(grouped.entries()).map(([dateLabel, groupOrders]) => (
                        <div key={dateLabel} className="history-group">
                            <span className="history-group__label">{dateLabel}</span>

                            {groupOrders.map((order) => (
                                <HistoryCard
                                    key={order.id}
                                    order={order}
                                    onDetail={setReceiptOrder}
                                />
                            ))}
                        </div>
                    ))
                )}
            </div>

            {receiptOrder && (
                <Modal
                    open
                    onClose={() => setReceiptOrder(null)}
                    title="Struk Pesanan"
                    presentation="sheet"
                    footer={
                        <Button block onClick={() => setReceiptOrder(null)}>
                            Tutup
                        </Button>
                    }
                >
                    <div className="receipt__head">
                        <div className="receipt__logo">
                            <img
                                src="/images/logo.jpg"
                                alt="MinePOS"
                                onError={(event) => {
                                    event.currentTarget.style.display = 'none';
                                }}
                            />
                        </div>
                        <span className="receipt__title">MinePOS</span>
                    </div>

                    <div className="receipt__divider" />

                    <div className="about-meta">
                        {[
                            { label: 'No. Pesanan', value: receiptOrder.order_code },
                            {
                                label: 'Tanggal',
                                value: `${formatDate(receiptOrder.created_at)}, ${formatTime(receiptOrder.created_at)}`,
                            },
                            {
                                label: 'Pelanggan',
                                value: receiptOrder.customer_name ?? sessionName ?? '-',
                            },
                            {
                                label: 'Pembayaran',
                                value: METHOD_LABEL[receiptOrder.payment_method] ?? '-',
                            },
                        ].map((row) => (
                            <div className="receipt-row" key={row.label}>
                                <span className="receipt-row__label">{row.label}</span>
                                <span className="receipt-row__value">{row.value}</span>
                            </div>
                        ))}
                    </div>

                    <div className="receipt__divider" />

                    <div className="receipt__items">
                        <div className="receipt-row" aria-hidden="true">
                            <span className="receipt-row__label">ITEM</span>
                            <span className="receipt-row__label">QTY · HARGA</span>
                        </div>
                        {(receiptOrder.items ?? []).map((item, index) => (
                            <div className="receipt-item" key={`${item.name}-${index}`}>
                                <div className="receipt-item__line">
                                    <span className="receipt-item__name">{item.name}</span>
                                    <span className="receipt-item__subtotal">
                                        <MoneyText value={item.subtotal} />
                                    </span>
                                </div>
                                <div className="receipt-item__meta">{item.quantity}×</div>
                            </div>
                        ))}
                    </div>

                    <div className="receipt__divider" />

                    <div className="receipt-row" data-muted="true">
                        <span className="receipt-row__label">Subtotal</span>
                        <span className="receipt-row__value">
                            <MoneyText value={receiptOrder.total_amount} />
                        </span>
                    </div>

                    <div className="summary__total receipt-modal__total">
                        <span>Total</span>
                        <MoneyText value={receiptOrder.total_amount} />
                    </div>

                    <p className="receipt-modal__thanks">
                        Terima kasih sudah memesan!
                    </p>
                </Modal>
            )}
        </CustomerLayout>
    );
}
