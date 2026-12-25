import { useEffect, useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { IconBuilding as Building2, IconCircleCheck as CircleCheck, IconCopy as Copy, IconDatabase as Database, IconGauge as Gauge, IconKey as KeyRound, IconMail as Mail, IconRefresh as RefreshCw, IconShield as Shield, IconShieldCheck as ShieldCheck, IconAdjustmentsHorizontal as SlidersHorizontal, IconUser as UserRound } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, ErrorAlert, Field, FormError, PageHeader, SideSubMenuLayout } from '../common';
import { api, boot, canSeeTeams, clearActiveView, humanError, useSubmit } from '../lib';
import { useSession } from '../shell';
import { CopilotExtensionCard } from './copilot-insights';
import { UsagePanel } from './usage';
import { Button } from '../ui/button';
import { Input, Label } from '../ui/input';
import { Alert, Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';
import { Switch } from '../ui/switch';

const Section = ({ title, description, children }) => (
    <Card className="min-w-0 p-5 sm:p-6">
        <h2 className="text-lg font-semibold">{title}</h2>
        {description && <p className="mt-1 text-sm text-[var(--ds-text-secondary)]">{description}</p>}
        <div className="mt-4 min-w-0">{children}</div>
    </Card>
);

function Profile() {
    const { user, reload } = useSession();
    const [language, setLanguage] = useState(user.language || boot.locale);
    const submission = useSubmit(async (values) => {
        await api('PUT', '/api/account', { ...values, language });
        if (language !== document.documentElement.lang) {
            document.cookie = `locale=${language}; path=/; max-age=31536000`;
            window.location.reload();
            return;
        }
        await reload();
        toast.success(__('Profile saved.'));
    });

    return (
        <Section title={__('Profile')}>
            <form className="grid gap-4 sm:max-w-md" onSubmit={submission.submit}>
                <FormError submission={submission} fields={['first_name', 'last_name', 'phone_number']} />
                <div className="grid gap-4 sm:grid-cols-2">
                    <Field label={__('First name')} name="first_name" defaultValue={user.first_name} required maxLength={50} autoComplete="given-name" error={submission.error} />
                    <Field label={__('Last name')} name="last_name" defaultValue={user.last_name} required maxLength={50} autoComplete="family-name" error={submission.error} />
                </div>
                <Field label={__('Phone (optional)')} name="phone_number" type="tel" defaultValue={user.phone_number || ''} maxLength={30} autoComplete="tel" error={submission.error} />
                {boot.locales.length > 1 && (
                    <div className="grid gap-1.5">
                        <Label htmlFor="language">{__('Language')}</Label>
                        <Select
                            id="language"
                            value={language}
                            onValueChange={setLanguage}
                            options={boot.locales.map((locale) => ({ value: locale.code, label: locale.label }))}
                        />
                    </div>
                )}
                <Button type="submit" busy={submission.busy} className="justify-self-start">{__('Save')}</Button>
            </form>
        </Section>
    );
}

function InterfacePreferences() {
    const { user, role, reload } = useSession();
    const prefs = user.preferences && typeof user.preferences === 'object' ? user.preferences : {};
    const [emails, setEmails] = useState(prefs.agent_emails !== false);
    const initialTheme = (() => {
        try {
            return localStorage.getItem('mode_preference') || prefs.theme || 'system';
        } catch {
            return prefs.theme || 'system';
        }
    })();
    const [theme, setTheme] = useState(initialTheme);
    const [busy, setBusy] = useState(false);

    const applyTheme = (mode) => {
        setTheme(mode);
        const resolved = mode === 'system'
            ? (window.matchMedia?.('(prefers-color-scheme: dark)').matches ? 'dark' : 'light')
            : mode;
        document.documentElement.dataset.mode = resolved;
        try {
            if (mode === 'system') {
                localStorage.removeItem('mode_preference');
            } else {
                localStorage.setItem('mode_preference', mode);
            }
        } catch {
            // Best-effort local persistence.
        }
    };

    const save = async (e) => {
        e.preventDefault();
        setBusy(true);
        try {
            const { default_creation_mode: _gone, ...kept } = prefs;
            const nextPrefs = { ...kept, theme, agent_emails: emails };
            await api('PUT', '/api/account', { preferences: nextPrefs });
            await reload();
            toast.success(__('Preferences saved.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Section
            title="Préférences d'interface"
            description={canSeeTeams(role) ? 'Le thème de l’application, et ce que l’agent vous écrit.' : 'Le thème d’affichage de l’application.'}
        >
            <form className="grid gap-4 sm:max-w-md" onSubmit={save}>
                <div className="grid gap-1.5">
                    <Label htmlFor="pref-theme">{__('Display theme')}</Label>
                    <Select
                        id="pref-theme"
                        value={theme}
                        onValueChange={applyTheme}
                        options={[
                            { value: 'system', label: __('As the device') },
                            { value: 'light', label: __('Light') },
                            { value: 'dark', label: __('Dark') },
                        ]}
                    />
                </div>
                {/* Those who hold conversations with the agent. */}
                {canSeeTeams(role) && (
                    <label className="flex cursor-pointer items-start gap-3 text-sm">
                        <Switch checked={emails} onCheckedChange={setEmails} data-testid="pref-agent-emails" />
                        <span>
                            M’écrire quand l’agent a fini
                            <span className="block text-xs text-[var(--ds-text-muted)]">Un e-mail quand un long travail se termine, ou attend votre accord, pendant que vous êtes ailleurs. La cloche vous le dit toujours, et vos rappels arrivent dans tous les cas.</span>
                        </span>
                    </label>
                )}
                <Button type="submit" busy={busy} className="justify-self-start">{__('Save preferences')}</Button>
            </form>
        </Section>
    );
}

function MySpaces() {
    const { user, workspace, reload } = useSession();
    const navigate = useNavigate();
    const [switching, setSwitching] = useState(null);
    const all = [...(user.owned_workspaces || []), ...(user.workspaces || [])];
    const unique = [];
    const seen = new Set();
    all.forEach((ws) => {
        if (ws?.id && !seen.has(ws.id)) {
            seen.add(ws.id);
            unique.push(ws);
        }
    });

    if (unique.length === 0) {
        return null;
    }

    const switchTo = async (id) => {
        setSwitching(id);
        try {
            clearActiveView();
            await api('POST', '/api/account/workspace', { id });
            await reload();
            toast.success(__('Active space switched.'));
            navigate('/app');
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSwitching(null);
        }
    };

    return (
        <Section
            title={__('Your spaces')}
            description={__('Companies and workspaces you can access with this account.')}
        >
            <ul className="divide-y divide-[var(--ds-border-divider)] rounded-lg border border-[var(--ds-border-divider)]">
                {unique.map((ws) => {
                    const active = ws.id === workspace?.id;
                    return (
                        <li key={ws.id} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm">
                            <div className="flex min-w-0 items-center gap-2.5">
                                <Building2 className="size-4 shrink-0 text-[var(--ds-text-secondary)]" aria-hidden />
                                <span className="truncate font-medium text-[var(--ds-text-primary)]">{ws.name}</span>
                                {ws.is_personal && <Badge variant="outline">{__('Personal')}</Badge>}
                                {active && <Badge variant="success">{__('Active')}</Badge>}
                            </div>
                            {!active && (
                                <Button variant="outline" size="sm" busy={switching === ws.id} onClick={() => switchTo(ws.id)}>
                                    {__('Switch to this space')}
                                </Button>
                            )}
                        </li>
                    );
                })}
            </ul>
        </Section>
    );
}

function EmailAddress() {
    const { user, reload } = useSession();
    const [sent, setSent] = useState(false);
    const submission = useSubmit(async (values) => {
        await api('PUT', '/api/account/email', values);
        await reload();
        toast.success(__('Address changed. Confirm it with the link we sent you.'));
    });
    const verification = useSubmit(async () => {
        await api('POST', '/api/account/verification');
        setSent(true);
    });

    return (
        <Section title={__('E-mail address')}>
            <div className="mb-4 flex flex-wrap items-center gap-2 text-sm">
                <span className="font-medium">{user.email}</span>
                {user.is_email_verified
                    ? <Badge variant="success"><CircleCheck className="size-3" />{__('Confirmed')}</Badge>
                    : <Badge variant="warning">{__('Not confirmed')}</Badge>}
            </div>
            {!user.is_email_verified && (
                <div className="mb-4 grid gap-2 sm:max-w-md">
                    {sent && <Alert variant="success"><Mail /><span>{__('A new link is on its way. Check your inbox.')}</span></Alert>}
                    <FormError submission={verification} />
                    <Button variant="outline" className="justify-self-start" busy={verification.busy} onClick={() => verification.submit()}>{__('Send the confirmation link again')}</Button>
                </div>
            )}
            <form className="grid gap-4 sm:max-w-md" onSubmit={submission.submit}>
                <FormError submission={submission} fields={['email', 'password']} />
                <Field label={__('New address')} name="email" type="email" required autoComplete="off" error={submission.error} />
                <Field label={__('Current password')} name="password" type="password" required autoComplete="current-password" error={submission.error} />
                <Button type="submit" variant="outline" busy={submission.busy} className="justify-self-start">{__('Change the address')}</Button>
            </form>
        </Section>
    );
}

function Password() {
    const submission = useSubmit(async (values) => {
        await api('PUT', '/api/account/password', values);
        toast.success(__('Password changed.'));
    });

    return (
        <Section title={__('Password')}>
            <form className="grid gap-4 sm:max-w-md" onSubmit={async (event) => {
                const form = event.currentTarget;
                await submission.submit(event);
                form.reset();
            }}>
                <FormError submission={submission} fields={['password']} />
                <Field label={__('Current password')} name="current_password" type="password" required autoComplete="current-password" error={submission.error} />
                <Field
                    label={__('New password')}
                    name="password"
                    type="password"
                    required
                    minLength={8}
                    maxLength={128}
                    autoComplete="new-password"
                    hint={__('At least 8 characters, not a common password.')}
                    error={submission.error}
                />
                <Button type="submit" variant="outline" busy={submission.busy} className="justify-self-start">{__('Change the password')}</Button>
            </form>
        </Section>
    );
}

function TwoFactorAuth() {
    const { user } = useSession();
    const [status, setStatus] = useState(null);
    const [setup, setSetup] = useState(null);
    const [recoveryCodes, setRecoveryCodes] = useState(null);
    const [confirmCode, setConfirmCode] = useState('');
    const [regenCode, setRegenCode] = useState('');
    const [regenPassword, setRegenPassword] = useState('');
    const [disablePassword, setDisablePassword] = useState('');
    const [disableCode, setDisableCode] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');

    const loadStatus = async () => {
        try {
            const res = await api('GET', '/api/account/two-factor');
            setStatus(res?.data || null);
        } catch {
            setStatus(null);
        }
    };

    useEffect(() => {
        loadStatus();
    }, []);

    const startSetup = async () => {
        setBusy(true);
        setError('');
        try {
            const res = await api('POST', '/api/account/two-factor/setup');
            setSetup(res?.data || null);
            setRecoveryCodes(null);
            setConfirmCode('');
        } catch (err) {
            setError(humanError(err));
        } finally {
            setBusy(false);
        }
    };

    const confirmSetup = async (e) => {
        e.preventDefault();
        setBusy(true);
        setError('');
        try {
            const res = await api('POST', '/api/account/two-factor/confirm', { code: confirmCode });
            setRecoveryCodes(res?.data?.recovery_codes || []);
            setSetup(null);
            setConfirmCode('');
            await loadStatus();
            toast.success('Double authentification activée.');
        } catch (err) {
            setError(humanError(err));
        } finally {
            setBusy(false);
        }
    };

    const regenerate = async (e) => {
        e.preventDefault();
        setBusy(true);
        setError('');
        try {
            // New codes replace the old ones: the current password is asked too, as to turn 2FA off.
            const res = await api('POST', '/api/account/two-factor/recovery-codes', {
                ...(user.has_password ? { password: regenPassword } : {}),
                code: regenCode,
            });
            setRecoveryCodes(res?.data?.recovery_codes || []);
            setRegenCode('');
            setRegenPassword('');
            await loadStatus();
            toast.success('Nouveaux codes de secours générés.');
        } catch (err) {
            setError(humanError(err));
        } finally {
            setBusy(false);
        }
    };

    const disable = async (e) => {
        e.preventDefault();
        setBusy(true);
        setError('');
        try {
            await api('DELETE', '/api/account/two-factor', {
                ...(user.has_password ? { password: disablePassword } : {}),
                code: disableCode,
            });
            setDisablePassword('');
            setDisableCode('');
            setRecoveryCodes(null);
            setSetup(null);
            await loadStatus();
            toast.success('Double authentification désactivée.');
        } catch (err) {
            setError(humanError(err));
        } finally {
            setBusy(false);
        }
    };

    const copyCodes = () => {
        if (!recoveryCodes?.length) return;
        navigator.clipboard?.writeText(recoveryCodes.join('\n')).then(() => toast.success('Codes de secours copiés.'));
    };

    return (
        <Section
            title="Double authentification (2FA)"
            description="Protégez votre compte avec un code temporaire à 6 chiffres généré par votre application d’authentification."
        >
            <div className="grid gap-4 sm:max-w-xl">
                <div className="flex flex-wrap items-center gap-2 text-sm">
                    {status?.enabled ? (
                        <>
                            <Badge variant="success"><ShieldCheck className="size-3" />Activée</Badge>
                            <span className="text-[var(--ds-text-secondary)]">
                                {status.recovery_codes_remaining} code(s) de secours disponible(s)
                            </span>
                        </>
                    ) : (
                        <Badge variant="outline">Désactivée</Badge>
                    )}
                </div>

                {error && <ErrorAlert>{error}</ErrorAlert>}

                {recoveryCodes && (
                    <Alert variant="warning">
                        <div className="grid w-full gap-3">
                            <div>
                                <p className="font-medium">Conservez ces codes de secours en lieu sûr</p>
                                <p className="text-xs opacity-90">Ils ne seront plus affichés. Chaque code est à usage unique en cas de perte de votre téléphone.</p>
                            </div>
                            <div className="grid grid-cols-2 gap-2 rounded-md border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-3 font-mono text-xs sm:grid-cols-4">
                                {recoveryCodes.map((code) => (
                                    <span key={code} className="select-all text-center">{code}</span>
                                ))}
                            </div>
                            <div>
                                <Button type="button" variant="outline" size="sm" onClick={copyCodes}>
                                    <Copy className="size-3.5" aria-hidden />
                                    Copier les codes
                                </Button>
                            </div>
                        </div>
                    </Alert>
                )}

                {!status?.enabled && !setup && (
                    <div>
                        <Button
                            type="button"
                            variant="outline"
                            busy={busy}
                            disabled={status !== null && !status.available}
                            onClick={startSetup}
                        >
                            <Shield className="size-4" aria-hidden />
                            Activer la double authentification
                        </Button>
                    </div>
                )}

                {setup && (
                    <form className="grid gap-4 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-surface-0)] p-4" onSubmit={confirmSetup}>
                        <div className="grid gap-1.5">
                            <Label>Clé secrète à ajouter dans votre application d’authentification</Label>
                            <div className="flex gap-2">
                                <Input readOnly value={setup.secret} className="font-mono text-xs" />
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="icon"
                                    aria-label={__('Copy')}
                                    onClick={() => navigator.clipboard?.writeText(setup.secret).then(() => toast.success(__('Copied.')))}
                                >
                                    <Copy className="size-4" />
                                </Button>
                            </div>
                            <p className="text-xs text-[var(--ds-text-secondary)]">
                                Vous pouvez aussi ouvrir directement le lien d’ajout dans votre application :{' '}
                                <Button type="button" variant="link" size="sm" className="h-auto p-0 text-xs" asChild>
                                    <a href={setup.otpauth_uri}>Ajouter dans l’application</a>
                                </Button>
                            </p>
                        </div>
                        <div className="grid gap-1.5 sm:max-w-xs">
                            <Label htmlFor="totp-confirm-code">Code à 6 chiffres généré</Label>
                            <Input
                                id="totp-confirm-code"
                                value={confirmCode}
                                onChange={(e) => setConfirmCode(e.target.value)}
                                inputMode="numeric"
                                autoComplete="one-time-code"
                                placeholder="123456"
                                maxLength={8}
                                required
                            />
                        </div>
                        <div className="flex flex-wrap gap-2">
                            <Button type="submit" busy={busy}>Confirmer l’activation</Button>
                            <Button type="button" variant="ghost" onClick={() => setSetup(null)}>Annuler</Button>
                        </div>
                    </form>
                )}

                {status?.enabled && (
                    <div className="grid gap-4 border-t border-[var(--ds-border-divider)] pt-4">
                        <form className="grid gap-3 sm:max-w-sm" onSubmit={regenerate}>
                            <p className="text-sm font-medium">Régénérer les codes de secours</p>
                            {user.has_password && (
                                <div className="grid gap-1.5">
                                    <Label htmlFor="totp-regen-password">Mot de passe actuel</Label>
                                    <Input
                                        id="totp-regen-password"
                                        type="password"
                                        value={regenPassword}
                                        onChange={(e) => setRegenPassword(e.target.value)}
                                        autoComplete="current-password"
                                        required
                                    />
                                </div>
                            )}
                            <Label htmlFor="totp-regen-code">Code à 6 chiffres</Label>
                            <div className="flex gap-2">
                                <Input
                                    id="totp-regen-code"
                                    value={regenCode}
                                    onChange={(e) => setRegenCode(e.target.value)}
                                    inputMode="numeric"
                                    placeholder="123456"
                                    maxLength={8}
                                    required
                                />
                                <Button type="submit" variant="outline" busy={busy}>
                                    <RefreshCw className="size-4" aria-hidden />
                                    Régénérer
                                </Button>
                            </div>
                        </form>

                        <form className="grid gap-3 border-t border-[var(--ds-border-divider)] pt-4 sm:max-w-sm" onSubmit={disable}>
                            <p className="text-sm font-medium text-[var(--ds-danger)]">Désactiver la double authentification</p>
                            {user.has_password && (
                                <div className="grid gap-1.5">
                                    <Label htmlFor="totp-disable-password">Mot de passe actuel</Label>
                                    <Input
                                        id="totp-disable-password"
                                        type="password"
                                        value={disablePassword}
                                        onChange={(e) => setDisablePassword(e.target.value)}
                                        autoComplete="current-password"
                                        required
                                    />
                                </div>
                            )}
                            <div className="grid gap-1.5">
                                <Label htmlFor="totp-disable-code">Code à 6 chiffres ou code de secours</Label>
                                <Input
                                    id="totp-disable-code"
                                    value={disableCode}
                                    onChange={(e) => setDisableCode(e.target.value)}
                                    placeholder="123456 ou XXXX-XXXX"
                                    maxLength={16}
                                    required
                                />
                            </div>
                            <div>
                                <Button type="submit" variant="outline" className="text-[var(--ds-danger)]" busy={busy}>
                                    Désactiver la 2FA
                                </Button>
                            </div>
                        </form>
                    </div>
                )}
            </div>
        </Section>
    );
}

function PersonalApiKey() {
    const { user, reload } = useSession();
    const [freshKey, setFreshKey] = useState(null);
    const [busy, setBusy] = useState(false);

    if (!user.api_keys_enabled) {
        return null;
    }

    const generate = async () => {
        setBusy(true);
        try {
            const res = await api('POST', '/api/account/rest-api-keys');
            setFreshKey(res?.api_key || null);
            await reload();
            toast.success(__('API key generated.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusy(false);
        }
    };

    const revoke = async () => {
        setBusy(true);
        try {
            await api('DELETE', '/api/account/rest-api-keys');
            setFreshKey(null);
            await reload();
            toast.success(__('API key revoked.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusy(false);
        }
    };

    const shownKey = freshKey || user.api_key;

    return (
        <Section
            title={__('Personal REST API key')}
            description={__('Authenticate external scripts and automations with your account permissions.')}
        >
            <div className="grid gap-3 sm:max-w-xl">
                {shownKey ? (
                    <div className="flex gap-2">
                        <input readOnly value={shownKey} className="h-9 min-w-0 flex-1 rounded-md border border-[var(--ds-border-strong)] bg-[var(--ds-fill-ghost-hover)] px-3 font-mono text-xs" />
                        <Button
                            type="button"
                            variant="outline"
                            size="icon"
                            aria-label={__('Copy')}
                            onClick={() => navigator.clipboard?.writeText(shownKey).then(() => toast.success(__('Copied.')))}
                        >
                            <Copy className="size-4" />
                        </Button>
                    </div>
                ) : (
                    <p className="text-sm text-[var(--ds-text-secondary)]">{__('No personal API key active.')}</p>
                )}
                <div className="flex flex-wrap gap-2">
                    <Button variant="outline" busy={busy} onClick={generate}>
                        <KeyRound className="size-4" aria-hidden />
                        {shownKey ? __('Rotate API key') : __('Generate API key')}
                    </Button>
                    {shownKey && (
                        <ConfirmDialog
                            trigger={<Button variant="ghost" className="text-[var(--ds-danger)]">{__('Revoke')}</Button>}
                            title={__('Revoke your API key?')}
                            description={__('Any script using this key will immediately stop working.')}
                            confirm={__('Revoke')}
                            onConfirm={revoke}
                        />
                    )}
                </div>
            </div>
        </Section>
    );
}

function DataAndDeletion() {
    const { user } = useSession();
    const [password, setPassword] = useState('');

    return (
        <Section title={__('Your data')} description={__('Download a copy of your data, or close your account.')}>
            <div className="flex flex-col gap-2 sm:flex-row">
                <Button variant="outline" asChild><a href="/api/account/export" download>{__('Download my data')}</a></Button>
                <ConfirmDialog
                    trigger={<Button variant="outline" className="text-[var(--ds-danger)]">{__('Delete my account')}</Button>}
                    title={__('Delete your account?')}
                    description={__('You will lose access to every company. An owner must first transfer or delete the companies they own.')}
                    confirm={__('Delete my account')}
                    requireText="DELETE"
                    onConfirm={async () => {
                        await api('DELETE', '/api/account', user.has_password
                            ? { confirmation: 'DELETE', password }
                            : { confirmation: 'DELETE', email_confirmation: user.email });
                        window.location.href = '/login';
                    }}
                />
            </div>
            {user.has_password && (
                <div className="mt-4 grid gap-1.5 sm:max-w-md">
                    <Label htmlFor="delete-password">{__('Password, needed to delete the account')}</Label>
                    <Input id="delete-password" type="password" autoComplete="off" value={password} onChange={(event) => setPassword(event.target.value)} />
                </div>
            )}
        </Section>
    );
}

const ACCOUNT_SECTIONS = () => [
    {
        label: __('Personal'),
        items: [
            { key: 'profile', icon: UserRound, label: __('Profile') },
            { key: 'usage', icon: Gauge, label: __('Usage') },
            { key: 'preferences', icon: SlidersHorizontal, label: __('Preferences & Spaces') },
            { key: 'security', icon: Shield, label: __('Security & Access') },
        ],
    },
    {
        label: __('Data'),
        items: [
            { key: 'data', icon: Database, label: __('My data') },
        ],
    },
];

export function Account() {
    const [params, setParams] = useSearchParams();
    const rawTab = params.get('tab') || 'profile';
    const valid = ['profile', 'usage', 'preferences', 'security', 'data'];
    const tab = valid.includes(rawTab) ? rawTab : 'profile';
    const setTab = (next) => {
        const copy = new URLSearchParams(params);
        if (next === 'profile') {
            copy.delete('tab');
        } else {
            copy.set('tab', next);
        }
        setParams(copy, { replace: true });
    };

    return (
        <>
            <PageHeader title={__('My account')} />
            <div className="grid min-w-0 gap-5">
                {params.get('verified') && <Alert variant="success"><CircleCheck /><span>{__('Your address is confirmed.')}</span></Alert>}
                {params.get('error') === 'sso' && <ErrorAlert>{__('The connection with this provider failed.')}</ErrorAlert>}

                <SideSubMenuLayout
                    sections={ACCOUNT_SECTIONS()}
                    value={tab}
                    onChange={setTab}
                    ariaLabel={__('Account sections')}
                >
                    {tab === 'profile' && <Profile />}
                    {tab === 'usage' && <UsagePanel />}
                    {tab === 'preferences' && (
                        <div className="grid min-w-0 gap-4">
                            <InterfacePreferences />
                            <MySpaces />
                        </div>
                    )}
                    {tab === 'security' && (
                        <div className="grid min-w-0 gap-4">
                            <EmailAddress />
                            <Password />
                            <TwoFactorAuth />
                            <CopilotExtensionCard scope="personal" />
                            <PersonalApiKey />
                        </div>
                    )}
                    {tab === 'data' && <DataAndDeletion />}
                </SideSubMenuLayout>
            </div>
        </>
    );
}
