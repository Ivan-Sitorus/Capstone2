/**
 * Modal untuk membuat tautan WhatsApp struk pesanan.
 *
 * Side effects: POST WhatsApp link, open a new browser tab.
 */
import { useState } from 'react';
import type { ChangeEvent } from 'react';
import axios, { isAxiosError } from 'axios';
import { Send } from 'lucide-react';
import Modal from '@/Components/ui/ds/Modal';
import { formatRupiah } from '@/helpers';
import type { ApiError, WhatsAppLinkResponse } from '@/types/api';
import type { CashierOrderDetail } from '@/types/pages';

export interface WhatsAppShareModalProps {
    isOpen: boolean;
    onClose: () => void;
    order: CashierOrderDetail | null;
    onSkip: () => void;
}

export default function WhatsAppShareModal({ isOpen, onClose, order, onSkip }: WhatsAppShareModalProps) {
    const [phone, setPhone] = useState('');
    const [sending, setSending] = useState(false);
    const [error, setError] = useState('');

    function handlePhoneChange(event: ChangeEvent<HTMLInputElement>) {
        // Buang otomatis non-digit
        const value = event.target.value.replace(/\D/g, '');
        setPhone(value);
        if (error) setError('');
    }

    async function handleSend() {
        if (!order) return;
        if (!phone.trim()) {
            setError('Nomor WhatsApp tidak boleh kosong');
            return;
        }
        setSending(true);
        setError('');
        try {
            const { data } = await axios.post<WhatsAppLinkResponse>(
                route('kasir.order.whatsapp-link', { order: order.public_id }),
                { phone },
            );
            window.open(data.wa_link, '_blank');
            onClose();
        } catch (err) {
            setError(
                isAxiosError<ApiError>(err)
                    ? err.response?.data?.message || 'Gagal membuat tautan WhatsApp'
                    : 'Gagal membuat tautan WhatsApp',
            );
        } finally {
            setSending(false);
        }
    }

    function handleSkip() {
        onSkip();
    }

    // Bangun pratinjau pesan sederhana dari data pesanan
    const items = order?.items ?? [];
    const itemSummary = items
        .slice(0, 2)
        .map((item) => `${item.quantity}x ${item.name}`)
        .join(', ');
    const previewMessage = itemSummary
        ? `Pesanan: ${itemSummary}${items.length > 2 ? ` dan ${items.length - 2} item lainnya` : ''}\n\nStruk Belanja di MinePOS total ${formatRupiah(order?.total_amount ?? 0)}.`
        : `Struk Belanja di MinePOS total ${formatRupiah(order?.total_amount ?? 0)}.`;

    return (
        <Modal open={isOpen} onClose={onClose} title="Kirim Struk via WhatsApp">
            <div className="wa-share">
                {/* Input telepon dengan prefiks +62 */}
                <div>
                    <label className="wa-share__label" htmlFor="wa-share-phone">
                        Nomor WhatsApp Pelanggan
                    </label>
                    <div className="wa-share__row">
                        <span className="wa-share__prefix">+62</span>
                        <input
                            id="wa-share-phone"
                            type="tel"
                            inputMode="numeric"
                            value={phone}
                            onChange={handlePhoneChange}
                            placeholder="81234567890"
                            className="cashier-input wa-share__input"
                        />
                    </div>
                    {error && (
                        <p className="wa-share__error" role="alert">
                            <span aria-hidden="true">⚠</span> {error}
                        </p>
                    )}
                </div>

                {/* Pratinjau pesan tidak dapat diedit */}
                <div>
                    <span className="wa-share__label">Pesan yang akan dikirim</span>
                    <div className="wa-share__preview">{previewMessage}</div>
                </div>

                {/* Tombol aksi */}
                <div className="wa-share__actions">
                    <button
                        type="button"
                        onClick={handleSend}
                        disabled={sending}
                        className="cashier-btn"
                        data-block="true"
                        data-size="lg"
                    >
                        <Send size={16} aria-hidden="true" />
                        {sending ? 'Memproses...' : 'Kirim via WhatsApp'}
                    </button>
                    <button
                        type="button"
                        onClick={handleSkip}
                        disabled={sending}
                        className="cashier-btn"
                        data-variant="secondary"
                        data-block="true"
                        data-size="lg"
                    >
                        Lewati
                    </button>
                </div>
            </div>
        </Modal>
    );
}
