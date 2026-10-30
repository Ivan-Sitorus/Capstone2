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
import { Button, Card, IconButton, MoneyText } from '@/Components/ui/ds';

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
                <link rel="preconnect" href="https://fonts.googleapis.com" />
                <link rel="preconnect" href="https://fonts.gstatic.com" crossOrigin="anonymous" />
                <link
                    rel="stylesheet"
                    href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap"
                />
            </Head>

            <div className="qris-page">
                <header className="page-header">
                    <IconButton
                        label="Kembali ke pilihan pembayaran"
                        size="sm"
                        onClick={() =>
                            router.visit(route('customer.payment.choose', { order: order.id }))
                        }
                    >
                        <ChevronLeft size={18} strokeWidth={2} aria-hidden="true" />
                    </IconButton>

                    <div className="page-header__text">
                        <h1 className="page-header__title">Pembayaran QRIS</h1>
                        {order.order_code && (
                            <p className="page-header__subtitle">#{order.order_code}</p>
                        )}
                    </div>
                </header>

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
                                <p className="qris-amount__merchant">{qrisName || ''}</p>
                                <p className="qris-amount__value">
                                    <MoneyText value={totalAmount} />
                                </p>
                                <p className="qris-amount__hint">
                                    Scan QR dengan aplikasi dompet digital
                                </p>
                            </div>

                            <div className="qris-divider" />

                            <div className="qris-upload">
                                <span className="qris-upload__label" id="proof-label">
                                    Upload Bukti Pembayaran (opsional)
                                </span>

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
                                                    <span className="qris-drop__title">
                                                        Pilih atau Foto Bukti Bayar
                                                    </span>
                                                    <span className="qris-drop__hint">
                                                        JPG, PNG, max 5MB
                                                    </span>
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
                            <p className="qris-actions__hint">
                                Tanpa bukti, kasir akan menerima pembayaran dengan catatan audit.
                            </p>
                        </div>
                    </>
                ) : (
                    <div className="qris-success">
                        <div className="qris-success__icon" aria-hidden="true">
                            <CheckCircle size={36} strokeWidth={1.75} />
                        </div>
                        <div>
                            <h2 className="qris-success__title">Bukti Dikirim!</h2>
                            <p className="qris-success__desc">
                                Kasir sedang memverifikasi pembayaran Anda.
                                <br />
                                Harap tunggu konfirmasi.
                            </p>
                        </div>
                        <p className="qris-success__note ds-card">
                            Pantau status di tab <strong>Riwayat</strong> untuk update dari kasir.
                        </p>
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
