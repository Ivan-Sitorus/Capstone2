/**
 * Halaman "Tentang Aplikasi" untuk area kasir.
 *
 * Data: props Inertia (about, cafe).
 * Side effects: none (render-only).
 */
import { Head, usePage } from '@inertiajs/react';
import { Info, Mail, Phone, Globe, Code2, Tag } from 'lucide-react';

export default function About() {
    const { about, cafe } = usePage().props;
    const appName = about?.app_name || 'MinePOS';

    return (
        <>
            <Head title={`Tentang Aplikasi | ${cafe?.name || appName}`} />

            <div className="cashier-page">
                <div className="cashier-page__prose">
                    <div className="cashier-page__header">
                        <h1 className="cashier-page__title">Tentang Aplikasi</h1>
                        <p className="cashier-page__subtitle">Informasi aplikasi dan deskripsi dari pemilik cafe.</p>
                    </div>

                    <div className="about-card">
                        <div className="about-card__head">
                            <div className="about-card__icon">
                                <Info size={18} />
                            </div>
                            <h2 className="about-card__name">{cafe?.name || appName}</h2>
                        </div>

                        <p className="about-card__desc">{about?.description || ''}</p>
                    </div>

                    <div className="about-card">
                        <h2 className="about-card__title">Informasi Aplikasi</h2>

                        <div className="about-card__grid">
                            <div className="about-meta">
                                <Tag size={16} className="about-meta__icon" />
                                <div>
                                    <div className="about-meta__label">Versi</div>
                                    <div className="about-meta__value">{about?.version || '-'}</div>
                                </div>
                            </div>

                            <div className="about-meta">
                                <Code2 size={16} className="about-meta__icon" />
                                <div>
                                    <div className="about-meta__label">Pengembang</div>
                                    <div className="about-meta__value">{about?.developer || '-'}</div>
                                </div>
                            </div>
                        </div>

                        {(about?.contacts?.length ?? 0) > 0 && (
                            <div className="about-card__contacts">
                                {about.contacts.map((contact) => {
                                    const Icon =
                                        contact.label === 'Email' ? Mail : contact.label === 'Website' ? Globe : Phone;

                                    return (
                                        <a
                                            key={contact.label}
                                            href={contact.href || undefined}
                                            className="about-contact"
                                        >
                                            <Icon size={15} />
                                            <span className="about-contact__label">{contact.label}:</span>
                                            <span className="about-contact__value">{contact.value}</span>
                                        </a>
                                    );
                                })}
                            </div>
                        )}
                    </div>
                </div>
            </div>
        </>
    );
}
