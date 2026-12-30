/**
 * Halaman unggah bukti QRIS pelanggan.
 *
 * Data: props Inertia (order, qrisImage, qrisName, totalAmount,
 * rejectedMessage). `order.status` menentukan alur: draft boleh upload bukti
 * (mengubah draft menjadi submitted di backend) atau melewati upload lewat
 * qris-init; status non-draft hanya upload ulang atau langsung ke struk.
 * Side effects: POST multipart bukti QRIS atau qris-init, Inertia navigation
 * ke struk pesanan atau kembali ke pilihan pembayaran.
 */
import { useState } from 'react';
import type { ChangeEvent } from 'react';
import { router, Head } from '@inertiajs/react';
import axios from 'axios';
import { ChevronLeft, Camera, Send } from 'lucide-react';
import CustomerLayout from '@/Layouts/CustomerLayout';
import { extractApiErrorMessage } from '@/features/customer/lib/validationErrors';
import { Button, Card, CardTitle, IconButton, MoneyText, PageHeader, Subtitle } from '@/Components/ui/ds';
import type { QrisProofResponse } from '@/types/api';
import type { CustomerQrisUploadPageProps } from '@/types/pages';

const ALLOWED_IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/jpg', 'image/webp'];

export default function QrisUpload({
    order,
    qrisImage,
    qrisName,
    totalAmount,
    rejectedMessage,
}: CustomerQrisUploadPageProps) {
    const isDraft = order.status === 'draft';
    const [file, setFile] = useState<File | null>(null);
    const [preview, setPreview] = useState<string | null>(null);
    const [uploading, setUploading] = useState(false);
    const [skipping, setSkipping] = useState(false);
    const [error, setError] = useState<string>(rejectedMessage ?? '');
    const busy = uploading || skipping;

    function handleFileChange(event: ChangeEvent<HTMLInputElement>): void {
        const selected = event.target.files?.[0];
        if (!selected) return;

        if (!ALLOWED_IMAGE_TYPES.includes(selected.type)) {
            setError('File harus berupa gambar (JPG atau PNG)');
            return;
        }
        if (selected.size > 5 * 1024 * 1024) {
            setError('Ukuran file maksimal 5MB');
            return;
        }

        setError('');
        setFile(selected);
        const reader = new FileReader();
        reader.onload = (loadEvent) => {
            const result = loadEvent.target?.result;
            if (typeof result === 'string') setPreview(result);
        };
        reader.readAsDataURL(selected);
    }

    async function handleUpload(): Promise<void> {
        if (!file || busy) return;
        setUploading(true);
        setError('');
        const formData = new FormData();
        formData.append('proof', file);
        try {
            await axios.post<QrisProofResponse>(
                route('customer.payment.qris-proof', { order: order.public_id }),
                formData,
                {
                    headers: { 'Content-Type': 'multipart/form-data' },
                },
            );
            router.visit(route('order.show', { order: order.public_id }));
        } catch (err) {
            setError(extractApiErrorMessage(err, 'Upload gagal. Coba lagi.'));
            // Uploading hanya di-reset saat gagal; selama navigasi Inertia
            // berjalan kontrol tetap nonaktif agar bukti tidak terkirim ganda.
            setUploading(false);
        }
    }

    async function handleSkip(): Promise<void> {
        if (busy) return;
        setSkipping(true);
        setError('');
        try {
            if (isDraft) {
                await axios.post(route('customer.payment.qris-init', { order: order.public_id }));
            }
            router.visit(route('order.show', { order: order.public_id }));
        } catch (err) {
            setError(extractApiErrorMessage(err, 'Gagal melewati upload. Coba lagi.'));
            // Skipping hanya di-reset saat gagal; selama navigasi Inertia
            // berjalan kontrol tetap nonaktif agar aksi tidak terkirim ganda.
            setSkipping(false);
        }
    }

    function handleBack(): void {
        if (busy) return;
        router.visit(
            isDraft
                ? route('customer.payment.choose', { order: order.public_id })
                : route('order.show', { order: order.public_id }),
        );
    }

    return (
        <CustomerLayout activeTab="cart">
            <Head>
                <title>Pembayaran QRIS - MinePOS</title>
            </Head>

            <div className="qris-page">
                <PageHeader
                    title="Pembayaran QRIS"
                    leading={
                        <IconButton
                            label={isDraft ? 'Kembali ke pilihan pembayaran' : 'Kembali ke halaman pesanan'}
                            size="sm"
                            onClick={handleBack}
                            disabled={busy}
                        >
                            <ChevronLeft size={18} strokeWidth={2} aria-hidden="true" />
                        </IconButton>
                    }
                />

                {rejectedMessage && (
                    <div className="notice qris-banner" data-tone="danger" role="alert">
                        <p className="notice__title">Bukti Ditolak Kasir</p>
                        <p className="qris-banner__text">{rejectedMessage}</p>
                    </div>
                )}

                <Card className="qris-card" padding="none">
                    <div className="qris-frame-wrap">
                        <div className="qris-frame">
                            <img
                                src={qrisImage}
                                alt="QRIS MinePOS"
                                onError={(event) => {
                                    event.currentTarget.src = '/images/logo.jpg';
                                }}
                            />
                        </div>
                    </div>

                    <div className="qris-amount">
                        <Subtitle className="qris-amount__merchant">{qrisName || ''}</Subtitle>
                        <p className="type-price type-price--xl type-price--strong qris-amount__value">
                            <MoneyText className="type-price--strong" value={totalAmount} />
                        </p>
                        <Subtitle className="qris-amount__hint">Scan QR dengan aplikasi dompet digital</Subtitle>
                    </div>

                    <div className="qris-divider" />

                    <div className="qris-upload">
                        <CardTitle as="span" className="qris-upload__label" id="proof-label">
                            Upload Bukti Pembayaran (opsional)
                        </CardTitle>

                        <label htmlFor="proof-upload" aria-labelledby="proof-label">
                            <div className="qris-drop" data-has-file={file ? 'true' : 'false'}>
                                {preview ? (
                                    <img
                                        src={preview}
                                        alt="Pratinjau bukti pembayaran"
                                        className="qris-drop__preview"
                                    />
                                ) : (
                                    <>
                                        <span className="qris-drop__icon">
                                            <Camera size={18} strokeWidth={1.5} aria-hidden="true" />
                                        </span>
                                        <span>
                                            <CardTitle as="span" size="sm" className="qris-drop__title">
                                                Pilih atau Foto Bukti Bayar
                                            </CardTitle>
                                            <Subtitle as="span" className="qris-drop__hint">
                                                JPG, PNG, max 5MB
                                            </Subtitle>
                                        </span>
                                    </>
                                )}
                            </div>
                            <input
                                id="proof-upload"
                                type="file"
                                accept="image/jpeg,image/png,image/jpg,image/webp"
                                className="visually-hidden"
                                onChange={handleFileChange}
                                capture="environment"
                            />
                        </label>

                        {error && (
                            <p className="qris-error" role="alert">
                                {error}
                            </p>
                        )}
                    </div>
                </Card>

                <div className="qris-actions">
                    <Button size="lg" block onClick={handleUpload} disabled={!file || busy}>
                        <Send size={17} aria-hidden="true" />
                        {uploading ? 'Mengupload...' : 'Kirim Bukti Pembayaran'}
                    </Button>
                    <Button variant="secondary" block onClick={handleSkip} disabled={busy}>
                        Lewati unggah bukti
                    </Button>
                    <Subtitle className="qris-actions__hint">
                        Tanpa bukti, kasir akan menerima pembayaran dengan catatan audit.
                    </Subtitle>
                </div>
            </div>
        </CustomerLayout>
    );
}
