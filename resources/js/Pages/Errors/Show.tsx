import { WHITE, GRAY_50, INK_DARK, GRAY_600, GRAY_200, GRAY_900 } from '@/theme';

interface ErrorAction {
    label: string;
    href: string;
    primary: boolean;
}

interface ErrorPageProps {
    status?: number;
    title?: string;
    description?: string;
    actions?: ErrorAction[];
}

/**
 * Halaman error web yang datanya berasal dari App\Support\ErrorPage.
 *
 * Komponen ini sengaja tidak memakai CustomerLayout/CashierLayout agar tetap
 * mandiri dan tidak berbenturan dengan area layout lain. Tampilan selalu
 * netral; area pengguna hanya memengaruhi aksi dari server (status, title,
 * description, actions).
 */
export default function ErrorPage({
    status = 500,
    title = 'Terjadi Kesalahan',
    description = 'Terjadi kesalahan yang tidak terduga.',
    actions = [],
}: ErrorPageProps) {
    return (
        <main
            style={{
                display: 'flex',
                flexDirection: 'column',
                alignItems: 'center',
                justifyContent: 'center',
                minHeight: '100vh',
                backgroundColor: GRAY_50,
                fontFamily: 'Inter, system-ui, sans-serif',
                padding: 24,
                textAlign: 'center',
            }}
        >
            <p
                style={{
                    fontSize: 13,
                    fontWeight: 600,
                    letterSpacing: '0.08em',
                    textTransform: 'uppercase',
                    color: GRAY_600,
                    margin: '0 0 24px',
                }}
            >
                MinePOS
            </p>

            <p
                style={{
                    fontSize: 72,
                    fontWeight: 700,
                    color: GRAY_900,
                    margin: 0,
                    lineHeight: 1,
                }}
                aria-hidden="true"
            >
                {status}
            </p>

            <h1
                style={{
                    fontSize: 22,
                    fontWeight: 600,
                    color: INK_DARK,
                    margin: '16px 0 8px',
                }}
            >
                {title}
            </h1>

            <p
                style={{
                    fontSize: 14,
                    color: GRAY_600,
                    margin: '0 0 24px',
                    maxWidth: 380,
                    lineHeight: 1.6,
                }}
            >
                {description}
            </p>

            {actions.length > 0 && (
                <nav
                    aria-label="Pilihan tindakan"
                    style={{ display: 'flex', flexWrap: 'wrap', gap: 12, justifyContent: 'center' }}
                >
                    {actions.map((action) => (
                        <a
                            key={`${action.label}:${action.href}`}
                            href={action.href}
                            style={{
                                fontSize: 14,
                                fontWeight: 600,
                                color: action.primary ? WHITE : INK_DARK,
                                background: action.primary ? GRAY_900 : WHITE,
                                border: `1px solid ${action.primary ? GRAY_900 : GRAY_200}`,
                                borderRadius: 8,
                                padding: '10px 20px',
                                textDecoration: 'none',
                            }}
                        >
                            {action.label}
                        </a>
                    ))}
                </nav>
            )}
        </main>
    );
}
