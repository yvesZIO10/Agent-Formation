import { useEffect, useRef, useState } from 'react';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import { IconCircleCheck as CircleCheck, IconMailCheck as MailCheck } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { ErrorAlert, Field, FormError, Loading } from '../common';
import { api, boot, humanError, roleLabels, useResource, useSubmit } from '../lib';
import { Logo, logout, ThemeToggle } from '../shell';
import { Button } from '../ui/button';
import { Alert, Card } from '../ui/misc';
import { Checkbox } from '../ui/switch';

const inlineLink = 'font-medium text-[var(--ds-text-primary)] underline-offset-4 hover:underline';

/** Only a path of this site: the query string comes from anywhere. */
function safeRedirect(path) {
    return path && path.startsWith('/') && !path.startsWith('//') && !path.includes('\\') ? path : null;
}

function Page({ title, description, children, footer, audience = __('For companies and their teams.') }) {
    return (
        <div className="grid min-h-dvh bg-[var(--ds-surface-1)] lg:grid-cols-[1fr_minmax(26rem,32rem)]">
            <aside className="relative hidden flex-col justify-between overflow-hidden border-r border-[var(--ds-border-divider)] bg-[var(--ds-surface-0)] p-12 text-[var(--ds-text-primary)] lg:flex">
                <Logo className="text-xl text-[var(--ds-text-primary)]" />
                <div className="grid max-w-md gap-5">
                    <span className="inline-flex w-fit items-center gap-2 rounded-full border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-3 py-1 text-xs font-medium text-[var(--ds-text-secondary)] shadow-2xs">
                        <span className="size-1.5 rounded-full bg-[var(--ds-brand)]" aria-hidden="true" />
                        DemoBox
                    </span>
                    <p className="font-editorial text-3xl font-medium leading-[1.18] tracking-[-0.02em] text-[var(--ds-text-primary)] sm:text-4xl">
                        {__('Train your teams on your own software, with tutorials that stay up to date.')}
                    </p>
                </div>
                <p className="text-xs text-[var(--ds-text-muted)]">{audience}</p>
            </aside>
            <main className="flex flex-col bg-[var(--ds-surface-1)] px-4 py-6 sm:px-10">
                <div className="flex items-center justify-between">
                    <Logo className="lg:invisible" />
                    <ThemeToggle />
                </div>
                <div className="m-auto w-full max-w-sm py-8">
                    <h1 className="font-editorial text-2xl font-medium tracking-[-0.02em] text-[var(--ds-text-primary)] sm:text-3xl">{title}</h1>
                    {description && <p className="mt-2 text-sm text-[var(--ds-text-secondary)]">{description}</p>}
                    <div className="mt-6">{children}</div>
                    {footer && <p className="mt-6 text-center text-sm text-[var(--ds-text-secondary)]">{footer}</p>}
                </div>
            </main>
        </div>
    );
}

function Providers() {
    if (!boot.providers.length) {
        return null;
    }
    return (
        <div className="mt-6 grid gap-2 border-t border-[var(--ds-border)] pt-6">
            {boot.providers.map((provider) => (
                <Button key={provider.key} variant="outline" asChild>
                    <a href={`/oauth/start/${encodeURIComponent(provider.key)}`}>
                        <img src={provider.icon} alt="" className="size-4" />
                        {__('Continue with :name', { name: provider.name })}
                    </a>
                </Button>
            ))}
        </div>
    );
}

/** The value travels in the field the middleware reads; empty until the box is ticked. */
function Captcha({ onToken }) {
    const box = useRef(null);
    useEffect(() => {
        if (!boot.recaptcha) {
            return undefined;
        }
        const render = () => window.grecaptcha.render(box.current, {
            sitekey: boot.recaptcha,
            callback: onToken,
            'expired-callback': () => onToken(''),
        });
        window.onRecaptchaReady = render;
        const script = document.createElement('script');
        script.src = 'https://www.google.com/recaptcha/api.js?onload=onRecaptchaReady&render=explicit';
        script.async = true;
        document.head.append(script);
        return () => script.remove();
    }, [onToken]);

    return boot.recaptcha ? <div ref={box} /> : null;
}

export function useCaptcha() {
    const [token, setToken] = useState('');
    return {
        field: boot.recaptcha ? { 'captcha-token': token } : {},
        element: <Captcha onToken={setToken} />,
    };
}

export function Login() {
    const [params] = useSearchParams();
    const captcha = useCaptcha();
    const [challengeToken, setChallengeToken] = useState(() => params.get('challenge') || '');
    const [useRecovery, setUseRecovery] = useState(false);

    const submission = useSubmit(async ({ remember, ...values }) => {
        const answer = await api('POST', '/api/auth/basic', { ...values, remember: Boolean(remember), ...captcha.field });
        if (answer?.requires_two_factor && answer.challenge_token) {
            setChallengeToken(answer.challenge_token);
            setUseRecovery(false);
            return;
        }
        window.location.href = safeRedirect(params.get('redirect')) || (answer.is_admin ? '/admin' : '/app');
    });

    const verify = useSubmit(async ({ code }) => {
        const answer = await api('POST', '/api/auth/two-factor', {
            challenge_token: challengeToken,
            code,
        });
        window.location.href = safeRedirect(params.get('redirect')) || (answer.is_admin ? '/admin' : '/app');
    });

    if (challengeToken) {
        return (
            <Page
                title="Double authentification"
                description={useRecovery
                    ? 'Saisissez un de vos codes de secours à usage unique.'
                    : 'Saisissez le code à 6 chiffres généré par votre application d’authentification.'}
            >
                <form className="grid gap-4" onSubmit={verify.submit}>
                    {verify.error?.status === 401
                        ? <ErrorAlert>{verify.error?.body?.message || 'Code de vérification invalide ou expiré.'}</ErrorAlert>
                        : <FormError submission={verify} />}
                    <Field
                        label={useRecovery ? 'Code de secours' : 'Code de vérification'}
                        name="code"
                        type="text"
                        inputMode={useRecovery ? 'text' : 'numeric'}
                        autoComplete="one-time-code"
                        placeholder={useRecovery ? 'XXXX-XXXX' : '123456'}
                        maxLength={16}
                        required
                        autoFocus
                    />
                    <Button type="submit" busy={verify.busy}>Vérifier et se connecter</Button>
                    <div className="flex items-center justify-between gap-3 text-xs text-[var(--ds-text-secondary)]">
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            onClick={() => setUseRecovery((v) => !v)}
                        >
                            {useRecovery ? 'Utiliser l’application (6 chiffres)' : 'Utiliser un code de secours'}
                        </Button>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            onClick={() => setChallengeToken('')}
                        >
                            Retour à la connexion
                        </Button>
                    </div>
                </form>
            </Page>
        );
    }

    return (
        <Page
            title={__('Sign in')}
            footer={boot.signup && <>{__('New here?')} <Link className={inlineLink} to="/signup">{__('Register your company')}</Link></>}
        >
            <form className="grid gap-4" onSubmit={submission.submit}>
                {params.get('error') === 'sso' && <ErrorAlert>{__('The connection with this provider failed. Try again or use your password.')}</ErrorAlert>}
                {submission.error?.status === 401
                    ? <ErrorAlert>{__('Wrong e-mail address or password.')}</ErrorAlert>
                    : <FormError submission={submission} />}
                <Field label={__('Work e-mail')} name="email" type="email" required autoComplete="username" autoFocus />
                <Field label={__('Password')} name="password" type="password" required autoComplete="current-password" />
                <div className="flex items-center justify-between gap-4 text-sm">
                    <label className="flex items-center gap-2">
                        <Checkbox name="remember" />
                        {__('Stay signed in')}
                    </label>
                    <Link className={inlineLink} to="/recovery">{__('Forgot password?')}</Link>
                </div>
                {captcha.element}
                <Button type="submit" busy={submission.busy}>{__('Sign in')}</Button>
            </form>
            <Providers />
        </Page>
    );
}

export function Signup() {
    const captcha = useCaptcha();
    const submission = useSubmit(async (values) => {
        await api('POST', '/api/auth/signup', { ...values, ...captcha.field, locale: boot.locale });
        window.location.href = '/app';
    });
    const taken = submission.error?.status === 409;

    return (
        <Page
            title={__('Register your company')}
            description={__('You will be its owner. Choose a plan next, then invite your colleagues.')}
            footer={<>{__('Already registered?')} <Link className={inlineLink} to="/login">{__('Sign in')}</Link></>}
            audience={__('For training managers.')}
        >
            <form className="grid gap-4" onSubmit={submission.submit}>
                {taken
                    ? <ErrorAlert>{__('This address cannot be used. If it is yours, sign in instead.')}</ErrorAlert>
                    : <FormError submission={submission} fields={['company', 'email', 'password', 'first_name', 'last_name']} />}
                <Field label={__('Company name')} name="company" required maxLength={50} autoComplete="organization" autoFocus error={submission.error} />
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label={__('First name')} name="first_name" required maxLength={50} autoComplete="given-name" error={submission.error} />
                    <Field label={__('Last name')} name="last_name" required maxLength={50} autoComplete="family-name" error={submission.error} />
                </div>
                <Field label={__('Work e-mail')} name="email" type="email" required autoComplete="username" error={submission.error} />
                <Field
                    label={__('Password')}
                    name="password"
                    type="password"
                    required
                    minLength={8}
                    maxLength={128}
                    autoComplete="new-password"
                    hint={__('At least 8 characters, not a common password.')}
                    error={submission.error}
                />
                {captcha.element}
                <Button type="submit" busy={submission.busy}>{__('Create my account')}</Button>
                {boot.policies.tos && (
                    <p className="text-xs text-[var(--ds-text-secondary)]">
                        {__('By creating an account you accept the')} <a className="underline" href="/policies/terms">{__('terms of service')}</a>.
                    </p>
                )}
            </form>
            <Providers />
        </Page>
    );
}

export function Recovery() {
    const [sent, setSent] = useState(false);
    const captcha = useCaptcha();
    const submission = useSubmit(async (values) => {
        await api('POST', '/api/auth/recovery', { ...values, ...captcha.field });
        setSent(true);
    });

    if (sent) {
        return (
            <Page title={__('Check your inbox')} footer={<Link className={inlineLink} to="/login">{__('Back to sign in')}</Link>}>
                <Alert variant="success"><MailCheck /><span>{__('If an account exists for this address, a link to choose a new password is on its way.')}</span></Alert>
            </Page>
        );
    }

    return (
        <Page
            title={__('Forgot password')}
            description={__('Enter your address: we will send you a link to choose a new password.')}
            footer={<Link className={inlineLink} to="/login">{__('Back to sign in')}</Link>}
        >
            <form className="grid gap-4" onSubmit={submission.submit}>
                <FormError submission={submission} />
                <Field label={__('Work e-mail')} name="email" type="email" required autoComplete="username" autoFocus />
                {captcha.element}
                <Button type="submit" busy={submission.busy}>{__('Send the link')}</Button>
            </form>
        </Page>
    );
}

export function Reset() {
    const { id } = useParams();
    const [done, setDone] = useState(false);
    const submission = useSubmit(async ({ password }) => {
        await api('POST', `/api/auth/recovery/${id}`, { password });
        setDone(true);
    });

    if (done) {
        return (
            <Page title={__('Password changed')} footer={<Link className={inlineLink} to="/login">{__('Sign in')}</Link>}>
                <Alert variant="success"><CircleCheck /><span>{__('You can now sign in with your new password.')}</span></Alert>
            </Page>
        );
    }

    return (
        <Page title={__('Choose a new password')}>
            <form className="grid gap-4" onSubmit={submission.submit}>
                {submission.error?.status === 404
                    ? <ErrorAlert>{__('This link is no longer valid. Ask for a new one from the sign-in page.')}</ErrorAlert>
                    : <FormError submission={submission} fields={['password']} />}
                <Field
                    label={__('New password')}
                    name="password"
                    type="password"
                    required
                    minLength={8}
                    maxLength={128}
                    autoComplete="new-password"
                    autoFocus
                    hint={__('At least 8 characters, not a common password.')}
                    error={submission.error}
                />
                <Button type="submit" busy={submission.busy}>{__('Save the password')}</Button>
            </form>
        </Page>
    );
}

function JoinNewAccount({ token, invitation, redirect }) {
    const submission = useSubmit(async (values) => {
        await api('POST', '/api/auth/invitation/signup', { ...values, token, locale: boot.locale });
        await api('POST', '/api/workspaces/invitations/accept', { token });
        window.location.href = redirect;
    });

    return (
        <form className="grid gap-4" onSubmit={submission.submit}>
            {submission.error?.status === 409
                ? <ErrorAlert>{__('An account already exists for this address. Sign in to join.')}</ErrorAlert>
                : <FormError submission={submission} fields={['password', 'first_name', 'last_name']} />}
            <Field label={__('Your address')} name="email" value={invitation.email} readOnly disabled />
            <div className="grid gap-4 sm:grid-cols-2">
                <Field label={__('First name')} name="first_name" required maxLength={50} autoComplete="given-name" autoFocus error={submission.error} />
                <Field label={__('Last name')} name="last_name" required maxLength={50} autoComplete="family-name" error={submission.error} />
            </div>
            <Field
                label={__('Choose a password')}
                name="password"
                type="password"
                required
                minLength={8}
                maxLength={128}
                autoComplete="new-password"
                hint={__('At least 8 characters, not a common password.')}
                error={submission.error}
            />
            <Button type="submit" busy={submission.busy}>{__('Join :company', { company: invitation.workspace })}</Button>
        </form>
    );
}

function JoinExistingAccount({ token, invitation, redirect }) {
    const session = useResource(() => api('GET', '/api/account').catch((error) => {
        if (error.status === 401) {
            return null;
        }
        throw error;
    }));
    const submission = useSubmit(async () => {
        await api('POST', '/api/workspaces/invitations/accept', { token });
        window.location.href = redirect;
    });
    const back = `/login?redirect=${encodeURIComponent(`/invitations/${token}`)}`;

    if (session.loading) {
        return <Loading rows={2} />;
    }

    if (!session.data) {
        return (
            <div className="grid gap-4">
                <p className="text-sm">{__('An account already exists for :email. Sign in to join.', { email: invitation.email })}</p>
                <Button asChild><Link to={back} reloadDocument>{__('Sign in')}</Link></Button>
            </div>
        );
    }

    if (session.data.email?.toLowerCase() !== invitation?.email?.toLowerCase()) {
        return (
            <div className="grid gap-4">
                <ErrorAlert>
                    {__('You are signed in as :current, but this invitation was sent to :email.', { current: session.data.email, email: invitation.email })}
                </ErrorAlert>
                <Button variant="outline" onClick={logout}>{__('Sign out')}</Button>
            </div>
        );
    }

    return (
        <div className="grid gap-4">
            <FormError submission={submission} />
            <Button onClick={() => submission.submit()} busy={submission.busy}>{__('Join :company', { company: invitation.workspace })}</Button>
        </div>
    );
}

export function Invitation() {
    const { token } = useParams();
    const { data: invitation, error, loading } = useResource(() => api('POST', '/api/auth/invitation', { token }));
    const redirect = '/app';

    if (loading) {
        return <Page title={__('Invitation')}><Loading rows={3} /></Page>;
    }

    if (error) {
        return (
            <Page
                title={__('This invitation is no longer valid')}
                description={error.status === 404
                    ? __('It has expired or has already been used. Ask your administrator for a new one.')
                    : humanError(error)}
                footer={<Link className={inlineLink} to="/login">{__('Back to sign in')}</Link>}
            />
        );
    }

    return (
        <Page
            title={__('Join :company', { company: invitation.workspace })}
            description={__('You are invited as :role.', { role: (roleLabels()[invitation?.role] || invitation?.role || '').toLowerCase() })}
            audience={__('For the team of :company.', { company: invitation.workspace })}
        >
            <Card className="border-0 bg-transparent">
                {invitation.has_account
                    ? <JoinExistingAccount token={token} invitation={invitation} redirect={redirect} />
                    : <JoinNewAccount token={token} invitation={invitation} redirect={redirect} />}
            </Card>
        </Page>
    );
}
