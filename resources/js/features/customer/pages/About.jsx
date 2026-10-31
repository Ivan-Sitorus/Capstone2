/**
 * Halaman "Tentang" untuk pelanggan.
 *
 * Data: props Inertia (about, cafe).
 * Side effects: none (render-only).
 */
import { Head, usePage } from '@inertiajs/react';
import CustomerLayout from '@/Layouts/CustomerLayout';
import { BodyText, Card, CardTitle, PageHeader, Subtitle } from '@/Components/ui/ds';

export default function About() {
    const { about, cafe } = usePage().props;
    const appName = about?.app_name || 'MinePOS';

    return (
        <CustomerLayout activeTab="tentang">
            <Head title={`Tentang - ${cafe?.name || appName}`} />

            <div className="about-page">
                <PageHeader
                    center
                    flush
                    title="Tentang"
                    subtitle={cafe?.name || appName}
                />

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
                                    <CardTitle as="div" className="about-brand__name">
                                        {cafe?.name || appName}
                                    </CardTitle>
                                    {cafe?.address && (
                                        <Subtitle className="about-brand__address">{cafe.address}</Subtitle>
                                    )}
                                </div>
                            </div>
                        )}
                    </Card>
                )}

                <Card padding="lg">
                    <CardTitle as="h2" className="about-card__title">
                        {cafe?.name || appName}
                    </CardTitle>
                    <BodyText className="about-card__text">{about?.description || ''}</BodyText>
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
