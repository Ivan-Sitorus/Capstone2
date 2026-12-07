import type { ComponentType, FormEvent, ReactNode } from 'react';
import { useForm } from '@inertiajs/react';
import { Card, CardHeader, CardTitle, CardDescription, CardContent } from '@/Components/ui/card';
import PasswordField from '@/Components/Shared/PasswordField';

export interface LoginPageProps {
    action: string;
    icon: ComponentType<{ className?: string }>;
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
        <div
            data-interface={dataInterface}
            className="flex min-h-screen items-center justify-center bg-background p-4 sm:p-6"
        >
            <form onSubmit={handleSubmit} className="w-full max-w-[380px]">
                <Card className="bg-card shadow-none">
                    <CardHeader className="text-center pb-2">
                        <div className="mx-auto mb-3 flex size-14 items-center justify-center rounded-2xl bg-primary/10">
                            <Icon className="size-7 text-primary" />
                        </div>
                        <CardTitle className="text-xl">{title}</CardTitle>
                        <CardDescription>{subtitle}</CardDescription>
                    </CardHeader>
                    <CardContent className="flex flex-col gap-4">
                        {errors.email && (
                            <div
                                role="alert"
                                className="rounded-xl border border-destructive/50 bg-destructive/10 p-3 text-sm text-destructive"
                            >
                                {errors.email}
                            </div>
                        )}

                        <div className="flex flex-col gap-1.5">
                            <label htmlFor="email" className="text-sm font-medium text-foreground">
                                Email
                            </label>
                            <input
                                id="email"
                                name="email"
                                type="email"
                                value={data.email}
                                onChange={(event) => setData('email', event.target.value)}
                                placeholder="kasir@minepos.com"
                                autoComplete="email"
                                className="h-11 w-full rounded-lg border border-input bg-background px-3.5 text-sm text-foreground outline-none transition-colors focus:border-primary/50 focus:ring-2 focus:ring-primary/20"
                            />
                        </div>

                        <PasswordField
                            id="password"
                            label="Kata Sandi"
                            name="password"
                            value={data.password}
                            onChange={(event) => setData('password', event.target.value)}
                            placeholder="Masukkan kata sandi..."
                            autoComplete="current-password"
                        />

                        <button
                            type="submit"
                            disabled={processing}
                            className="inline-flex h-11 w-full items-center justify-center rounded-lg bg-primary text-sm font-semibold text-primary-foreground transition-colors hover:bg-primary/90 disabled:cursor-not-allowed disabled:opacity-50"
                        >
                            {processing ? 'Memproses...' : 'Masuk'}
                        </button>
                    </CardContent>
                </Card>
            </form>
        </div>
    );
}
