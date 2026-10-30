/**
 * Halaman "Tentang" untuk pelanggan.
 *
 * Data: props Inertia (about, cafe).
 * Side effects: none (render-only).
 */
import { Head, usePage } from '@inertiajs/react';
import { Info } from 'lucide-react';
import CustomerLayout from '@/Layouts/CustomerLayout';
import { Card } from '@/Components/ui/ds';

export default function About() {
    const { about, cafe } = usePage().props;
    const appName = about?.app_name || 'MinePOS';

    return (
        <CustomerLayout activeTab="lainnya">
            <Head title={`Tentang - ${cafe?.name || appName}`} />

            <div className="about-page">
                <div className="about-header">
                    <div className="about-header__icon" aria-hidden="true">
                        <Info size={18} />
                    </div>
                    <div>
                        <h1 className="about-header__title">Tentang</h1>
                        <p className="about-header__subtitle">{cafe?.name || appName}</p>
                    </div>
                </div>

                {(cafe?.hero_url || cafe?.logo_url) && (
                    <Card className="about-hero" padding="none">
                        {cafe?.hero_url && (
                            <img
                                src={cafe.hero_url}
                                alt=""
                                className="about-hero__image"
                            />
                        )}
                        {cafe?.logo_url && (
                            <div className="about-brand">
                                <img
                                    src={cafe.logo_url}
                                    alt={cafe?.name || appName}
                                    className="about-brand__logo"
                                />
                                <div>
                                    <div className="about-brand__name">
                                        {cafe?.name || appName}
                                    </div>
                                    {cafe?.address && (
                                        <div className="about-brand__address">{cafe.address}</div>
                                    )}
                                </div>
                            </div>
                        )}
                    </Card>
                )}

                <Card padding="lg">
                    <h2 className="about-card__title">{cafe?.name || appName}</h2>
                    <p className="about-card__text">{about?.description || ''}</p>
                </Card>

                <Card padding="lg">
                    <div className="about-meta">
                        <div className="about-row">
                            <span className="about-row__label">Versi</span>
                            <span className="about-row__value">{about?.version || '-'}</span>
                        </div>
                        <div className="about-row">
                            <span className="about-row__label">Pengembang</span>
                            <span className="about-row__value">{about?.developer || '-'}</span>
                        </div>
                    </div>

                    {(about?.contacts?.length ?? 0) > 0 && (
                        <div className="about-contacts">
                            {about.contacts.map((contact) => (
                                <a
                                    key={contact.label}
                                    href={contact.href || undefined}
                                    className="about-contact"
                                >
                                    <span className="about-contact__label">{contact.label}</span>
                                    <span className="about-contact__value">{contact.value}</span>
                                </a>
                            ))}
                        </div>
                    )}
                </Card>
            </div>
        </CustomerLayout>
    );
}
