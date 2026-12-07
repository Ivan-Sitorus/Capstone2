/**
 * Profil kasir dan aksi logout.
 *
 * Data: props Inertia (user).
 * Side effects: POST logout.
 */
import { router, Head } from '@inertiajs/react';
import { User, LogOut } from 'lucide-react';
import { formatDate } from '@/helpers';
import type { UserRole } from '@/types/shared';
import type { CashierProfilePageProps } from '@/types/pages';

const ROLE_LABELS: Record<UserRole, string> = {
    cashier: 'Kasir',
    admin: 'Admin',
    customer: 'Pelanggan',
};

export default function Profil({ user }: CashierProfilePageProps) {
    function handleLogout() {
        router.post(route('logout'));
    }

    const roleLabel = ROLE_LABELS[user.role] ?? user.role;

    const fields = [
        { label: 'Nama Lengkap', value: user.name },
        { label: 'Email', value: user.email },
        { label: 'Peran / Role', value: roleLabel },
        { label: 'Terdaftar Sejak', value: formatDate(user.created_at) },
    ];

    return (
        <>
            <Head title="Profil Saya | MinePOS" />
            <div className="cashier-page">
                <div className="cashier-page__card">
                    {/* ── Page header ── */}
                    <div className="cashier-page__header">
                        <h1 className="cashier-page__title">Profil Saya</h1>
                        <p className="cashier-page__subtitle">Kelola informasi akun Anda</p>
                    </div>

                    {/* ── 2-column layout ── */}
                    <div className="profile__grid">
                        {/* ── LEFT: Avatar card ── */}
                        <div className="profile__card">
                            <div className="profile__avatar" aria-hidden="true">
                                <User size={44} />
                            </div>

                            <div className="profile__identity">
                                <div className="profile__name">{user.name}</div>
                                <span className="profile__role">{roleLabel}</span>
                            </div>

                            <button
                                type="button"
                                onClick={handleLogout}
                                className="profile__logout cashier-btn"
                                data-variant="danger"
                            >
                                <LogOut size={16} aria-hidden="true" />
                                Keluar dari Akun
                            </button>
                        </div>

                        {/* ── RIGHT: Info card ── */}
                        <div className="profile__info">
                            <div className="profile__info-head">Informasi Akun</div>

                            <div className="profile__fields">
                                {fields.map((field) => (
                                    <div key={field.label}>
                                        <span className="profile__label">{field.label}</span>
                                        <div className="profile__value">{field.value}</div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </>
    );
}
