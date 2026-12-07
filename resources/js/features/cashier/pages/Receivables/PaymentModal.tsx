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
import { BLUE, RED, SLATE_100, SLATE_200, SLATE_500, SLATE_700, SLATE_900, WHITE } from '@/theme';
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
        <div
            style={{
                position: 'fixed',
                inset: 0,
                zIndex: 400,
                background: 'rgba(15,23,42,0.45)',
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'center',
                padding: 16,
            }}
        >
            <form
                onSubmit={submit}
                style={{
                    width: '100%',
                    maxWidth: 440,
                    background: WHITE,
                    borderRadius: 18,
                    boxShadow: '0 16px 48px rgba(15,23,42,0.20)',
                    overflow: 'hidden',
                }}
            >
                <div
                    style={{
                        display: 'flex',
                        justifyContent: 'space-between',
                        alignItems: 'center',
                        padding: '18px 22px',
                        borderBottom: `1px solid ${SLATE_200}`,
                    }}
                >
                    <div>
                        <div
                            style={{
                                fontSize: 17,
                                fontWeight: 700,
                                color: SLATE_900,
                                fontFamily: '"DM Sans", system-ui',
                            }}
                        >
                            Catat Pembayaran
                        </div>
                        <div style={{ fontSize: 12, color: SLATE_500, fontFamily: 'Outfit, system-ui' }}>
                            {order.order_code} · Sisa {formatRupiah(order.remaining_amount)}
                        </div>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        aria-label="Tutup"
                        style={{
                            width: 32,
                            height: 32,
                            borderRadius: 8,
                            border: 'none',
                            background: SLATE_100,
                            cursor: 'pointer',
                            display: 'flex',
                            alignItems: 'center',
                            justifyContent: 'center',
                            color: SLATE_500,
                        }}
                    >
                        <X size={16} />
                    </button>
                </div>

                <div style={{ padding: '18px 22px', display: 'flex', flexDirection: 'column', gap: 14 }}>
                    <label style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
                        <span
                            style={{ fontSize: 12, fontWeight: 600, color: SLATE_700, fontFamily: 'Outfit, system-ui' }}
                        >
                            Jumlah (Rp)
                        </span>
                        <CurrencyInput
                            value={form.data.amount}
                            onChange={(amount) => {
                                form.setData('amount', amount);
                                if (form.errors.amount) form.clearErrors('amount');
                            }}
                            aria-invalid={form.errors.amount ? 'true' : undefined}
                            style={{
                                height: 42,
                                borderRadius: 10,
                                border: `1px solid ${form.errors.amount ? RED : SLATE_200}`,
                                padding: '0 12px',
                                fontSize: 14,
                                color: SLATE_900,
                                outline: 'none',
                            }}
                        />
                        {form.errors.amount && <span style={{ fontSize: 12, color: RED }}>{form.errors.amount}</span>}
                    </label>

                    <label style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
                        <span
                            style={{ fontSize: 12, fontWeight: 600, color: SLATE_700, fontFamily: 'Outfit, system-ui' }}
                        >
                            Metode
                        </span>
                        <select
                            value={form.data.payment_method}
                            onChange={(event) => form.setData('payment_method', toPaymentMethod(event.target.value))}
                            style={{
                                height: 42,
                                borderRadius: 10,
                                border: `1px solid ${SLATE_200}`,
                                padding: '0 12px',
                                fontSize: 14,
                                color: SLATE_900,
                                background: WHITE,
                            }}
                        >
                            <option value="cash">Tunai</option>
                            <option value="qris">QRIS</option>
                            <option value="transfer">Transfer</option>
                        </select>
                    </label>

                    <label style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
                        <span
                            style={{ fontSize: 12, fontWeight: 600, color: SLATE_700, fontFamily: 'Outfit, system-ui' }}
                        >
                            Tanggal Bayar
                        </span>
                        <input
                            type="date"
                            value={form.data.payment_date}
                            onChange={(event) => form.setData('payment_date', event.target.value)}
                            style={{
                                height: 42,
                                borderRadius: 10,
                                border: `1px solid ${SLATE_200}`,
                                padding: '0 12px',
                                fontSize: 14,
                                color: SLATE_900,
                            }}
                        />
                    </label>

                    <label style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
                        <span
                            style={{ fontSize: 12, fontWeight: 600, color: SLATE_700, fontFamily: 'Outfit, system-ui' }}
                        >
                            Catatan (opsional)
                        </span>
                        <input
                            type="text"
                            maxLength={255}
                            value={form.data.note}
                            onChange={(event) => form.setData('note', event.target.value)}
                            placeholder="Mis. dibayar sebagian"
                            style={{
                                height: 42,
                                borderRadius: 10,
                                border: `1px solid ${SLATE_200}`,
                                padding: '0 12px',
                                fontSize: 14,
                                color: SLATE_900,
                            }}
                        />
                    </label>
                </div>

                <div style={{ display: 'flex', gap: 10, padding: '0 22px 20px' }}>
                    <button
                        type="button"
                        onClick={onClose}
                        disabled={form.processing}
                        style={{
                            flex: 1,
                            height: 42,
                            borderRadius: 10,
                            border: 'none',
                            background: SLATE_100,
                            color: SLATE_700,
                            fontWeight: 600,
                            cursor: 'pointer',
                        }}
                    >
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={form.processing}
                        style={{
                            flex: 1,
                            height: 42,
                            borderRadius: 10,
                            border: 'none',
                            background: BLUE,
                            color: WHITE,
                            fontWeight: 700,
                            cursor: form.processing ? 'not-allowed' : 'pointer',
                        }}
                    >
                        {form.processing ? 'Menyimpan...' : 'Simpan Pembayaran'}
                    </button>
                </div>
            </form>
        </div>
    );
}
