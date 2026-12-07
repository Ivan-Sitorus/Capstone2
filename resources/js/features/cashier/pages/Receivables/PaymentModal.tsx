/**
 * Modal pembayaran piutang kasir.
 *
 * Side effects: POST pembayaran piutang, menutup modal saat sukses.
 */
import type { FormEvent } from 'react';
import { useForm } from '@inertiajs/react';
import { X } from 'lucide-react';
import CurrencyInput from '@/Components/Common/CurrencyInput';
import { formatRupiah } from '@/helpers';
import { toIdrInteger } from '@/lib/currency';
import type { Receivable, ReceivablePaymentMethod } from '@/types/models';

interface PaymentFormData {
    amount: number;
    payment_method: ReceivablePaymentMethod;
    payment_date: string;
    note: string;
}

export interface PaymentModalProps {
    order: Receivable;
    onClose: () => void;
}

function toPaymentMethod(value: string): ReceivablePaymentMethod {
    if (value === 'qris' || value === 'transfer') return value;
    return 'cash';
}

export default function PaymentModal({ order, onClose }: PaymentModalProps) {
    const form = useForm<PaymentFormData>({
        amount: toIdrInteger(order.remaining_amount),
        payment_method: 'cash',
        payment_date: new Date().toISOString().slice(0, 10),
        note: '',
    });

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const amount = toIdrInteger(form.data.amount);
        const remaining = toIdrInteger(order.remaining_amount);

        if (amount < 1 || amount > remaining) {
            form.setError('amount', amount < 1 ? 'Jumlah minimal Rp1.' : `Jumlah maksimal ${formatRupiah(remaining)}.`);
            return;
        }

        form.transform((data) => ({ ...data, amount }));
        form.post(route('kasir.receivables.pay', { order: order.public_id }), {
            preserveScroll: true,
            onSuccess: () => onClose(),
        });
    }

    return (
        <div className="cashier-modal payment-modal">
            <form onSubmit={submit} className="cashier-modal__dialog payment-modal__dialog" data-size="md">
                <div className="cashier-modal__header">
                    <div className="cashier-modal__heading">
                        <span className="cashier-modal__title">Catat Pembayaran</span>
                        <span className="cashier-modal__subtitle">
                            {order.order_code} · Sisa {formatRupiah(order.remaining_amount)}
                        </span>
                    </div>
                    <button type="button" onClick={onClose} aria-label="Tutup" className="cashier-modal__close">
                        <X size={16} />
                    </button>
                </div>

                <div className="cashier-modal__body payment-modal__body">
                    <label className="cashier-field">
                        <span className="cashier-label">Jumlah (Rp)</span>
                        <CurrencyInput
                            className="cashier-input"
                            value={form.data.amount}
                            onChange={(amount) => {
                                form.setData('amount', amount);
                                if (form.errors.amount) form.clearErrors('amount');
                            }}
                            aria-invalid={form.errors.amount ? 'true' : undefined}
                        />
                        {form.errors.amount && <span className="cashier-error">{form.errors.amount}</span>}
                    </label>

                    <label className="cashier-field">
                        <span className="cashier-label">Metode</span>
                        <select
                            className="cashier-select"
                            value={form.data.payment_method}
                            onChange={(event) => form.setData('payment_method', toPaymentMethod(event.target.value))}
                        >
                            <option value="cash">Tunai</option>
                            <option value="qris">QRIS</option>
                            <option value="transfer">Transfer</option>
                        </select>
                    </label>

                    <label className="cashier-field">
                        <span className="cashier-label">Tanggal Bayar</span>
                        <input
                            type="date"
                            className="cashier-input"
                            value={form.data.payment_date}
                            onChange={(event) => form.setData('payment_date', event.target.value)}
                        />
                    </label>

                    <label className="cashier-field">
                        <span className="cashier-label">Catatan (opsional)</span>
                        <input
                            type="text"
                            className="cashier-input"
                            maxLength={255}
                            value={form.data.note}
                            onChange={(event) => form.setData('note', event.target.value)}
                            placeholder="Mis. dibayar sebagian"
                        />
                    </label>
                </div>

                <div className="cashier-modal__footer">
                    <button
                        type="button"
                        onClick={onClose}
                        disabled={form.processing}
                        className="cashier-btn"
                        data-variant="secondary"
                    >
                        Batal
                    </button>
                    <button type="submit" disabled={form.processing} className="cashier-btn">
                        {form.processing ? 'Menyimpan...' : 'Simpan Pembayaran'}
                    </button>
                </div>
            </form>
        </div>
    );
}
