import type { ComponentType, FormEvent, ReactNode } from 'react';
import { useForm } from '@inertiajs/react';
import { Button, Card, Input, PageTitle, Subtitle } from '@/Components/ui/ds';
import PasswordField from '@/Components/Shared/PasswordField';

export interface LoginPageProps {
    action: string;
    icon: ComponentType<{ className?: string; size?: number | string }>;
    title: ReactNode;
    subtitle: ReactNode;
    dataInterface?: string;
}

export default function LoginPage({ action, icon: Icon, title, subtitle, dataInterface }: LoginPageProps) {
    const { data, setData, post, processing, errors } = useForm({
        email: '',
        password: '',
    });

    function handleSubmit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        post(action);
    }

    return (
        <div data-interface={dataInterface} className="app-shell">
            {dataInterface !== 'cashier' && <div className="app-shell__backdrop" aria-hidden="true" />}

            <div className="app-shell__inner" data-nav="false">
                <div className="app-shell__content">
                    <main className="identity-page" data-variant="bare">
                        <div className="identity-bare-card">
                            <Card as="form" onSubmit={handleSubmit} className="identity-card" padding="none">
                                <header className="identity-intro">
                                    <span className="receipt__logo" aria-hidden="true">
                                        <Icon size={28} />
                                    </span>
                                    <PageTitle as="h1" className="identity-bare__title">
                                        {title}
                                    </PageTitle>
                                    <Subtitle className="identity-bare__desc">{subtitle}</Subtitle>
                                </header>

                                <Input
                                    id="email"
                                    label="Email"
                                    name="email"
                                    type="email"
                                    value={data.email}
                                    onChange={(event) => setData('email', event.target.value)}
                                    placeholder="kasir@minepos.com"
                                    autoComplete="email"
                                    error={errors.email ? <span role="alert">{errors.email}</span> : undefined}
                                />

                                <PasswordField
                                    id="password"
                                    label="Kata Sandi"
                                    name="password"
                                    value={data.password}
                                    onChange={(event) => setData('password', event.target.value)}
                                    placeholder="Masukkan kata sandi..."
                                    autoComplete="current-password"
                                    error={errors.password ? <span role="alert">{errors.password}</span> : undefined}
                                />

                                <Button type="submit" size="lg" block disabled={processing}>
                                    {processing ? 'Memproses...' : 'Masuk'}
                                </Button>
                            </Card>
                        </div>
                    </main>
                </div>
            </div>
        </div>
    );
}
