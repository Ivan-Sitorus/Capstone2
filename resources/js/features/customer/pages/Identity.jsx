/**
 * Form identitas pelanggan sebelum masuk ke menu.
 *
 * Data: props Inertia (table) + sessionStorage.
 * Side effects: sessionStorage write, Inertia navigation.
 */
import { useState, useEffect } from 'react';
import { router, Head } from '@inertiajs/react';
import { User, Phone, Check, MapPin } from 'lucide-react';
import CustomerLayout from '@/Layouts/CustomerLayout';
import { Button, Input } from '@/Components/ui/ds';

export default function Identitas({ table }) {
    const [name, setName] = useState('');
    const [phone, setPhone] = useState('');
    const [hasDiscountAccess, setHasDiscountAccess] = useState(false);
    const [nameError, setNameError] = useState('');
    const [phoneError, setPhoneError] = useState('');

    /* Jika sudah pernah isi identitas untuk meja ini → skip ke menu */
    useEffect(() => {
        if (!table) return;
        try {
            const saved = sessionStorage.getItem('minepos_customer');
            if (saved) {
                const data = JSON.parse(saved);
                if (data.name && data.tableCode === table.short_code) {
                    router.visit(route('customer.menu', { meja: table.short_code }));
                }
            }
        } catch (_) {
            /* data sesi rusak: biarkan pelanggan mengisi ulang */
        }
    }, [table]);

    function handleSubmit() {
        let valid = true;

        if (!name.trim() || name.trim().length < 2) {
            setNameError('Nama minimal 2 karakter');
            valid = false;
        } else {
            setNameError('');
        }

        const phoneClean = phone.replace(/\D/g, '');
        if (phoneClean && (phoneClean.length < 10 || phoneClean.length > 15)) {
            setPhoneError('Nomor telepon harus 10–15 digit angka, contoh 081234567890.');
            valid = false;
        } else {
            setPhoneError('');
        }

        if (!valid) return;

        sessionStorage.setItem(
            'minepos_customer',
            JSON.stringify({
                name: name.trim(),
                phone: phoneClean,
                hasDiscountAccess: hasDiscountAccess,
                tableCode: table?.short_code ?? null,
                tableNumber: table?.table_number ?? null,
            }),
        );

        router.visit(
            table
                ? route('customer.menu', { meja: table.short_code })
                : route('customer.menu'),
        );
    }

    /* ── No table state ── */
    if (!table) {
        return (
            <CustomerLayout activeTab="menu" showBottomNav={false}>
                <Head>
                    <title>MinePOS</title>
                    <link rel="preconnect" href="https://fonts.googleapis.com" />
                    <link rel="preconnect" href="https://fonts.gstatic.com" crossOrigin="anonymous" />
                    <link
                        rel="stylesheet"
                        href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap"
                    />
                </Head>

                <main className="identity-page" data-variant="bare">
                    <div className="identity-bare-card">
                        <div className="identity-bare__logo">
                            <img
                                src="/images/logo.jpg"
                                alt="MinePOS"
                                onError={(event) => {
                                    event.currentTarget.style.display = 'none';
                                }}
                            />
                        </div>
                        <h1 className="identity-bare__title">Scan QR Meja</h1>
                        <p className="identity-bare__desc">
                            Silakan scan QR code yang ada di meja Anda untuk mulai memesan.
                        </p>
                        <p className="identity-bare__hint">
                            Hubungi kasir jika membutuhkan bantuan.
                        </p>
                    </div>
                </main>
            </CustomerLayout>
        );
    }

    /* ── Main form ── */
    return (
        <CustomerLayout activeTab="menu" showBottomNav={false}>
            <Head>
                <title>Selamat Datang - MinePOS</title>
                <link rel="preconnect" href="https://fonts.googleapis.com" />
                <link rel="preconnect" href="https://fonts.gstatic.com" crossOrigin="anonymous" />
                <link
                    rel="stylesheet"
                    href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&display=swap"
                />
            </Head>

            <div className="identity-page">
                <header className="identity-hero">
                    <div className="identity-hero__logo">
                        <img
                            src="/images/logo.jpg"
                            alt="MinePOS"
                            onError={(event) => {
                                event.currentTarget.style.display = 'none';
                            }}
                        />
                    </div>

                    <div className="identity-hero__divider" aria-hidden="true">
                        <span className="identity-hero__line" />
                        <span className="identity-hero__dot" />
                        <span className="identity-hero__bar" />
                        <span className="identity-hero__dot" />
                        <span className="identity-hero__line" />
                    </div>
                </header>

                <main className="identity-main">
                    <div className="identity-welcome">
                        <h1 className="identity-welcome__title">Selamat Datang!</h1>
                        <div className="table-pill">
                            <MapPin size={12} aria-hidden="true" strokeWidth={2.5} />
                            <span>Meja No. {table.table_number}</span>
                        </div>
                    </div>

                    <section className="ds-card identity-card">
                        <Input
                            label="Nama"
                            type="text"
                            value={name}
                            onChange={(event) => setName(event.target.value)}
                            onKeyDown={(event) => event.key === 'Enter' && handleSubmit()}
                            placeholder="Masukkan nama lengkap"
                            maxLength={100}
                            autoComplete="name"
                            required
                            error={nameError}
                            icon={<User size={18} aria-hidden="true" />}
                        />

                        <Input
                            label="Nomor Telepon (opsional)"
                            type="tel"
                            inputMode="numeric"
                            value={phone}
                            onChange={(event) =>
                                setPhone(event.target.value.replace(/[^0-9]/g, ''))
                            }
                            onKeyDown={(event) => event.key === 'Enter' && handleSubmit()}
                            placeholder="0812 3456 7890"
                            maxLength={15}
                            autoComplete="tel"
                            error={phoneError}
                            hint="Dipakai untuk kirim struk via WhatsApp & menampilkan riwayat pesanan Anda."
                            icon={<Phone size={18} aria-hidden="true" />}
                        />

                        <label className="checkbox">
                            <input
                                type="checkbox"
                                className="visually-hidden"
                                checked={hasDiscountAccess}
                                onChange={(event) => setHasDiscountAccess(event.target.checked)}
                            />
                            <span className="checkbox__box" aria-hidden="true">
                                {hasDiscountAccess && <Check size={12} strokeWidth={2.5} />}
                            </span>
                            <span className="checkbox__text">
                                <span className="checkbox__title">Punya akses diskon</span>
                                <span className="checkbox__desc">
                                    Centang jika Anda memiliki akses harga diskon
                                </span>
                            </span>
                        </label>

                        <div className="identity-cta">
                            <Button size="lg" block onClick={handleSubmit}>
                                Masuk
                            </Button>
                        </div>
                    </section>
                </main>
            </div>
        </CustomerLayout>
    );
}
