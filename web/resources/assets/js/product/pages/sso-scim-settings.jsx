import { useCallback, useEffect, useState } from 'react';
import { IconCheck as Check, IconCopy as Copy, IconEyeOff as EyeOff, IconKey as KeyRound, IconLock as Lock, IconPlus as Plus, IconShieldCheck as ShieldCheck, IconTrash as Trash2, IconUserPlus as UserPlus } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { LoadError, Loading } from '../common';
import { api, dateTimeOf, humanError } from '../lib';
import { Button } from '../ui/button';
import { Input, Label, NumberInput } from '../ui/input';
import { Alert, Badge, Card } from '../ui/misc';
import { Select } from '../ui/select';
import { Switch } from '../ui/switch';
import { McpServerCard } from './mcp-server-settings';

const ALL_NEW_MEMBERS = '__all__';

/**
 * Lot 14, PR 14.3: Workspace SSO (Microsoft Entra ID / Google Workspace),
 * SCIM 2.0 Bearer tokens (Enterprise), and C3 automatic onboarding rules.
 */
export function IdentityProvisioningSection({ base }) {
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState(null);

    const [sso, setSso] = useState(null);
    const [provider, setProvider] = useState('microsoft');
    const [ssoEnabled, setSsoEnabled] = useState(false);
    const [tenantId, setTenantId] = useState('');
    const [domainsText, setDomainsText] = useState('');
    const [enforceSso, setEnforceSso] = useState(false);
    const [defaultRole, setDefaultRole] = useState('learner');
    const [savingSso, setSavingSso] = useState(false);

    const [scim, setScim] = useState(null);
    const [tokenLabel, setTokenLabel] = useState('');
    const [creatingToken, setCreatingToken] = useState(false);
    const [freshToken, setFreshToken] = useState(null);
    const [freshTokenId, setFreshTokenId] = useState(null);
    const [copiedToken, setCopiedToken] = useState(false);
    const [copiedEndpoint, setCopiedEndpoint] = useState(false);

    const [rules, setRules] = useState([]);
    const [choices, setChoices] = useState({ items: [], teams: [] });
    const [ruleTeam, setRuleTeam] = useState(ALL_NEW_MEMBERS);
    const [ruleItem, setRuleItem] = useState('');
    const [ruleDueDays, setRuleDueDays] = useState('14');
    const [creatingRule, setCreatingRule] = useState(false);

    const [privacy, setPrivacy] = useState(null);
    const [savingPrivacy, setSavingPrivacy] = useState(false);

    const loadAll = useCallback(async () => {
        setLoading(true);
        setError(null);
        try {
            const [ssoRes, scimRes, rulesRes, choicesRes, privacyRes] = await Promise.all([
                api('GET', `${base}/sso`),
                api('GET', `${base}/scim/tokens`),
                api('GET', `${base}/onboarding-rules`),
                api('GET', `${base}/assignments/choices`).catch(() => ({ data: { items: [], teams: [] } })),
                api('GET', `${base}/privacy`),
            ]);
            const s = ssoRes?.data ?? {};
            const allowedDomains = Array.isArray(s.allowed_domains) ? s.allowed_domains : [];
            setSso(s);
            setProvider(s.provider || 'microsoft');
            setSsoEnabled(Boolean(s.enabled));
            setTenantId(s.tenant_id || '');
            setDomainsText(allowedDomains.join(', '));
            setEnforceSso(Boolean(s.enforce_sso));
            setDefaultRole(s.default_role || 'learner');

            setScim(scimRes?.data ?? {});
            setRules(Array.isArray(rulesRes?.data) ? rulesRes.data : []);
            setPrivacy(privacyRes?.data ?? {});
            const rawCh = choicesRes?.data ?? {};
            const ch = {
                items: Array.isArray(rawCh.items) ? rawCh.items : [],
                teams: Array.isArray(rawCh.teams) ? rawCh.teams : [],
            };
            setChoices(ch);
            if (!ruleItem && ch.items.length > 0) {
                setRuleItem(`${ch.items[0].kind}:${ch.items[0].id}`);
            }
        } catch (e) {
            setError(e);
        } finally {
            setLoading(false);
        }
    }, [base]);

    useEffect(() => {
        loadAll();
    }, [loadAll]);

    const saveSso = async (e) => {
        e.preventDefault();
        setSavingSso(true);
        try {
            const allowedDomains = domainsText
                .split(/[\s,;]+/)
                .map((d) => d.trim().toLowerCase())
                .filter(Boolean);
            const res = await api('PUT', `${base}/sso`, {
                provider,
                enabled: ssoEnabled,
                tenant_id: tenantId.trim() || null,
                allowed_domains: allowedDomains,
                enforce_sso: enforceSso,
                default_role: defaultRole,
            });
            setSso(res?.data ?? sso);
            toast.success(__('SSO settings saved.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSavingSso(false);
        }
    };

    const generateToken = async (e) => {
        e.preventDefault();
        if (!tokenLabel.trim()) {
            toast.error(__('Give this SCIM token a name.'));
            return;
        }
        setCreatingToken(true);
        try {
            const res = await api('POST', `${base}/scim/tokens`, { label: tokenLabel.trim() });
            setFreshToken(res?.data?.token ?? null);
            setFreshTokenId(res?.data?.id ?? null);
            setTokenLabel('');
            toast.success(__('SCIM token created. Copy it now — it will not be shown again.'));
            await loadAll();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setCreatingToken(false);
        }
    };

    const revokeToken = async (id) => {
        try {
            await api('DELETE', `${base}/scim/tokens/${id}`);
            if (id === freshTokenId) {
                setFreshToken(null);
                setFreshTokenId(null);
            }
            toast.success(__('SCIM token revoked.'));
            await loadAll();
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    const copyEndpoint = async () => {
        try {
            await navigator.clipboard.writeText(scimEndpoint);
            setCopiedEndpoint(true);
            setTimeout(() => setCopiedEndpoint(false), 2000);
        } catch {
            // Clipboard blocked
        }
    };

    const copyFreshToken = async () => {
        if (!freshToken) return;
        try {
            await navigator.clipboard.writeText(freshToken);
            setCopiedToken(true);
            setTimeout(() => setCopiedToken(false), 2000);
        } catch {
            // Clipboard blocked
        }
    };

    const addRule = async (e) => {
        e.preventDefault();
        if (!ruleItem) {
            toast.error(__('Choose a published course or path.'));
            return;
        }
        const [itemKind, itemId] = ruleItem.split(':');
        setCreatingRule(true);
        try {
            await api('POST', `${base}/onboarding-rules`, {
                team_id: ruleTeam === ALL_NEW_MEMBERS ? null : ruleTeam,
                item_kind: itemKind,
                item_id: itemId,
                due_days: ruleDueDays ? Number(ruleDueDays) : null,
            });
            toast.success(__('Onboarding rule added.'));
            await loadAll();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setCreatingRule(false);
        }
    };

    const deleteRule = async (id) => {
        try {
            await api('DELETE', `${base}/onboarding-rules/${id}`);
            toast.success(__('Onboarding rule removed.'));
            await loadAll();
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    const toggleAutoPiiBlur = async (checked) => {
        setSavingPrivacy(true);
        try {
            const res = await api('PUT', `${base}/privacy`, { auto_pii_blur: Boolean(checked) });
            setPrivacy(res?.data ?? privacy);
            toast.success(checked ? __('Automatic PII blur enabled.') : __('Automatic PII blur disabled.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSavingPrivacy(false);
        }
    };

    if (loading && !sso) {
        return <Loading rows={4} />;
    }
    if (error) {
        return <LoadError error={error} retry={loadAll} />;
    }

    const scimEndpoint = typeof window !== 'undefined' ? `${window.location.origin}/scim/v2` : '/scim/v2';

    return (
        <div className="grid min-w-0 gap-4" data-testid="identity-provisioning-section">
            {/* 1. SSO (Entra ID / Google Workspace) */}
            <Card className="grid min-w-0 gap-4 p-5 sm:p-6" data-testid="sso-config-card">
                <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                    <div className="flex min-w-0 items-center gap-2">
                        <ShieldCheck className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                        <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">{__('Enterprise SSO (Entra ID & Google Workspace)')}</h2>
                    </div>
                    <Badge variant={sso?.enabled ? 'success' : 'neutral'}>
                        {sso?.enabled ? __('Enabled') : __('Disabled')}
                    </Badge>
                </div>

                {!sso?.entitled ? (
                    <Alert variant="warning" className="min-w-0" data-testid="sso-upgrade-notice">
                        <Lock className="size-4 shrink-0 text-[var(--ds-yellow)]" aria-hidden />
                        <p className="min-w-0 flex-1 text-sm text-[var(--ds-text-primary)]">
                            {__('Microsoft Entra ID and Google Workspace SSO are included starting with the Pro plan.')}
                        </p>
                    </Alert>
                ) : (
                    <form onSubmit={saveSso} className="grid min-w-0 gap-4">
                        <label className="flex items-start gap-3 rounded-lg border border-[var(--ds-border)] p-3 text-sm">
                            <Switch checked={ssoEnabled} onCheckedChange={setSsoEnabled} className="mt-0.5" data-testid="sso-enabled-switch" />
                            <span>
                                <span className="font-medium text-[var(--ds-text-primary)]">{__('Enable SSO for this workspace')}</span>
                                <span className="block text-xs text-[var(--ds-text-muted)]">{__('Allow team members to sign in with their corporate Microsoft Entra ID or Google Workspace account.')}</span>
                            </span>
                        </label>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="grid min-w-0 gap-1.5">
                                <Label htmlFor="sso-provider">{__('Identity provider')}</Label>
                                <Select
                                    id="sso-provider"
                                    value={provider}
                                    onValueChange={setProvider}
                                    options={[
                                        { value: 'microsoft', label: 'Microsoft Entra ID' },
                                        { value: 'google', label: 'Google Workspace' },
                                    ]}
                                />
                            </div>
                            <div className="grid min-w-0 gap-1.5">
                                <Label htmlFor="sso-default-role">{__('Default role on first sign-in')}</Label>
                                <Select
                                    id="sso-default-role"
                                    value={defaultRole}
                                    onValueChange={setDefaultRole}
                                    options={[
                                        { value: 'learner', label: __('Learner') },
                                        { value: 'creator', label: __('Creator') },
                                    ]}
                                />
                            </div>
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="grid min-w-0 gap-1.5">
                                <Label htmlFor="sso-tenant">{provider === 'microsoft' ? __('Entra Tenant ID (UUID)') : __('Google Workspace domain')}</Label>
                                <Input
                                    id="sso-tenant"
                                    value={tenantId}
                                    onChange={(e) => setTenantId(e.target.value)}
                                    placeholder={provider === 'microsoft' ? '00000000-0000-0000-0000-000000000000' : 'entreprise.com'}
                                />
                            </div>
                            <div className="grid min-w-0 gap-1.5">
                                <Label htmlFor="sso-domains">{__('Allowed corporate domains')}</Label>
                                <Input
                                    id="sso-domains"
                                    value={domainsText}
                                    onChange={(e) => setDomainsText(e.target.value)}
                                    placeholder="entreprise.com, filiale.com"
                                />
                            </div>
                        </div>

                        <label className="flex items-start gap-3 rounded-lg border border-[var(--ds-border)] p-3 text-sm">
                            <Switch checked={enforceSso} onCheckedChange={setEnforceSso} disabled={!ssoEnabled} className="mt-0.5" />
                            <span>
                                <span className="font-medium text-[var(--ds-text-primary)]">{__('Require SSO sign-in')}</span>
                                <span className="block text-xs text-[var(--ds-text-muted)]">{__('Members with a matching domain sign in exclusively through your identity provider.')}</span>
                            </span>
                        </label>

                        <div>
                            <Button type="submit" busy={savingSso} data-testid="save-sso-btn">{__('Save SSO settings')}</Button>
                        </div>
                    </form>
                )}
            </Card>

            {/* 2. SCIM 2.0 Provisioning */}
            <Card className="grid min-w-0 gap-4 p-5 sm:p-6" data-testid="scim-tokens-card">
                <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                    <div className="flex min-w-0 items-center gap-2">
                        <KeyRound className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                        <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">{__('SCIM 2.0 directory sync')}</h2>
                    </div>
                    <div className="flex min-w-0 flex-wrap items-center gap-1.5">
                        <Badge variant="neutral" className="max-w-full truncate font-mono text-xs">{scimEndpoint}</Badge>
                        <Button type="button" size="xs" variant="outline" onClick={copyEndpoint} data-testid="copy-scim-endpoint-btn">
                            {copiedEndpoint ? <Check className="size-3.5" aria-hidden /> : <Copy className="size-3.5" aria-hidden />}
                            {copiedEndpoint ? __('Copied') : __('Copy')}
                        </Button>
                    </div>
                </div>
                <p className="text-sm text-[var(--ds-text-secondary)]">
                    {__('Automatically synchronize users and groups from Entra ID or Okta. Deactivated members are suspended reversibly without ever erasing compliance history.')}
                </p>

                {!scim?.entitled ? (
                    <Alert variant="warning" className="min-w-0" data-testid="scim-upgrade-notice">
                        <Lock className="size-4 shrink-0 text-[var(--ds-yellow)]" aria-hidden />
                        <p className="min-w-0 flex-1 text-sm text-[var(--ds-text-primary)]">
                            {__('SCIM 2.0 user and group provisioning is included in the Enterprise plan.')}
                        </p>
                    </Alert>
                ) : (
                    <>
                        {freshToken && (
                            <Alert variant="warning" className="min-w-0" data-testid="scim-fresh-token">
                                <KeyRound className="size-4 shrink-0 text-[var(--ds-yellow)]" aria-hidden />
                                <div className="grid min-w-0 flex-1 gap-2">
                                    <p className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Copy your SCIM bearer token now — it will never be displayed again.')}</p>
                                    <div className="flex min-w-0 flex-wrap items-center gap-2">
                                        <code className="min-w-0 flex-1 break-all rounded bg-[var(--ds-fill-ghost-hover)] px-2.5 py-1.5 font-mono text-xs text-[var(--ds-text-primary)]">{freshToken}</code>
                                        <Button type="button" size="xs" variant="outline" onClick={copyFreshToken}>
                                            {copiedToken ? <Check className="size-3.5" aria-hidden /> : <Copy className="size-3.5" aria-hidden />}
                                            {copiedToken ? __('Copied') : __('Copy')}
                                        </Button>
                                    </div>
                                </div>
                            </Alert>
                        )}

                        <form onSubmit={generateToken} className="flex min-w-0 flex-col gap-2 sm:flex-row sm:items-end">
                            <div className="grid min-w-0 flex-1 gap-1.5">
                                <Label htmlFor="scim-token-label">{__('New SCIM token label')}</Label>
                                <Input
                                    id="scim-token-label"
                                    value={tokenLabel}
                                    onChange={(e) => setTokenLabel(e.target.value)}
                                    placeholder={__('e.g. Entra ID Production')}
                                    maxLength={120}
                                />
                            </div>
                            <Button type="submit" busy={creatingToken} className="w-full sm:w-auto" data-testid="create-scim-token-btn">
                                <Plus className="size-4" aria-hidden />
                                {__('Generate token')}
                            </Button>
                        </form>

                        {(Array.isArray(scim?.tokens) ? scim.tokens : []).length > 0 && (
                            <ul className="grid min-w-0 gap-2" data-testid="scim-token-list">
                                {(Array.isArray(scim?.tokens) ? scim.tokens : []).map((t) => (
                                    <li key={t.id} className="flex min-w-0 flex-wrap items-center justify-between gap-2 rounded-lg border border-[var(--ds-border)] px-3.5 py-2.5 text-sm">
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate font-medium text-[var(--ds-text-primary)]">{t.label}</p>
                                            <p className="font-mono text-xs text-[var(--ds-text-muted)]">
                                                {`${t.prefix} · ${__('Created :date', { date: dateTimeOf(t.created_at) })}`}
                                                {t.last_used_at ? ` · ${__('Last used :date', { date: dateTimeOf(t.last_used_at) })}` : ''}
                                            </p>
                                        </div>
                                        {t.revoked ? (
                                            <Badge variant="destructive">{__('Revoked')}</Badge>
                                        ) : (
                                            <Button type="button" size="xs" variant="outline" onClick={() => revokeToken(t.id)} data-testid={`revoke-scim-${t.id}`}>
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

            {/* 3. Automatic Onboarding Rules (Brief C3) */}
            <Card className="grid min-w-0 gap-4 p-5 sm:p-6" data-testid="onboarding-rules-card">
                <div className="flex min-w-0 items-center gap-2">
                    <UserPlus className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                    <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">{__('Automatic onboarding rules')}</h2>
                </div>
                <p className="text-sm text-[var(--ds-text-secondary)]">
                    {__('Automatically assign published courses or learning paths whenever a member joins the company or a SCIM group.')}
                </p>

                <form onSubmit={addRule} className="grid min-w-0 gap-3 sm:grid-cols-3">
                    <div className="grid min-w-0 gap-1.5">
                        <Label htmlFor="onboarding-team">{__('Target group / team')}</Label>
                        <Select
                            id="onboarding-team"
                            value={ruleTeam}
                            onValueChange={setRuleTeam}
                            options={[
                                { value: ALL_NEW_MEMBERS, label: __('All new members') },
                                ...(choices.teams || []).map((t) => ({ value: t.id, label: t.name })),
                            ]}
                        />
                    </div>
                    <div className="grid min-w-0 gap-1.5">
                        <Label htmlFor="onboarding-item">{__('Published course or path')}</Label>
                        <Select
                            id="onboarding-item"
                            value={ruleItem}
                            onValueChange={setRuleItem}
                            placeholder={__('Choose a course or path')}
                            options={(choices.items || []).map((it) => ({
                                value: `${it.kind}:${it.id}`,
                                label: `${it.kind === 'path' ? __('Path') : __('Course')} · ${it.title}`,
                            }))}
                        />
                    </div>
                    <div className="grid min-w-0 gap-1.5">
                        <Label htmlFor="onboarding-due">{__('Due in (days)')}</Label>
                        <NumberInput
                            id="onboarding-due"
                            min={1}
                            max={365}
                            value={ruleDueDays}
                            onChange={(e) => setRuleDueDays(e?.target ? e.target.value : String(e ?? ''))}
                        />
                    </div>
                    <div className="sm:col-span-3">
                        <Button type="submit" size="sm" busy={creatingRule} disabled={(choices?.items ?? []).length === 0} data-testid="add-onboarding-rule-btn">
                            <Plus className="size-3.5" aria-hidden />
                            {__('Add onboarding rule')}
                        </Button>
                    </div>
                </form>

                {rules.length === 0 ? (
                    <p className="text-sm text-[var(--ds-text-muted)]">{__('No onboarding rule configured yet.')}</p>
                ) : (
                    <ul className="grid min-w-0 gap-2" data-testid="onboarding-rules-list">
                        {rules.map((r) => (
                            <li key={r.id} className="flex min-w-0 flex-wrap items-center justify-between gap-2 rounded-lg border border-[var(--ds-border)] px-3.5 py-2.5 text-sm">
                                <div className="min-w-0 flex-1">
                                    <p className="truncate font-medium text-[var(--ds-text-primary)]">{r.item_title || r.item_id}</p>
                                    <p className="text-xs text-[var(--ds-text-muted)]">
                                        {r.team_name ? __('Team: :team', { team: r.team_name }) : __('All new members')}
                                        {r.due_days ? ` · ${__('Due in :n days', { n: r.due_days })}` : ''}
                                    </p>
                                </div>
                                <Button type="button" size="xs" variant="ghost" onClick={() => deleteRule(r.id)} data-testid={`delete-rule-${r.id}`}>
                                    <Trash2 className="size-3.5" aria-hidden />
                                    {__('Remove')}
                                </Button>
                            </li>
                        ))}
                    </ul>
                )}
            </Card>
            {/* 4. Automatic PII Blur (Opt-in, Enterprise) */}
            <Card className="grid min-w-0 gap-4 p-5 sm:p-6" data-testid="pii-blur-card">
                <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                    <div className="flex min-w-0 items-center gap-2">
                        <EyeOff className="size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                        <h2 className="text-base font-semibold text-[var(--ds-text-primary)]">{__('Automatic PII blur (opt-in)')}</h2>
                    </div>
                    <Badge variant={privacy?.auto_pii_blur ? 'success' : 'neutral'} data-testid="pii-blur-status-badge">
                        {privacy?.auto_pii_blur ? __('Enabled') : __('Disabled')}
                    </Badge>
                </div>
                <p className="text-sm text-[var(--ds-text-secondary)]">
                    {__('Detect and blur sensitive fields, email addresses, IBANs, payment cards (Luhn-checked), phone numbers and tokens locally on the desktop agent and cloud browser before upload.')}
                </p>

                {!privacy?.entitled ? (
                    <Alert variant="warning" className="min-w-0" data-testid="pii-blur-upgrade-notice">
                        <Lock className="size-4 shrink-0 text-[var(--ds-yellow)]" aria-hidden />
                        <p className="min-w-0 flex-1 text-sm text-[var(--ds-text-primary)]">
                            {__('Automatic local PII blurring before upload is included in the Enterprise plan.')}
                        </p>
                    </Alert>
                ) : (
                    <label className="flex items-start gap-3 rounded-lg border border-[var(--ds-border)] p-3 text-sm">
                        <Switch
                            checked={Boolean(privacy?.auto_pii_blur)}
                            disabled={savingPrivacy}
                            onCheckedChange={toggleAutoPiiBlur}
                            className="mt-0.5"
                            data-testid="pii-blur-switch"
                        />
                        <span>
                            <span className="font-medium text-[var(--ds-text-primary)]">{__('Blur personal data automatically before upload')}</span>
                            <span className="block text-xs text-[var(--ds-text-muted)]">{__('Off by default. When enabled, PII is masked locally on both Windows captures and Cloud Capture Web before any media or guide is stored.')}</span>
                        </span>
                    </label>
                )}
            </Card>
            {/* 5. DemoBox External MCP Server (Lot 15, PR 15.1) */}
            <McpServerCard base={base} />
        </div>
    );
}
