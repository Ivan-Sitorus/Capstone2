/**
 * Form identitas pelanggan sebelum masuk ke menu.
 *
 * Data: props Inertia (table + shared customer) + sessionStorage.
 * Side effects: POST sinkronisasi identitas ke sesi Laravel, sessionStorage
 * cache write, Inertia navigation.
 */
import { useEffect, useRef, useState } from 'react';
import { router, Head } from '@inertiajs/react';
import { User, Phone, Check } from 'lucide-react';
import CustomerLayout from '@/Layouts/CustomerLayout';
import {
    hasServerCustomerIdentity,
    hasValidCustomerIdentity,
    isValidCustomerPhone,
    readCustomerSession,
    syncIdentityToServer,
    writeCustomerSession,
} from '@/features/customer/lib/customerSession';
import { extractApiErrorMessage } from '@/features/customer/lib/validationErrors';
import { BodyText, Button, Card, CardTitle, Input, PageTitle, SectionLabel, Subtitle } from '@/Components/ui/ds';
import type { CustomerSession } from '@/features/customer/lib/customerSession';
import type { CustomerIdentityPageProps } from '@/types/pages';

const PHONE_ERROR = 'Nomor telepon harus 10–15 digit angka, contoh 081234567890.';
const SYNC_ERROR = 'Gagal menyimpan identitas. Periksa koneksi lalu coba lagi.';

export default function Identitas({ table, customer: serverCustomer }: CustomerIdentityPageProps) {
    const [initialCache] = useState<CustomerSession | null>(() => readCustomerSession());
    const cachedForTable = table && initialCache?.tableCode === table.short_code ? initialCache : null;

    const [name, setName] = useState(cachedForTable?.name ?? '');
    const [phone, setPhone] = useState(cachedForTable?.phone ?? '');
    const [hasDiscountAccess, setHasDiscountAccess] = useState(cachedForTable?.hasDiscountAccess === true);
    const [nameError, setNameError] = useState('');
    const [phoneError, setPhoneError] = useState('');
    const [error, setError] = useState('');
    const [loading, setLoading] = useState(false);
    const autoHandledRef = useRef(false);
    const mountedRef = useRef(true);

    useEffect(() => {
        mountedRef.current = true;
        return () => {
            mountedRef.current = false;
        };
    }, []);

    /**
     * Satu kali per mount: skip bila sesi server sudah terikat ke meja ini,
     * atau sinkronkan cache meja yang sama ke sesi server lebih dulu.
     */
    useEffect(() => {
        if (!table || autoHandledRef.current) return;
        autoHandledRef.current = true;

        if (hasServerCustomerIdentity(serverCustomer) && serverCustomer.table_code === table.short_code) {
            router.visit(route('customer.menu', { meja: table.short_code }), { replace: true });
            return;
        }

        const cached = readCustomerSession();
        if (!hasValidCustomerIdentity(cached) || cached.tableCode !== table.short_code) {
            return;
        }

        const session: CustomerSession = {
            name: cached.name.trim(),
            phone: cached.phone.trim(),
            hasDiscountAccess: cached.hasDiscountAccess === true,
            tableCode: table.short_code,
            tableNumber: table.table_number ?? cached.tableNumber ?? null,
        };

        void (async () => {
            setLoading(true);
            setError('');

            try {
                await syncIdentityToServer(session);
                if (!mountedRef.current) return;

                writeCustomerSession(session);
                router.visit(route('customer.menu', { meja: table.short_code }));
            } catch (err) {
                if (!mountedRef.current) return;

                setError(extractApiErrorMessage(err, SYNC_ERROR));
                setLoading(false);
            }
        })();
    }, [table, serverCustomer]);

    async function handleSubmit(): Promise<void> {
        if (loading) return;

        const trimmedName = name.trim();
        let valid = true;

        if (!trimmedName || trimmedName.length < 2) {
            setNameError('Nama minimal 2 karakter');
            valid = false;
        } else {
            setNameError('');
        }

        const phoneClean = phone.replace(/\D/g, '');
        if (!isValidCustomerPhone(phoneClean)) {
            setPhoneError(PHONE_ERROR);
            valid = false;
        } else {
            setPhoneError('');
        }

        if (!valid || !table) return;

        const session: CustomerSession = {
            name: trimmedName,
            phone: phoneClean,
            hasDiscountAccess: hasDiscountAccess,
            tableCode: table.short_code,
            tableNumber: table.table_number ?? null,
        };

        setLoading(true);
        setError('');

        try {
            await syncIdentityToServer(session);
            writeCustomerSession(session);
            router.visit(route('customer.menu', { meja: table.short_code }));
        } catch (err) {
            setError(extractApiErrorMessage(err, SYNC_ERROR));
            setLoading(false);
        }
    }

    /* ── No table state ── */
    if (!table) {
        return (
            <CustomerLayout activeTab="menu" showBottomNav={false}>
                <Head>
                    <title>MinePOS</title>
                </Head>

                <main className="identity-page" data-variant="bare">
                    <Card className="identity-bare-card" padding="lg">
                        <PageTitle as="h1" className="identity-bare__title">
                            Scan QR Meja
                        </PageTitle>
                        <BodyText className="identity-bare__desc">
                            Silakan scan QR code yang ada di meja Anda untuk mulai memesan.
                        </BodyText>
                        <Subtitle className="identity-bare__hint">Hubungi kasir jika membutuhkan bantuan.</Subtitle>
                    </Card>
                </main>
            </CustomerLayout>
        );
    }

    /* ── Main form ── */
    return (
        <CustomerLayout activeTab="menu" showBottomNav={false}>
            <Head>
                <title>Selamat Datang - MinePOS</title>
            </Head>

            <main className="identity-page" data-variant="bare">
                <div className="identity-bare-card">
                    <Card as="section" className="identity-card" padding="none">
                        <header className="identity-intro">
                            <SectionLabel as="p" className="identity-intro__label">
                                Meja
                            </SectionLabel>
                            <PageTitle as="h1" className="identity-intro__title">
                                Meja {table.table_number}
                            </PageTitle>
                            <Subtitle className="identity-intro__subtitle">
                                Selamat datang! Lengkapi data diri untuk mulai memesan.
                            </Subtitle>
                        </header>

                        <Input
                            label="Nama"
                            type="text"
                            value={name}
                            onChange={(event) => setName(event.target.value)}
                            onKeyDown={(event) => {
                                if (event.key === 'Enter') void handleSubmit();
                            }}
                            placeholder="Masukkan nama lengkap"
                            maxLength={100}
                            autoComplete="name"
                            required
                            disabled={loading}
                            error={nameError}
                            icon={<User size={18} aria-hidden="true" />}
                        />

                        <Input
                            label="Nomor Telepon"
                            type="tel"
                            inputMode="numeric"
                            value={phone}
                            onChange={(event) => setPhone(event.target.value.replace(/[^0-9]/g, ''))}
                            onKeyDown={(event) => {
                                if (event.key === 'Enter') void handleSubmit();
                            }}
                            placeholder="0812 3456 7890"
                            maxLength={15}
                            autoComplete="tel"
                            required
                            disabled={loading}
                            error={phoneError}
                            hint="Dipakai untuk kirim struk via WhatsApp & menampilkan riwayat pesanan Anda."
                            icon={<Phone size={18} aria-hidden="true" />}
                        />

                        <label className="checkbox">
                            <input
                                type="checkbox"
                                className="visually-hidden"
                                checked={hasDiscountAccess}
                                disabled={loading}
                                onChange={(event) => setHasDiscountAccess(event.target.checked)}
                            />
                            <span className="checkbox__box" aria-hidden="true">
                                {hasDiscountAccess && <Check size={12} strokeWidth={2.5} />}
                            </span>
                            <span className="checkbox__text">
                                <CardTitle as="span" size="sm" className="checkbox__title">
                                    Punya akses diskon
                                </CardTitle>
                                <Subtitle as="span" className="checkbox__desc">
                                    Centang jika Anda memiliki akses harga diskon
                                </Subtitle>
                            </span>
                        </label>

                        {error && (
                            <div className="notice" data-tone="danger" role="alert">
                                {error}
                            </div>
                        )}

                        <div className="identity-cta">
                            <Button size="lg" block onClick={() => void handleSubmit()} disabled={loading}>
                                {loading ? 'Memproses...' : 'Masuk'}
                            </Button>
                        </div>
                    </Card>
                </div>
            </main>
        </CustomerLayout>
    );
}
