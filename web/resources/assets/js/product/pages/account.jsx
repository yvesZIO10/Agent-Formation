import { useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { Building2, CircleCheck, Copy, Database, KeyRound, Mail, Shield, SlidersHorizontal, UserRound } from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, ErrorAlert, Field, FormError, PageHeader } from '../common';
import { api, boot, canSeeTeams, cn, humanError, useSubmit } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { Input, Label } from '../ui/input';
import { Alert, Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';

const Section = ({ title, description, children }) => (
    <Card className="p-5 sm:p-6">
        <h2 className="text-lg font-semibold">{title}</h2>
        {description && <p className="mt-1 text-sm text-muted-foreground">{description}</p>}
        <div className="mt-4">{children}</div>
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
    const initialTheme = (() => {
        try {
            return localStorage.getItem('mode_preference') || prefs.theme || 'system';
        } catch {
            return prefs.theme || 'system';
        }
    })();
    const [theme, setTheme] = useState(initialTheme);
    const [defaultMode, setDefaultMode] = useState(prefs.default_creation_mode || 'auto');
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
            const nextPrefs = {
                ...prefs,
                theme,
                default_creation_mode: defaultMode === 'auto' ? null : defaultMode,
            };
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
            title={__('Interface & creation preferences')}
            description={__('Customize display theme and your default studio creation mode.')}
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
                {canSeeTeams(role) && (
                    <div className="grid gap-1.5">
                        <Label htmlFor="pref-creation-mode">{__('Default creation mode in chat')}</Label>
                        <Select
                            id="pref-creation-mode"
                            value={defaultMode}
                            onValueChange={setDefaultMode}
                            options={[
                                { value: 'auto', label: __('Ask each time (automatic)') },
                                { value: 'tutorial', label: __('Software tutorial') },
                                { value: 'capsule', label: __('Video capsule / Documentary') },
                                { value: 'webinar', label: __('Live webinar') },
                            ]}
                        />
                        <p className="text-xs text-muted-foreground">
                            {__('Pre-selected automatically whenever you open a new chat with the agent.')}
                        </p>
                    </div>
                )}
                <Button type="submit" busy={busy} className="justify-self-start">{__('Save preferences')}</Button>
            </form>
        </Section>
    );
}

function MySpaces() {
    const { user, workspace, reload } = useSession();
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
            await api('PUT', '/api/account/workspace', { id });
            await reload();
            toast.success(__('Active space switched.'));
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
            <ul className="divide-y divide-hairline rounded-lg border border-hairline">
                {unique.map((ws) => {
                    const active = ws.id === workspace?.id;
                    return (
                        <li key={ws.id} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm">
                            <div className="flex min-w-0 items-center gap-2.5">
                                <Building2 className="size-4 shrink-0 text-label-2" aria-hidden />
                                <span className="truncate font-medium text-label-1">{ws.name}</span>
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
                        <input readOnly value={shownKey} className="h-9 min-w-0 flex-1 rounded-md border border-separator bg-fill-1 px-3 font-mono text-xs" />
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
                    <p className="text-sm text-muted-foreground">{__('No personal API key active.')}</p>
                )}
                <div className="flex flex-wrap gap-2">
                    <Button variant="outline" busy={busy} onClick={generate}>
                        <KeyRound className="size-4" aria-hidden />
                        {shownKey ? __('Rotate API key') : __('Generate API key')}
                    </Button>
                    {shownKey && (
                        <ConfirmDialog
                            trigger={<Button variant="ghost" className="text-destructive">{__('Revoke')}</Button>}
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
                    trigger={<Button variant="outline" className="text-destructive">{__('Delete my account')}</Button>}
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

const ACCOUNT_TABS = () => [
    ['profile', UserRound, __('Profile')],
    ['preferences', SlidersHorizontal, __('Preferences & Spaces')],
    ['security', Shield, __('Security & Access')],
    ['data', Database, __('My data')],
];

export function Account() {
    const [params, setParams] = useSearchParams();
    const rawTab = params.get('tab') || 'profile';
    const valid = ['profile', 'preferences', 'security', 'data'];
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
            <PageHeader title={__('My account')} description={__('Personal details, interface preferences, workspaces, security and data.')} />
            <div className="grid gap-5">
                {params.get('verified') && <Alert variant="success"><CircleCheck /><span>{__('Your address is confirmed.')}</span></Alert>}
                {params.get('error') === 'sso' && <ErrorAlert>{__('The connection with this provider failed.')}</ErrorAlert>}

                <div className="flex flex-wrap gap-1.5 border-b border-hairline pb-3" role="tablist" aria-label={__('Account sections')}>
                    {ACCOUNT_TABS().map(([key, Icon, label]) => (
                        <button
                            key={key}
                            type="button"
                            role="tab"
                            aria-selected={tab === key}
                            onClick={() => setTab(key)}
                            className={cn(
                                'inline-flex h-9 items-center gap-2 rounded-full px-3.5 text-sm font-medium transition-colors',
                                tab === key ? 'bg-primary text-primary-foreground' : 'text-label-2 hover:bg-fill-1 hover:text-label-1',
                            )}
                        >
                            <Icon className="size-4" aria-hidden />
                            {label}
                        </button>
                    ))}
                </div>

                {tab === 'profile' && <Profile />}
                {tab === 'preferences' && (
                    <div className="grid gap-4">
                        <InterfacePreferences />
                        <MySpaces />
                    </div>
                )}
                {tab === 'security' && (
                    <div className="grid gap-4">
                        <EmailAddress />
                        <Password />
                        <PersonalApiKey />
                    </div>
                )}
                {tab === 'data' && <DataAndDeletion />}
            </div>
        </>
    );
}
