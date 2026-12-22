import { useEffect, useState } from 'react';
import { IconAlertTriangle as AlertTriangle, IconCircleCheck as CheckCircle2, IconCompass as Compass, IconCopy as Copy, IconDownload as Download, IconFilePlus as FilePlus2, IconWorld as Globe, IconHelpCircle as HelpCircle, IconKey as KeyRound, IconLock as Lock, IconDeviceDesktop as Monitor, IconPlus as Plus, IconShieldCheck as ShieldCheck, IconSparkles as Sparkles, IconTrash as Trash2, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { LoadError, Loading } from '../common';
import { api, boot, dateTimeOf, humanError, useResource } from '../lib';
import { Button } from '../ui/button';
import { Input, Label } from '../ui/input';
import { Alert, Badge, Card } from '../ui/misc';
import { Switch } from '../ui/switch';

function errorMessageOf(err) {
    if (err && typeof err.status === 'number' && err.status >= 400 && err.status < 500) {
        const serverMsg = err.body?.message || err.data?.message || err.message;
        if (typeof serverMsg === 'string' && serverMsg.trim() !== '' && !serverMsg.startsWith('HTTP ')) {
            return serverMsg;
        }
    }
    return humanError(err);
}

/**
 * Mirrors `CopilotDomainPolicy::normalizeDomainPattern` client-side so invalid entries
 * (e.g. `*`, `*.com`, IP addresses) are caught inline before hitting the API.
 */
function validateDomainInput(raw) {
    let value = String(raw || '').trim().toLowerCase();
    if (!value) {
        return { error: __('Please enter a business domain (e.g. crm.company.com).') };
    }
    if (value.includes('://')) {
        try {
            value = new URL(value).hostname.toLowerCase();
        } catch {
            return { error: __('Invalid domain address. Example: crm.company.com or *.salesforce.com.') };
        }
    } else {
        value = value.split('/')[0].split(':')[0].replace(/\.+$/, '');
    }

    const isWildcard = value.startsWith('*.');
    const base = isWildcard ? value.slice(2) : value;
    if (!base || base.length > 253) {
        return { error: __('Invalid domain address. Example: crm.company.com or *.salesforce.com.') };
    }
    if (/^\d{1,3}(\.\d{1,3}){3}$/.test(base)) {
        return { error: __('IP addresses are not allowed. Use a domain name such as crm.company.com.') };
    }
    const labels = base.split('.');
    if (labels.length < 2) {
        return { error: __('Enter a full domain name (e.g. crm.company.com or *.salesforce.com).') };
    }
    for (const label of labels) {
        if (!label || label.length > 63 || !/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/.test(label)) {
            return { error: __('Invalid domain address. Example: crm.company.com or *.salesforce.com.') };
        }
    }
    return { value: isWildcard ? `*.${base}` : base };
}

/**
 * Lot 16, PR 16.2: Reusable Chrome & Edge Copilot extension setup & personal/workspace keys card.
 * Used both in `Mon compte › Sécurité & accès` (`scope="personal"`, accessible to learners & all roles)
 * and in `Suivi › Copilote` (`scope="workspace"`, for creators & admins).
 */
export function CopilotExtensionCard({ scope = 'personal', base = '', entitledWeb: entitledProp }) {
    const query = scope === 'workspace' ? '?scope=workspace' : '';
    const tokensRes = useResource(
        () => api('GET', `/api/copilot/tokens${query}`),
        `copilot-tokens-${scope}-${base}`,
    );

    const [tokenLabel, setTokenLabel] = useState('');
    const [creatingToken, setCreatingToken] = useState(false);
    const [newSecret, setNewSecret] = useState(null); // { id, secret }
    const [revokingId, setRevokingId] = useState(null);

    const payload = tokensRes.data?.data ?? {};
    const tokens = Array.isArray(payload.tokens) ? payload.tokens : [];
    const entitledWeb = entitledProp !== undefined ? Boolean(entitledProp) : Boolean(payload.plan_enabled);
    const desktopEnabled = Boolean(payload.desktop_enabled);
    const allowedDomains = Array.isArray(payload.allowed_domains) ? payload.allowed_domains : [];
    const originUrl = typeof window !== 'undefined' ? window.location.origin : '';
    const isInitialLoading = tokensRes.loading && !tokensRes.data;

    const createToken = async (e) => {
        e.preventDefault();
        setCreatingToken(true);
        try {
            const res = await api('POST', '/api/copilot/tokens', {
                label: tokenLabel.trim() || __('Browser extension'),
            });
            const secret = res?.data?.secret || null;
            const id = res?.data?.token?.id || null;
            setNewSecret(secret ? { id, secret } : null);
            setTokenLabel('');
            await tokensRes.reload();
            toast.success(__('Copilot extension key created.'));
        } catch (err) {
            toast.error(errorMessageOf(err));
        } finally {
            setCreatingToken(false);
        }
    };

    const revokeToken = async (tid) => {
        setRevokingId(tid);
        try {
            await api('DELETE', `/api/copilot/tokens/${tid}`);
            if (newSecret && newSecret.id === tid) {
                setNewSecret(null);
            }
            await tokensRes.reload();
            toast.success(__('Copilot extension key revoked.'));
        } catch (err) {
            toast.error(errorMessageOf(err));
        } finally {
            setRevokingId(null);
        }
    };

    const copyText = async (text, msg) => {
        try {
            await navigator.clipboard.writeText(text);
            toast.success(msg);
        } catch {
            toast.error(__('Unable to copy automatically.'));
        }
    };

    return (
        <Card className="grid min-w-0 content-start gap-4 p-5 sm:p-6" data-testid="copilot-extension-card">
            <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                <div className="flex min-w-0 items-center gap-2">
                    <KeyRound className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                    <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">{__('Chrome & Edge extension')}</h2>
                    <Badge variant="outline">{__('No screenshot')}</Badge>
                </div>
                <Button type="button" size="xs" variant="outline" asChild>
                    <a
                        href={boot.agent?.chrome_extension || '/downloads/demobox-chrome-extension.zip'}
                        {...(/^https?:\/\//i.test(boot.agent?.chrome_extension || '')
                            ? { target: '_blank', rel: 'noopener noreferrer' }
                            : { download: 'demobox-chrome-extension.zip' })}
                    >
                        <Download className="size-3.5" aria-hidden />
                        {__('Download extension (.zip)')}
                    </a>
                </Button>
            </div>

            {isInitialLoading ? (
                <p className="text-sm text-[var(--ds-text-muted)]">{__('Loading extension settings…')}</p>
            ) : (
                <>
                    {!entitledWeb && scope === 'personal' && (
                        <Alert variant="warning" className="min-w-0" data-testid="copilot-personal-upgrade-notice">
                            <Lock className="size-4 shrink-0 text-[var(--ds-yellow)]" aria-hidden />
                            <p className="min-w-0 flex-1 text-sm text-[var(--ds-text-primary)]">
                                {__('The In-The-Flow Web Copilot is included in the Pro and Enterprise plans. Ask your administrator to enable it for your company.')}
                            </p>
                        </Alert>
                    )}

                    <ol className="grid min-w-0 list-decimal gap-1.5 pl-5 text-sm text-[var(--ds-text-secondary)] break-words">
                        <li>{__('Download and unzip the extension above, open chrome://extensions (or edge://extensions), enable Developer mode, and load the unzipped folder.')}</li>
                        <li>{__('Generate a personal Copilot key below and copy it (it is shown only once).')}</li>
                        <li>
                            {__('Paste your DemoBox address and personal key in the extension side panel.')}
                            {originUrl && (
                                <Button
                                    type="button"
                                    size="xs"
                                    variant="ghost"
                                    className="ml-1 inline-flex align-baseline"
                                    onClick={() => copyText(originUrl, __('DemoBox address copied.'))}
                                >
                                    <Copy className="size-3" aria-hidden />
                                    {__('Copy address')}
                                </Button>
                            )}
                        </li>
                    </ol>

                    {scope === 'personal' && entitledWeb && (
                        <div className="flex min-w-0 flex-wrap items-center gap-1.5 text-xs text-[var(--ds-text-secondary)]">
                            <span className="font-medium text-[var(--ds-text-muted)]">{__('Authorized tools:')}</span>
                            {allowedDomains.length === 0 ? (
                                <span>{__('No domain authorized yet by your administrator.')}</span>
                            ) : (
                                allowedDomains.map((d) => (
                                    <Badge key={d} variant="outline">{d}</Badge>
                                ))
                            )}
                        </div>
                    )}

                    {scope === 'personal' && entitledWeb && desktopEnabled && (
                        <p className="text-xs text-[var(--ds-text-secondary)]" data-testid="copilot-personal-desktop-note">
                            {__('This same personal key also connects the Windows Desktop Copilot (Alt+Space).')}
                        </p>
                    )}

                    {entitledWeb && (
                        <form onSubmit={createToken} className="flex min-w-0 flex-col gap-2 sm:flex-row">
                            <div className="min-w-0 flex-1">
                                <Label htmlFor={`copilot-token-label-${scope}`} className="sr-only">
                                    {__('Extension key name')}
                                </Label>
                                <Input
                                    id={`copilot-token-label-${scope}`}
                                    value={tokenLabel}
                                    onChange={(e) => setTokenLabel(e.target.value)}
                                    placeholder={__('Key name (e.g. Office Chrome)')}
                                    maxLength={120}
                                    disabled={creatingToken}
                                    data-testid="copilot-token-label"
                                />
                            </div>
                            <Button
                                type="submit"
                                variant="default"
                                busy={creatingToken}
                                disabled={creatingToken}
                                data-testid="copilot-token-create"
                            >
                                <KeyRound className="size-4" aria-hidden />
                                {__('Generate key')}
                            </Button>
                        </form>
                    )}

                    {newSecret && (
                        <Alert variant="success" className="min-w-0" data-testid="copilot-token-secret-alert">
                            <div className="grid min-w-0 flex-1 gap-2">
                                <div className="flex items-start justify-between gap-2">
                                    <p className="text-sm font-medium text-[var(--ds-text-primary)]">
                                        {__('Copy this key now — it will never be shown again.')}
                                    </p>
                                    <Button
                                        type="button"
                                        size="xs"
                                        variant="ghost"
                                        className="h-auto p-0.5"
                                        onClick={() => setNewSecret(null)}
                                        aria-label={__('Close')}
                                    >
                                        <X className="size-3.5" aria-hidden />
                                    </Button>
                                </div>
                                <div className="flex min-w-0 flex-wrap items-center gap-2">
                                    <code className="min-w-0 flex-1 break-all rounded bg-[var(--ds-fill-ghost-hover)] px-2 py-1 font-mono text-xs text-[var(--ds-text-primary)]">
                                        {newSecret.secret}
                                    </code>
                                    <Button
                                        type="button"
                                        size="xs"
                                        variant="outline"
                                        onClick={() => copyText(newSecret.secret, __('Copilot key copied.'))}
                                        data-testid="copilot-token-copy"
                                    >
                                        <Copy className="size-3.5" aria-hidden />
                                        {__('Copy')}
                                    </Button>
                                </div>
                            </div>
                        </Alert>
                    )}

                    {tokens.length === 0 ? (
                        <p className="text-xs text-[var(--ds-text-muted)]" data-testid="copilot-tokens-empty">
                            {__('No extension key generated yet.')}
                        </p>
                    ) : (
                        <ul className="grid min-w-0 gap-2" data-testid="copilot-tokens-list">
                            {tokens.map((tok) => (
                                <li
                                    key={tok.id}
                                    className="flex min-w-0 flex-col gap-2 rounded-lg border border-[var(--ds-border)] px-3 py-2.5 text-sm sm:flex-row sm:items-center sm:justify-between"
                                >
                                    <div className="min-w-0 flex-1">
                                        <div className="flex min-w-0 flex-wrap items-center gap-1.5">
                                            <span className="font-medium text-[var(--ds-text-primary)] break-words">{tok.label}</span>
                                            <Badge variant={tok.active ? 'success' : 'outline'}>
                                                {tok.active ? __('Active') : __('Revoked')}
                                            </Badge>
                                        </div>
                                        <div className="mt-0.5 flex min-w-0 flex-wrap items-center gap-x-3 gap-y-0.5 text-xs text-[var(--ds-text-muted)]">
                                            <span className="font-mono">{tok.token_prefix}</span>
                                            {scope === 'workspace' && tok.user_name && (
                                                <span>{tok.user_name}</span>
                                            )}
                                            <span>
                                                {tok.last_used_at
                                                    ? __('Last used :date', { date: dateTimeOf(tok.last_used_at) })
                                                    : __('Never used')}
                                            </span>
                                        </div>
                                    </div>
                                    {tok.active && (
                                        <Button
                                            type="button"
                                            size="xs"
                                            variant="ghost"
                                            busy={revokingId === tok.id}
                                            disabled={revokingId !== null}
                                            onClick={() => revokeToken(tok.id)}
                                            data-testid={`revoke-copilot-token-${tok.id}`}
                                        >
                                            <Trash2 className="size-3.5" aria-hidden />
                                            {__('Revoke')}
                                        </Button>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </>
            )}
        </Card>
    );
}

/**
 * Lot 16, PR 16.2: Enterprise domain allowlist card for `/app/copilot`.
 */
function CopilotDomainsCard({ base, entitledWeb }) {
    const domainsRes = useResource(
        () => api('GET', `${base}/copilot/domains`),
        `copilot-domains-${base}`,
    );

    const [draftDomains, setDraftDomains] = useState([]);
    const [initialized, setInitialized] = useState(false);
    const [domainInput, setDomainInput] = useState('');
    const [domainError, setDomainError] = useState(null);
    const [savingDomains, setSavingDomains] = useState(false);

    const remoteDomains = Array.isArray(domainsRes.data?.data?.allowed_domains)
        ? domainsRes.data.data.allowed_domains
        : [];
    const isInitialLoading = domainsRes.loading && !domainsRes.data;

    useEffect(() => {
        if (domainsRes.data && !initialized) {
            setDraftDomains(remoteDomains);
            setInitialized(true);
        }
    }, [domainsRes.data, initialized, remoteDomains]);

    const domainsDirty = initialized && (
        draftDomains.length !== remoteDomains.length
        || draftDomains.some((d, idx) => d !== remoteDomains[idx])
    );

    const canManageDomains = Boolean(domainsRes.data?.data?.can_manage);

    const addDomain = (e) => {
        if (e) e.preventDefault();
        const check = validateDomainInput(domainInput);
        if (check.error) {
            setDomainError(check.error);
            return;
        }
        setDomainError(null);
        if (draftDomains.includes(check.value)) {
            setDomainInput('');
            return;
        }
        setDraftDomains((prev) => [...prev, check.value]);
        setDomainInput('');
    };

    const removeDomain = (target) => {
        setDomainError(null);
        setDraftDomains((prev) => prev.filter((d) => d !== target));
    };

    const saveDomains = async () => {
        setSavingDomains(true);
        setDomainError(null);
        try {
            const res = await api('PUT', `${base}/copilot/domains`, { allowed_domains: draftDomains });
            const saved = Array.isArray(res?.data?.allowed_domains) ? res.data.allowed_domains : [];
            setDraftDomains(saved);
            await domainsRes.reload();
            toast.success(__('Allowed domains saved.'));
        } catch (err) {
            const msg = errorMessageOf(err);
            setDomainError(msg);
            toast.error(msg);
        } finally {
            setSavingDomains(false);
        }
    };

    return (
        <Card className="grid min-w-0 content-start gap-4 p-5 sm:p-6" data-testid="copilot-domains-card">
            <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                <div className="flex min-w-0 items-center gap-2">
                    <Globe className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                    <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">{__('Allowed business domains')}</h2>
                </div>
                {!isInitialLoading && (
                    <Badge variant={draftDomains.length > 0 ? 'success' : 'warning'}>
                        {draftDomains.length === 0
                            ? __('No domain')
                            : draftDomains.length === 1
                                ? __('1 domain')
                                : __(':n domains', { n: draftDomains.length })}
                    </Badge>
                )}
            </div>
            <p className="text-sm text-[var(--ds-text-secondary)]">
                {__('List only the web addresses of your business tools (for example crm.company.com or *.salesforce.com). The extension stays completely inactive on all other sites, with zero screenshots.')}
            </p>

            {isInitialLoading ? (
                <p className="text-sm text-[var(--ds-text-muted)]">{__('Loading authorized domains…')}</p>
            ) : (
                <>
                    {canManageDomains ? (
                        <div className="grid min-w-0 gap-1.5">
                            <form onSubmit={addDomain} className="flex min-w-0 flex-col gap-2 sm:flex-row">
                                <div className="min-w-0 flex-1">
                                    <Label htmlFor="copilot-domain-input" className="sr-only">
                                        {__('Business domain')}
                                    </Label>
                                    <Input
                                        id="copilot-domain-input"
                                        value={domainInput}
                                        onChange={(e) => {
                                            setDomainInput(e.target.value);
                                            if (domainError) setDomainError(null);
                                        }}
                                        placeholder={__('e.g. crm.company.com or *.salesforce.com')}
                                        disabled={!entitledWeb || savingDomains}
                                        data-testid="copilot-domain-input"
                                    />
                                </div>
                                <Button
                                    type="submit"
                                    variant="outline"
                                    disabled={!entitledWeb || !domainInput.trim() || savingDomains}
                                    data-testid="copilot-domain-add"
                                >
                                    <Plus className="size-4" aria-hidden />
                                    {__('Add')}
                                </Button>
                            </form>
                            {domainError && (
                                <p className="text-xs text-[var(--ds-danger)]" role="alert" data-testid="copilot-domain-error">
                                    {domainError}
                                </p>
                            )}
                        </div>
                    ) : (
                        <p className="text-xs text-[var(--ds-text-muted)]" data-testid="copilot-domains-readonly-note">
                            {__('Only a company administrator can edit allowed business domains.')}
                        </p>
                    )}

                    {draftDomains.length === 0 ? (
                        <div
                            className="flex items-start gap-3 rounded-lg border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/40 px-4 py-3 text-sm text-[var(--ds-text-secondary)]"
                            data-testid="copilot-domains-empty"
                        >
                            <ShieldCheck className="mt-0.5 size-4 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                            <span>
                                {__('No domain authorized yet. Add at least one business tool domain so the browser extension can guide your teams.')}
                            </span>
                        </div>
                    ) : (
                        <div className="flex min-w-0 flex-wrap gap-2" data-testid="copilot-domains-list">
                            {draftDomains.map((domain) => (
                                <span
                                    key={domain}
                                    className="inline-flex max-w-full items-center gap-1.5 rounded-full border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)] px-3 py-1 font-mono text-xs text-[var(--ds-text-primary)]"
                                >
                                    <span className="break-all">{domain}</span>
                                    {canManageDomains && entitledWeb && (
                                        <Button
                                            type="button"
                                            size="xs"
                                            variant="ghost"
                                            className="h-auto p-0.5"
                                            onClick={() => removeDomain(domain)}
                                            aria-label={__('Remove :domain', { domain })}
                                        >
                                            <X className="size-3" aria-hidden />
                                        </Button>
                                    )}
                                </span>
                            ))}
                        </div>
                    )}

                    {canManageDomains && (
                        <div className="flex flex-wrap items-center justify-between gap-2 pt-1">
                            <span className="text-xs text-[var(--ds-text-muted)]">
                                {domainsDirty ? __('Unsaved changes') : __('Changes apply immediately to connected extensions.')}
                            </span>
                            <Button
                                type="button"
                                variant="default"
                                busy={savingDomains}
                                disabled={!entitledWeb || !domainsDirty || savingDomains}
                                onClick={saveDomains}
                                data-testid="copilot-domains-save"
                            >
                                {__('Save domains')}
                            </Button>
                        </div>
                    )}
                </>
            )}
        </Card>
    );
}

/**
 * Lot 16, PR 16.3: Windows Desktop MSIX Learner profile (`Poste Apprenant — Copilote seul`)
 * configuration card with explicit enterprise opt-in for on-demand visual capture.
 */
function CopilotDesktopCard({ base }) {
    const res = useResource(
        () => api('GET', `${base}/copilot/desktop-settings`),
        `copilot-desktop-settings-${base}`,
    );
    const [saving, setSaving] = useState(false);

    const payload = res.data?.data ?? {};
    const entitledDesktop = Boolean(payload.entitled_desktop);
    const visualOptIn = Boolean(payload.desktop_visual_opt_in);
    const autoPiiBlur = Boolean(payload.auto_pii_blur);
    const canManage = Boolean(payload.can_manage);
    const isInitialLoading = res.loading && !res.data;
    const originUrl = typeof window !== 'undefined' ? window.location.origin : '';
    const cliSnippet = `demobox-copilote --serveur ${originUrl || 'https://votre-demobox.com'} --cle <votre_cle_dbx_cop>`;

    const toggleOptIn = async (next) => {
        setSaving(true);
        try {
            await api('PUT', `${base}/copilot/desktop-settings`, { desktop_visual_opt_in: next });
            await res.reload();
            toast.success(
                next
                    ? __('Explicit visual capture enabled for Windows Desktop Copilot.')
                    : __('Explicit visual capture disabled for Windows Desktop Copilot.'),
            );
        } catch (err) {
            toast.error(errorMessageOf(err));
        } finally {
            setSaving(false);
        }
    };

    const copyCli = async () => {
        try {
            await navigator.clipboard.writeText(cliSnippet);
            toast.success(__('Command copied.'));
        } catch {
            toast.error(__('Unable to copy automatically.'));
        }
    };

    return (
        <Card className="grid min-w-0 content-start gap-4 p-5 sm:p-6" data-testid="copilot-desktop-card">
            <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                <div className="flex min-w-0 items-center gap-2">
                    <Monitor className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                    <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">
                        {__('Windows Desktop Copilot (Learner PC)')}
                    </h2>
                </div>
                {!isInitialLoading && (
                    <div className="flex flex-wrap items-center gap-1.5">
                        <Badge variant={entitledDesktop ? 'success' : 'outline'}>
                            {entitledDesktop ? __('Enterprise included') : __('Enterprise plan')}
                        </Badge>
                        {autoPiiBlur && (
                            <Badge variant="success">{__('Auto PII blur active')}</Badge>
                        )}
                    </div>
                )}
            </div>

            <p className="text-sm text-[var(--ds-text-secondary)]">
                {__('Deploy the read-only MSIX Learner profile on Windows PCs. Learners press Alt+Space to get step-by-step guidance: only the active software name and window title are read, with zero background screenshots and non-blocking click-through highlights.')}
            </p>

            {isInitialLoading ? (
                <p className="text-sm text-[var(--ds-text-muted)]">{__('Loading Windows Desktop settings…')}</p>
            ) : (
                <>
                    {!entitledDesktop && (
                        <Alert variant="warning" className="min-w-0" data-testid="copilot-desktop-upgrade-notice">
                            <Lock className="size-4 shrink-0 text-[var(--ds-yellow)]" aria-hidden />
                            <p className="min-w-0 flex-1 text-sm text-[var(--ds-text-primary)]">
                                {__('The Windows Desktop Copilot (MSIX Learner profile) is included in the Enterprise plan.')}
                            </p>
                        </Alert>
                    )}

                    <div className="flex min-w-0 items-start justify-between gap-4 rounded-lg border border-[var(--ds-border)] px-4 py-3">
                        <div className="min-w-0 flex-1">
                            <p className="text-sm font-medium text-[var(--ds-text-primary)]">
                                {__('Allow on-demand visual capture on explicit click')}
                            </p>
                            <p className="mt-0.5 text-xs text-[var(--ds-text-secondary)]">
                                {__('Off by default. Even when enabled, the agent never captures the screen in the background: a visual capture is only taken if the learner explicitly clicks to ask for visual help.')}
                            </p>
                            {!canManage && entitledDesktop && (
                                <p className="mt-1 text-xs text-[var(--ds-text-muted)]">
                                    {__('Only a company administrator can change this setting.')}
                                </p>
                            )}
                        </div>
                        <Switch
                            checked={visualOptIn}
                            disabled={!entitledDesktop || !canManage || saving}
                            onCheckedChange={toggleOptIn}
                            aria-label={__('Allow on-demand visual capture on explicit click')}
                            data-testid="copilot-desktop-visual-switch"
                        />
                    </div>

                    <div className="grid min-w-0 gap-1.5 rounded-lg border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/40 px-4 py-3">
                        <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                            <span className="text-xs font-medium text-[var(--ds-text-secondary)]">
                                {__('Launch command (MSIX Learner profile)')}
                            </span>
                            <Button
                                type="button"
                                size="xs"
                                variant="ghost"
                                onClick={copyCli}
                                data-testid="copilot-desktop-copy-cli"
                            >
                                <Copy className="size-3" aria-hidden />
                                {__('Copy')}
                            </Button>
                        </div>
                        <div className="min-w-0 overflow-x-auto pb-1">
                            <code className="block whitespace-pre font-mono text-xs text-[var(--ds-text-primary)]">
                                {cliSnippet}
                            </code>
                        </div>
                    </div>
                </>
            )}
        </Card>
    );
}

/**
 * Lot 16, PR 16.1, 16.2 & 16.3 (C6): In-The-Flow Copilot analytics, friction points, unanswered queries,
 * enterprise domain allowlist, Chrome/Edge extension, and Windows Desktop MSIX Learner profile (`/app/copilot`).
 */
export function CopilotInsightsPanel({ base }) {
    const res = useResource(
        () => api('GET', `${base}/copilot/insights`),
        `copilot-insights-${base}`,
    );
    const [busyGapId, setBusyGapId] = useState(null);

    if (res.loading && !res.data) {
        return <Loading />;
    }
    if (res.error && !res.data) {
        return <LoadError error={res.error} retry={res.reload} />;
    }

    const data = res.data?.data ?? {};
    const kpis = data.kpis ?? {};
    const frictionSteps = Array.isArray(data.friction_steps) ? data.friction_steps : [];
    const unansweredGaps = Array.isArray(data.unanswered_gaps) ? data.unanswered_gaps : [];

    const convertGap = async (gid) => {
        setBusyGapId(gid);
        try {
            await api('POST', `${base}/copilot/gaps/${gid}/convert-draft`);
            await res.reload();
            toast.success(__('Draft tutorial request created.'));
        } catch (err) {
            toast.error(errorMessageOf(err));
        } finally {
            setBusyGapId(null);
        }
    };

    const dismissGap = async (gid) => {
        setBusyGapId(gid);
        try {
            await api('POST', `${base}/copilot/gaps/${gid}/dismiss`);
            await res.reload();
            toast.success(__('Unanswered question dismissed.'));
        } catch (err) {
            toast.error(errorMessageOf(err));
        } finally {
            setBusyGapId(null);
        }
    };

    return (
        <div className="grid min-w-0 gap-5" data-testid="copilot-insights-panel">
            {!data.entitled_web && (
                <Alert variant="warning" className="min-w-0" data-testid="copilot-upgrade-notice">
                    <Lock className="size-4 shrink-0 text-[var(--ds-yellow)]" aria-hidden />
                    <p className="min-w-0 flex-1 text-sm text-[var(--ds-text-primary)]">
                        {__('The In-The-Flow Web Copilot is included in the Pro plan, and the hybrid Web + Windows Desktop Copilot is included in the Enterprise plan.')}
                    </p>
                </Alert>
            )}

            {/* KPI Summary Row */}
            <div className="grid min-w-0 grid-cols-2 gap-3 lg:grid-cols-4" data-testid="copilot-kpi-grid">
                <Card className="grid min-w-0 gap-1 p-4">
                    <span className="text-xs font-medium text-[var(--ds-text-muted)]">{__('Guided helps')}</span>
                    <span className="text-2xl font-semibold tabular-nums text-[var(--ds-text-primary)]">{kpis.total_hits ?? 0}</span>
                </Card>
                <Card className="grid min-w-0 gap-1 p-4">
                    <span className="text-xs font-medium text-[var(--ds-text-muted)]">{__('Coverage rate')}</span>
                    <span className="text-2xl font-semibold tabular-nums text-[var(--ds-text-primary)]">
                        {kpis.coverage_rate === null || kpis.coverage_rate === undefined ? '—' : `${kpis.coverage_rate} %`}
                    </span>
                </Card>
                <Card className="grid min-w-0 gap-1 p-4">
                    <span className="text-xs font-medium text-[var(--ds-text-muted)]">{__('Friction points')}</span>
                    <span className="text-2xl font-semibold tabular-nums text-[var(--ds-text-primary)]">{kpis.total_frictions ?? 0}</span>
                </Card>
                <Card className="grid min-w-0 gap-1 p-4">
                    <span className="text-xs font-medium text-[var(--ds-text-muted)]">{__('Unanswered questions')}</span>
                    <span className="text-2xl font-semibold tabular-nums text-[var(--ds-text-primary)]">{kpis.open_gaps_count ?? 0}</span>
                </Card>
            </div>

            {/* Enterprise Domain Allowlist, Chrome/Edge Extension & Windows Desktop MSIX Learner Setup */}
            <div className="grid min-w-0 gap-5">
                <CopilotDomainsCard base={base} entitledWeb={Boolean(data.entitled_web)} />
                <CopilotExtensionCard scope="workspace" base={base} entitledWeb={Boolean(data.entitled_web)} />
                <CopilotDesktopCard base={base} />
            </div>

            {/* C6 Per-Step Friction Points */}
            <Card className="grid min-w-0 gap-4 p-5 sm:p-6" data-testid="copilot-friction-card">
                <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                    <div className="flex min-w-0 items-center gap-2">
                        <AlertTriangle className="size-4 shrink-0 text-[var(--ds-yellow)]" aria-hidden />
                        <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">{__('Steps with highest friction')}</h2>
                    </div>
                    <div className="flex flex-wrap items-center gap-1.5">
                        <Badge variant={data.entitled_web ? 'success' : 'outline'}>{__('Web Copilot')}</Badge>
                        <Badge variant={data.entitled_desktop ? 'success' : 'outline'}>{__('Windows Desktop')}</Badge>
                    </div>
                </div>
                <p className="text-sm text-[var(--ds-text-secondary)]">
                    {__('Identify the exact software steps where learners repeatedly ask for help or get stuck, so you can clarify or re-record only what matters.')}
                </p>

                {frictionSteps.length === 0 ? (
                    <div
                        className="flex items-start gap-3 rounded-lg border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/40 px-4 py-3.5 text-sm text-[var(--ds-text-secondary)]"
                        data-testid="copilot-friction-empty"
                    >
                        <Compass className="mt-0.5 size-4 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                        <span>
                            {__('No step friction recorded yet. As learners use the In-The-Flow Copilot on your web apps or Windows software, the most challenging steps will surface here automatically.')}
                        </span>
                    </div>
                ) : (
                    <ul className="grid min-w-0 gap-2" data-testid="copilot-friction-list">
                        {frictionSteps.map((step) => {
                            const rateVariant = step.friction_rate >= 50
                                ? 'destructive'
                                : step.friction_rate >= 20
                                    ? 'warning'
                                    : 'default';
                            return (
                                <li
                                    key={step.id}
                                    className="flex min-w-0 flex-col gap-2 rounded-lg border border-[var(--ds-border)] px-3.5 py-2.5 text-sm sm:flex-row sm:items-center sm:justify-between"
                                >
                                    <div className="min-w-0 flex-1">
                                        <div className="flex min-w-0 flex-wrap items-center gap-1.5">
                                            <Badge variant="outline">{__('Step :n', { n: step.step_index })}</Badge>
                                            <p className="font-medium text-[var(--ds-text-primary)] break-words">{step.step_label}</p>
                                            <Badge variant="default">
                                                {step.channel === 'desktop' ? __('Windows') : __('Web')}
                                            </Badge>
                                        </div>
                                        {step.context && (
                                            <p className="mt-0.5 break-all font-mono text-xs text-[var(--ds-text-muted)]">{step.context}</p>
                                        )}
                                    </div>
                                    <div className="flex shrink-0 flex-wrap items-center gap-1.5">
                                        <Badge variant="outline">
                                            {step.hits_count === 1
                                                ? __('1 help')
                                                : __(':n helps', { n: step.hits_count })}
                                        </Badge>
                                        <Badge variant={rateVariant}>
                                            {__(':n% friction', { n: step.friction_rate })}
                                        </Badge>
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                )}
            </Card>

            {/* Unanswered Copilot Queries -> Direct Draft Tutorial Loop */}
            <Card className="grid min-w-0 gap-4 p-5 sm:p-6" data-testid="copilot-gaps-card">
                <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                    <div className="flex min-w-0 items-center gap-2">
                        <HelpCircle className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                        <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">{__('Unanswered Copilot questions')}</h2>
                    </div>
                    <Badge variant="outline">{unansweredGaps.length}</Badge>
                </div>
                <p className="text-sm text-[var(--ds-text-secondary)]">
                    {__('Screens and questions where no verified procedure matched yet. Turn recurring needs into a draft tutorial request in one click.')}
                </p>

                {unansweredGaps.length === 0 ? (
                    <div
                        className="flex items-start gap-3 rounded-lg border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/40 px-4 py-3.5 text-sm text-[var(--ds-text-secondary)]"
                        data-testid="copilot-gaps-empty"
                    >
                        <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-[var(--ds-green)]" aria-hidden />
                        <span>
                            {__('No unanswered Copilot questions right now. Every recurring gap detected in the field will appear here for your creators.')}
                        </span>
                    </div>
                ) : (
                    <ul className="grid min-w-0 gap-2" data-testid="copilot-gaps-list">
                        {unansweredGaps.map((gap) => (
                            <li
                                key={gap.id}
                                className="flex min-w-0 flex-col gap-2.5 rounded-lg border border-[var(--ds-border)] px-3.5 py-3 text-sm sm:flex-row sm:items-center sm:justify-between"
                            >
                                <div className="min-w-0 flex-1">
                                    <div className="flex min-w-0 flex-wrap items-center gap-1.5">
                                        <p className="font-medium text-[var(--ds-text-primary)] break-words">{gap.query_text}</p>
                                        <Badge variant="warning">
                                            {__(':n× requested', { n: gap.occurrences })}
                                        </Badge>
                                        <Badge variant="outline">
                                            {gap.channel === 'desktop' ? (
                                                <span className="inline-flex items-center gap-1">
                                                    <Monitor className="size-3" aria-hidden />
                                                    {__('Windows')}
                                                </span>
                                            ) : (
                                                <span className="inline-flex items-center gap-1">
                                                    <Sparkles className="size-3" aria-hidden />
                                                    {__('Web')}
                                                </span>
                                            )}
                                        </Badge>
                                    </div>
                                    <div className="mt-1 flex min-w-0 flex-wrap items-center gap-x-3 gap-y-0.5 text-xs text-[var(--ds-text-muted)]">
                                        {gap.context && <span className="break-all font-mono">{gap.context}</span>}
                                        <span className="whitespace-nowrap">{__('Last seen :date', { date: dateTimeOf(gap.last_seen_at) })}</span>
                                    </div>
                                </div>
                                <div className="flex shrink-0 flex-wrap items-center gap-1.5">
                                    <Button
                                        type="button"
                                        size="xs"
                                        variant="default"
                                        busy={busyGapId === gap.id}
                                        disabled={busyGapId !== null}
                                        onClick={() => convertGap(gap.id)}
                                        data-testid={`convert-gap-${gap.id}`}
                                    >
                                        <FilePlus2 className="size-3.5" aria-hidden />
                                        {__('Create draft tutorial')}
                                    </Button>
                                    <Button
                                        type="button"
                                        size="xs"
                                        variant="ghost"
                                        disabled={busyGapId !== null}
                                        onClick={() => dismissGap(gap.id)}
                                        data-testid={`dismiss-gap-${gap.id}`}
                                    >
                                        <X className="size-3.5" aria-hidden />
                                        {__('Dismiss')}
                                    </Button>
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
            </Card>
        </div>
    );
}
