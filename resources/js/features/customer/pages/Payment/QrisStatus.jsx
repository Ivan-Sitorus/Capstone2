/**
 * Status pembayaran QRIS pelanggan dengan polling sampai diterima atau ditolak.
 *
 * Data: props Inertia (order) + poll 15 detik.
 * Side effects: Inertia polling (reload props order).
 */
import { useEffect } from 'react';
import { router, usePoll } from '@inertiajs/react';
import CustomerLayout from '@/Layouts/CustomerLayout';
import { Button, Card, MoneyText } from '@/Components/ui/ds';

export default function QrisStatus({ order }) {
    const isRejected = order.status === 'pending' && !!order.rejection_note;
    const isDone = order.status === 'completed';

    const shouldPoll = !isDone && !isRejected;
    const { start, stop } = usePoll(
        15_000,
        { only: ['order'] },
        { autoStart: false, keepAlive: false },
    );

    useEffect(() => {
        if (shouldPoll) start();
        else stop();
    }, [shouldPoll, start, stop]);

    const isWaiting = order.status === 'pending' && !order.rejection_note;
    const isConfirmed = order.status === 'processing';

    return (
        <CustomerLayout>
            <div className="qris-status">
                {isWaiting && (
                    <>
                        <div className="qris-status__emoji" aria-hidden="true">
                            ⏳
                        </div>
                        <h1 className="qris-status__title">Menunggu Verifikasi</h1>
                        <p className="qris-status__desc">
                            Bukti pembayaran QRIS sedang diverifikasi kasir.
                            <br />
                            Mohon tunggu beberapa saat.
                        </p>
                        <p className="qris-actions__hint">
                            Halaman ini otomatis update setiap 5 detik
                        </p>
                    </>
                )}

                {isConfirmed && (
                    <>
                        <div className="qris-status__emoji" aria-hidden="true">
                            ✅
                        </div>
                        <h1 className="qris-status__title">Pembayaran Dikonfirmasi!</h1>
                        <p className="qris-status__desc">
                            #{order.order_code} · <MoneyText value={order.total_amount} />
                        </p>

                        <Card className="qris-status__steps" padding="none">
                            {[
                                { label: 'Pembayaran Dikonfirmasi', done: true },
                                { label: 'Pesanan Sedang Diproses', done: true },
                            ].map((step) => (
                                <div
                                    className="qris-status__step"
                                    data-done={step.done ? 'true' : 'false'}
                                    key={step.label}
                                >
                                    <span className="qris-status__step-dot" aria-hidden="true">
                                        {step.done ? '✓' : ''}
                                    </span>
                                    <span className="qris-status__step-label">{step.label}</span>
                                </div>
                            ))}
                        </Card>
                    </>
                )}

                {isDone && (
                    <>
                        <div className="qris-status__emoji" aria-hidden="true">
                            🎉
                        </div>
                        <h1 className="qris-status__title">Pesanan Selesai!</h1>
                        <p className="qris-status__desc">
                            Silakan ambil pesanan Anda di kasir.
                        </p>
                        <div className="qris-status__actions">
                            <Button
                                size="lg"
                                block
                                onClick={() => router.visit(route('customer.menu'))}
                            >
                                Pesan Lagi
                            </Button>
                        </div>
                    </>
                )}

                {isRejected && (
                    <>
                        <div className="qris-status__emoji" aria-hidden="true">
                            ✕
                        </div>
                        <h1 className="qris-status__title">Bukti Pembayaran Ditolak</h1>

                        {order.rejection_note && (
                            <div className="notice qris-status__reject" data-tone="danger">
                                <p className="notice__title">Alasan:</p>
                                <p>{order.rejection_note}</p>
                            </div>
                        )}

                        <p className="qris-status__desc">
                            Silakan upload ulang bukti pembayaran yang valid.
                        </p>
                        <div className="qris-status__actions">
                            <Button
                                size="lg"
                                block
                                onClick={() =>
                                    router.visit(route('customer.payment.qris', { order: order.id }))
                                }
                            >
                                Upload Ulang Bukti
                            </Button>
                        </div>
                    </>
                )}
            </div>
        </CustomerLayout>
    );
}
