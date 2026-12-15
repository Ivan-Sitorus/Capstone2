/**
 * Status pembayaran QRIS pelanggan dengan polling sampai diterima atau ditolak.
 *
 * Data: props Inertia (order) + poll 15 detik.
 * Side effects: Inertia polling (reload props order).
 */
import { useEffect } from 'react';
import { router, usePoll } from '@inertiajs/react';
import CustomerLayout from '@/Layouts/CustomerLayout';
import useCart from '@/features/customer/hooks/useCart';
import { reconcilePendingOrder } from '@/features/customer/lib/pendingOrder';
import { BodyText, Button, Card, MoneyText, PageTitle, Subtitle } from '@/Components/ui/ds';
import type { CustomerQrisStatusPageProps } from '@/types/pages';

export default function QrisStatus({ order }: CustomerQrisStatusPageProps) {
    const isAwaitingAcceptance = order.status === 'submitted' || order.status === 'pending';
    const isRejected = isAwaitingAcceptance && !!order.rejection_note;
    const isDone = order.status === 'completed';
    const isCancelled = order.status === 'cancelled';
    const { clearCart } = useCart();

    useEffect(() => {
        reconcilePendingOrder([order], clearCart);
    }, [order, clearCart]);

    const shouldPoll = !isDone && !isRejected && !isCancelled;
    const { start, stop } = usePoll(15_000, { only: ['order'] }, { autoStart: false, keepAlive: false });

    useEffect(() => {
        if (shouldPoll) start();
        else stop();
    }, [shouldPoll, start, stop]);

    const isWaiting = isAwaitingAcceptance && !order.rejection_note;
    const isSubmitted = order.status === 'submitted';
    const isConfirmed = order.status === 'processing';

    return (
        <CustomerLayout>
            <div className="qris-status">
                {isWaiting && (
                    <>
                        <div className="qris-status__emoji" aria-hidden="true">
                            ⏳
                        </div>
                        <PageTitle as="h1" className="qris-status__title">
                            {isSubmitted ? 'Menunggu Konfirmasi Kasir' : 'Menunggu Diproses'}
                        </PageTitle>
                        <BodyText className="qris-status__desc">
                            {isSubmitted
                                ? 'Pesanan Anda sedang menunggu konfirmasi kasir.'
                                : 'Pembayaran QRIS telah diterima kasir. Pesanan Anda segera diproses.'}
                            <br />
                            Mohon tunggu beberapa saat.
                        </BodyText>
                        <Subtitle className="qris-actions__hint">Halaman ini otomatis update setiap 15 detik</Subtitle>
                    </>
                )}

                {isConfirmed && (
                    <>
                        <div className="qris-status__emoji" aria-hidden="true">
                            ✅
                        </div>
                        <PageTitle as="h1" className="qris-status__title">
                            Pembayaran Dikonfirmasi!
                        </PageTitle>
                        <BodyText className="qris-status__desc">
                            {order.order_code} · <MoneyText value={order.total_amount} />
                        </BodyText>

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
                                    <span className="type-body qris-status__step-label">{step.label}</span>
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
                        <PageTitle as="h1" className="qris-status__title">
                            Pesanan Selesai!
                        </PageTitle>
                        <BodyText className="qris-status__desc">Silakan ambil pesanan Anda di kasir.</BodyText>
                        <div className="qris-status__actions">
                            <Button size="lg" block onClick={() => router.visit(route('customer.menu'))}>
                                Pesan Lagi
                            </Button>
                        </div>
                    </>
                )}

                {isCancelled && (
                    <>
                        <div className="qris-status__emoji" aria-hidden="true">
                            ✕
                        </div>
                        <PageTitle as="h1" className="qris-status__title">
                            Pesanan Dibatalkan
                        </PageTitle>

                        {order.rejection_note && (
                            <div className="notice qris-status__reject" data-tone="danger">
                                <p className="notice__title">Alasan:</p>
                                <p>{order.rejection_note}</p>
                            </div>
                        )}

                        <BodyText className="qris-status__desc">
                            Pesanan ini telah dibatalkan. Silakan buat pesanan baru atau periksa riwayat pesanan Anda.
                        </BodyText>
                        <div className="qris-status__actions">
                            <Button size="lg" block onClick={() => router.visit(route('customer.history'))}>
                                Kembali ke Riwayat
                            </Button>
                        </div>
                    </>
                )}

                {isRejected && (
                    <>
                        <div className="qris-status__emoji" aria-hidden="true">
                            ✕
                        </div>
                        <PageTitle as="h1" className="qris-status__title">
                            Bukti Pembayaran Ditolak
                        </PageTitle>

                        {order.rejection_note && (
                            <div className="notice qris-status__reject" data-tone="danger">
                                <p className="notice__title">Alasan:</p>
                                <p>{order.rejection_note}</p>
                            </div>
                        )}

                        <BodyText className="qris-status__desc">
                            Silakan upload ulang bukti pembayaran yang valid.
                        </BodyText>
                        <div className="qris-status__actions">
                            <Button
                                size="lg"
                                block
                                onClick={() => router.visit(route('customer.payment.qris', { order: order.public_id }))}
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
