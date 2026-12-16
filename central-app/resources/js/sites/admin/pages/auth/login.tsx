import { Form, Head } from '@inertiajs/react';
import GoogleSignInButton from '@/shared/components/google-sign-in-button';
import InputError from '@/shared/components/input-error';
import PasswordInput from '@/shared/components/password-input';
import { Button } from '@/shared/components/ui/button';
import { Input } from '@/shared/components/ui/input';
import { Label } from '@/shared/components/ui/label';
import { Spinner } from '@/shared/components/ui/spinner';

/**
 * Staff sign-in on the admin host: email and password here, or Google, then
 * the two-factor code on the next page.
 */
export default function AdminLogin({
    status,
    googleUrl,
    googleError,
}: {
    status?: string;
    googleUrl?: string | null;
    googleError?: string | null;
}) {
    return (
        <>
            <Head title="Admin sign-in" />

            {status && (
                <p className="mb-4 rounded-md border bg-muted px-3 py-2 text-center text-sm">
                    {status}
                </p>
            )}

            {googleError && (
                <p
                    role="alert"
                    className="mb-4 rounded-md border border-destructive px-3 py-2 text-center text-sm text-destructive"
                >
                    {googleError}
                </p>
            )}

            {googleUrl && (
                <div className="mb-5 grid gap-2">
                    <GoogleSignInButton href={googleUrl} />
                    <p className="text-center text-xs text-muted-foreground">
                        Staff accounts only. The authenticator code is still
                        asked for next.
                    </p>
                    <p className="text-center text-sm text-muted-foreground">
                        or use your password
                    </p>
                </div>
            )}

            <Form
                action="/login"
                method="post"
                resetOnSuccess={['password']}
                className="grid gap-5"
            >
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-2">
                            <Label htmlFor="email">Email address</Label>
                            <Input
                                id="email"
                                type="email"
                                name="email"
                                required
                                autoFocus
                                autoComplete="username"
                            />
                            <InputError message={errors.email} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="password">Password</Label>
                            <PasswordInput
                                id="password"
                                name="password"
                                required
                                autoComplete="current-password"
                            />
                            <InputError message={errors.password} />
                        </div>
                        <Button
                            type="submit"
                            className="w-full"
                            disabled={processing}
                        >
                            {processing && <Spinner />}
                            Continue
                        </Button>
                    </>
                )}
            </Form>
        </>
    );
}

AdminLogin.layout = {
    title: 'Sign in to admin',
    description: 'Use your staff account.',
};
