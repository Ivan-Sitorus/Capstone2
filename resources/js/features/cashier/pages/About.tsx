/**
 * Halaman "Tentang Aplikasi" untuk area kasir.
 *
 * Data: props Inertia (about, cafe).
 * Side effects: none (render-only).
 */
import { Head, usePage } from '@inertiajs/react';
import { Info, Mail, Phone, Globe, Code2, Tag } from 'lucide-react';
import { WHITE, SLATE_50, SLATE_200, SLATE_500, SLATE_900, BLUE, BLUE_50 } from '@/theme';

export default function About() {
    const { about, cafe } = usePage().props;
    const appName = about?.app_name || 'MinePOS';

    return (
        <>
            <Head title={`Tentang Aplikasi | ${cafe?.name || appName}`} />

            <div style={{ flex: 1, overflowY: 'auto', padding: 32, background: SLATE_50 }}>
                <div style={{ maxWidth: 820 }}>
                    <div style={{ marginBottom: 24 }}>
                        <h1
                            style={{
                                fontSize: 26,
                                fontWeight: 700,
                                color: SLATE_900,
                                margin: '0 0 4px',
                                letterSpacing: '-0.5px',
                            }}
                        >
                            Tentang Aplikasi
                        </h1>
                        <p style={{ fontSize: 14, color: SLATE_500, margin: 0 }}>
                            Informasi aplikasi dan deskripsi dari pemilik cafe.
                        </p>
                    </div>

                    <div
                        style={{
                            background: WHITE,
                            borderRadius: 12,
                            padding: 24,
                            border: `1px solid ${SLATE_200}`,
                            boxShadow: '0 2px 8px rgba(15,23,42,0.03)',
                            marginBottom: 16,
                        }}
                    >
                        <div style={{ display: 'flex', alignItems: 'center', gap: 10, marginBottom: 16 }}>
                            <div
                                style={{
                                    width: 36,
                                    height: 36,
                                    borderRadius: 10,
                                    background: BLUE_50,
                                    color: BLUE,
                                    display: 'flex',
                                    alignItems: 'center',
                                    justifyContent: 'center',
                                }}
                            >
                                <Info size={18} />
                            </div>
                            <h2 style={{ fontSize: 16, fontWeight: 600, color: SLATE_900, margin: 0 }}>
                                {cafe?.name || appName}
                            </h2>
                        </div>

                        <p
                            style={{
                                fontSize: 14,
                                lineHeight: 1.75,
                                color: SLATE_900,
                                whiteSpace: 'pre-line',
                                margin: 0,
                            }}
                        >
                            {about?.description || ''}
                        </p>
                    </div>

                    <div
                        style={{
                            background: WHITE,
                            borderRadius: 12,
                            padding: 24,
                            border: `1px solid ${SLATE_200}`,
                            boxShadow: '0 2px 8px rgba(15,23,42,0.03)',
                        }}
                    >
                        <h2 style={{ fontSize: 15, fontWeight: 600, color: SLATE_900, margin: '0 0 16px' }}>
                            Informasi Aplikasi
                        </h2>

                        <div
                            style={{
                                display: 'grid',
                                gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))',
                                gap: 16,
                            }}
                        >
                            <div style={{ display: 'flex', gap: 10, alignItems: 'flex-start' }}>
                                <Tag size={16} style={{ color: SLATE_500, marginTop: 2, flexShrink: 0 }} />
                                <div>
                                    <div style={{ fontSize: 12, color: SLATE_500 }}>Versi</div>
                                    <div style={{ fontSize: 14, fontWeight: 600, color: SLATE_900 }}>
                                        {about?.version || '-'}
                                    </div>
                                </div>
                            </div>

                            <div style={{ display: 'flex', gap: 10, alignItems: 'flex-start' }}>
                                <Code2 size={16} style={{ color: SLATE_500, marginTop: 2, flexShrink: 0 }} />
                                <div>
                                    <div style={{ fontSize: 12, color: SLATE_500 }}>Pengembang</div>
                                    <div style={{ fontSize: 14, fontWeight: 600, color: SLATE_900 }}>
                                        {about?.developer || '-'}
                                    </div>
                                </div>
                            </div>
                        </div>

                        {(about?.contacts?.length ?? 0) > 0 && (
                            <div
                                style={{
                                    marginTop: 20,
                                    paddingTop: 16,
                                    borderTop: `1px solid ${SLATE_200}`,
                                    display: 'flex',
                                    flexDirection: 'column',
                                    gap: 10,
                                }}
                            >
                                {about.contacts.map((contact) => {
                                    const Icon =
                                        contact.label === 'Email' ? Mail : contact.label === 'Website' ? Globe : Phone;

                                    return (
                                        <a
                                            key={contact.label}
                                            href={contact.href || undefined}
                                            style={{
                                                display: 'flex',
                                                alignItems: 'center',
                                                gap: 8,
                                                fontSize: 13,
                                                color: BLUE,
                                                textDecoration: 'none',
                                            }}
                                        >
                                            <Icon size={15} />
                                            <span style={{ color: SLATE_500 }}>{contact.label}:</span>
                                            <span style={{ fontWeight: 500 }}>{contact.value}</span>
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
