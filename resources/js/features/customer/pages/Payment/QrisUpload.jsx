/**
 * Halaman unggah bukti QRIS pelanggan.
 *
 * Data: props Inertia (order, qrisImage, qrisName, totalAmount).
 * Side effects: POST multipart bukti QRIS, cart store clear, Inertia navigation.
 */
import { useState } from 'react';
import { router, Head } from '@inertiajs/react';
import axios from 'axios';
import { ChevronLeft, Camera, Send, CheckCircle } from 'lucide-react';
import CustomerLayout from '@/Layouts/CustomerLayout';
import useCart from '@/features/customer/hooks/useCart';
import {
    BodyText,
    Button,
    Card,
    CardTitle,
    IconButton,
    MoneyText,
    PageHeader,
    PageTitle,
    Subtitle,
} from '@/Components/ui/ds';

export default function QrisUpload({ order, qrisImage, qrisName, totalAmount, rejectedMessage }) {
    const [file, setFile] = useState(null);
    const [preview, setPreview] = useState(null);
    const [uploading, setUploading] = useState(false);
    const [error, setError] = useState(rejectedMessage ?? '');
    const [uploaded, setUploaded] = useState(false);
    const { clearCart } = useCart();

    function handleFileChange(event) {
        const selected = event.target.files[0];
        if (!selected) return;

        if (!['image/jpeg', 'image/png', 'image/jpg', 'image/webp'].includes(selected.type)) {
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
        reader.onload = (loadEvent) => setPreview(loadEvent.target.result);
        reader.readAsDataURL(selected);
    }

    async function handleUpload() {
        if (!file || uploading) return;
        setUploading(true);
        setError('');
        const formData = new FormData();
        formData.append('proof', file);
        try {
            await axios.post(route('customer.payment.qris-proof', { order: order.id }), formData, {
                headers: { 'Content-Type': 'multipart/form-data' },
            });
            clearCart();
            setUploaded(true);
        } catch (err) {
            setError(err.response?.data?.message ?? 'Upload gagal. Coba lagi.');
        } finally {
            setUploading(false);
        }
    }

    return (
        <CustomerLayout activeTab="cart">
            <Head>
                <title>Pembayaran QRIS - MinePOS</title>
            </Head>

            <div className="qris-page">
                <PageHeader
                    title="Pembayaran QRIS"
                    subtitle={order.order_code || undefined}
                    leading={
                        <IconButton
                            label="Kembali ke pilihan pembayaran"
                            size="sm"
                            onClick={() =>
                                router.visit(route('customer.payment.choose', { order: order.id }))
                            }
                        >
                            <ChevronLeft size={18} strokeWidth={2} aria-hidden="true" />
                        </IconButton>
                    }
                />

                {!uploaded ? (
                    <>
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
                                    <MoneyText
                                        className="type-price--strong"
                                        value={totalAmount}
                                    />
                                </p>
                                <Subtitle className="qris-amount__hint">
                                    Scan QR dengan aplikasi dompet digital
                                </Subtitle>
                            </div>

                            <div className="qris-divider" />

                            <div className="qris-upload">
                                <CardTitle as="span" className="qris-upload__label" id="proof-label">
                                    Upload Bukti Pembayaran (opsional)
                                </CardTitle>

                                <label htmlFor="proof-upload" aria-labelledby="proof-label">
                                    <div
                                        className="qris-drop"
                                        data-has-file={file ? 'true' : 'false'}
                                    >
                                        {preview ? (
                                            <img
                                                src={preview}
                                                alt="Pratinjau bukti pembayaran"
                                                className="qris-drop__preview"
                                            />
                                        ) : (
                                            <>
                                                <span className="qris-drop__icon">
                                                    <Camera
                                                        size={18}
                                                        strokeWidth={1.5}
                                                        aria-hidden="true"
                                                    />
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
                            <Button
                                size="lg"
                                block
                                onClick={handleUpload}
                                disabled={!file || uploading}
                            >
                                <Send size={17} aria-hidden="true" />
                                {uploading ? 'Mengupload...' : 'Kirim Bukti Pembayaran'}
                            </Button>
                            <Button
                                variant="secondary"
                                block
                                onClick={() =>
                                    router.visit(route('customer.order.status', { order: order.id }))
                                }
                                disabled={uploading}
                            >
                                Lewati unggah bukti
                            </Button>
                            <Subtitle className="qris-actions__hint">
                                Tanpa bukti, kasir akan menerima pembayaran dengan catatan audit.
                            </Subtitle>
                        </div>
                    </>
                ) : (
                    <div className="qris-success">
                        <div className="qris-success__icon" aria-hidden="true">
                            <CheckCircle size={36} strokeWidth={1.75} />
                        </div>
                        <div>
                            <PageTitle as="h2" className="qris-success__title">
                                Bukti Dikirim!
                            </PageTitle>
                            <BodyText className="qris-success__desc">
                                Kasir sedang memverifikasi pembayaran Anda.
                                <br />
                                Harap tunggu konfirmasi.
                            </BodyText>
                        </div>
                        <BodyText className="qris-success__note ds-card">
                            Pantau status di tab <strong>Riwayat</strong> untuk update dari kasir.
                        </BodyText>
                        <Button
                            size="lg"
                            block
                            onClick={() => router.visit(route('customer.history'))}
                        >
                            Cek Status Pesanan
                        </Button>
                    </div>
                )}
            </div>
        </CustomerLayout>
    );
}
