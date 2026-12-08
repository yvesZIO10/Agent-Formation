import { useEffect, useState } from 'react';
import {
    AlertTriangle,
    CheckCircle2,
    Compass,
    Copy,
    FilePlus2,
    Globe,
    HelpCircle,
    KeyRound,
    Lock,
    Monitor,
    Plus,
    ShieldCheck,
    Sparkles,
    Trash2,
    X,
} from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { LoadError, Loading } from '../common';
import { api, dateTimeOf, humanError, useResource } from '../lib';
import { Button } from '../ui/button';
import { Input, Label } from '../ui/input';
import { Alert, Badge, Card } from '../ui/misc';

/**
 * Lot 16, PR 16.2: Enterprise domain allowlist + Chrome/Edge extension installation & scoped keys.
 */
function CopilotExtensionSetup({ base, entitledWeb }) {
    const domainsRes = useResource(
        () => api('GET', `${base}/copilot/domains`),
        `copilot-domains-${base}`,
    );
    const tokensRes = useResource(
        () => api('GET', '/api/copilot/tokens?scope=workspace'),
        `copilot-tokens-${base}`,
    );

    const [draftDomains, setDraftDomains] = useState([]);
    const [domainsDirty, setDomainsDirty] = useState(false);
    const [domainInput, setDomainInput] = useState('');
    const [savingDomains, setSavingDomains] = useState(false);

    const [tokenLabel, setTokenLabel] = useState('');
    const [creatingToken, setCreatingToken] = useState(false);
    const [newSecret, setNewSecret] = useState(null);
    const [revokingId, setRevokingId] = useState(null);

    const remoteDomains = domainsRes.data?.data?.allowed_domains;
    useEffect(() => {
        if (Array.isArray(remoteDomains) && !domainsDirty) {
            setDraftDomains(remoteDomains);
        }
    }, [remoteDomains, domainsDirty]);

    const canManageDomains = Boolean(domainsRes.data?.data?.can_manage);
    const tokens = Array.isArray(tokensRes.data?.data?.tokens) ? tokensRes.data.data.tokens : [];
    const originUrl = typeof window !== 'undefined' ? window.location.origin : '';

    const addDomain = (e) => {
        if (e) e.preventDefault();
        const cleaned = domainInput.trim().toLowerCase();
        if (!cleaned) return;
        if (draftDomains.includes(cleaned)) {
            setDomainInput('');
            return;
        }
        setDraftDomains((prev) => [...prev, cleaned]);
        setDomainsDirty(true);
        setDomainInput('');
    };

    const removeDomain = (target) => {
        setDraftDomains((prev) => prev.filter((d) => d !== target));
        setDomainsDirty(true);
    };

    const saveDomains = async () => {
        setSavingDomains(true);
        try {
            const res = await api('PUT', `${base}/copilot/domains`, { allowed_domains: draftDomains });
            const saved = Array.isArray(res?.data?.allowed_domains) ? res.data.allowed_domains : [];
            setDraftDomains(saved);
            setDomainsDirty(false);
            await domainsRes.reload();
            toast.success(__('Allowed domains saved.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSavingDomains(false);
        }
    };

    const createToken = async (e) => {
        e.preventDefault();
        setCreatingToken(true);
        try {
            const res = await api('POST', '/api/copilot/tokens', {
                label: tokenLabel.trim() || __('Browser extension'),
            });
            setNewSecret(res?.data?.secret || null);
            setTokenLabel('');
            await tokensRes.reload();
            toast.success(__('Copilot extension key created.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setCreatingToken(false);
        }
    };

    const revokeToken = async (tid) => {
        setRevokingId(tid);
        try {
            await api('DELETE', `/api/copilot/tokens/${tid}`);
            await tokensRes.reload();
            toast.success(__('Copilot extension key revoked.'));
        } catch (err) {
            toast.error(humanError(err));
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
        <div className="grid min-w-0 gap-5 lg:grid-cols-2">
            {/* Enterprise Domain Allowlist Card */}
            <Card className="grid min-w-0 content-start gap-4 p-5 sm:p-6" data-testid="copilot-domains-card">
                <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                    <div className="flex min-w-0 items-center gap-2">
                        <Globe className="size-4 shrink-0 text-primary" aria-hidden />
                        <h2 className="text-base font-semibold text-label-1">{__('Allowed business domains')}</h2>
                    </div>
                    <Badge variant={draftDomains.length > 0 ? 'success' : 'warning'}>
                        {draftDomains.length === 0
                            ? __('No domain')
                            : draftDomains.length === 1
                                ? __('1 domain')
                                : __(':n domains', { n: draftDomains.length })}
                    </Badge>
                </div>
                <p className="text-sm text-label-2">
                    {__('List only the web addresses of your business tools (for example crm.company.com or *.salesforce.com). The extension stays completely inactive on all other sites, with zero screenshots.')}
                </p>

                <form onSubmit={addDomain} className="flex min-w-0 flex-col gap-2 sm:flex-row">
                    <div className="min-w-0 flex-1">
                        <Label htmlFor="copilot-domain-input" className="sr-only">
                            {__('Business domain')}
                        </Label>
                        <Input
                            id="copilot-domain-input"
                            value={domainInput}
                            onChange={(e) => setDomainInput(e.target.value)}
                            placeholder={__('e.g. crm.company.com or *.salesforce.com')}
                            disabled={!entitledWeb || !canManageDomains || savingDomains}
                            data-testid="copilot-domain-input"
                        />
                    </div>
                    <Button
                        type="submit"
                        variant="outline"
                        disabled={!entitledWeb || !canManageDomains || !domainInput.trim() || savingDomains}
                        data-testid="copilot-domain-add"
                    >
                        <Plus className="size-4" aria-hidden />
                        {__('Add')}
                    </Button>
                </form>

                {draftDomains.length === 0 ? (
                    <div
                        className="flex items-start gap-3 rounded-lg border border-dashed border-stroke bg-fill-1/40 px-4 py-3 text-sm text-label-2"
                        data-testid="copilot-domains-empty"
                    >
                        <ShieldCheck className="mt-0.5 size-4 shrink-0 text-label-3" aria-hidden />
                        <span>
                            {__('No domain authorized yet. Add at least one business tool domain so the browser extension can guide your teams.')}
                        </span>
                    </div>
                ) : (
                    <div className="flex min-w-0 flex-wrap gap-2" data-testid="copilot-domains-list">
                        {draftDomains.map((domain) => (
                            <span
                                key={domain}
                                className="inline-flex max-w-full items-center gap-1.5 rounded-full border border-stroke bg-fill-1 px-3 py-1 font-mono text-xs text-label-1"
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
                        <span className="text-xs text-label-3">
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
            </Card>

            {/* Chrome / Edge Extension & Personal Scoped Keys Card */}
            <Card className="grid min-w-0 content-start gap-4 p-5 sm:p-6" data-testid="copilot-extension-card">
                <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                    <div className="flex min-w-0 items-center gap-2">
                        <KeyRound className="size-4 shrink-0 text-primary" aria-hidden />
                        <h2 className="text-base font-semibold text-label-1">{__('Chrome & Edge extension')}</h2>
                    </div>
                    <Badge variant="outline">{__('No screenshot')}</Badge>
                </div>

                <ol className="grid min-w-0 list-decimal gap-1.5 pl-5 text-sm text-label-2">
                    <li>{__('Open chrome://extensions (or edge://extensions), enable Developer mode, and load the copilot-extension folder.')}</li>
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

                <form onSubmit={createToken} className="flex min-w-0 flex-col gap-2 sm:flex-row">
                    <div className="min-w-0 flex-1">
                        <Label htmlFor="copilot-token-label" className="sr-only">
                            {__('Extension key name')}
                        </Label>
                        <Input
                            id="copilot-token-label"
                            value={tokenLabel}
                            onChange={(e) => setTokenLabel(e.target.value)}
                            placeholder={__('Key name (e.g. Office Chrome)')}
                            maxLength={120}
                            disabled={!entitledWeb || creatingToken}
                            data-testid="copilot-token-label"
                        />
                    </div>
                    <Button
                        type="submit"
                        variant="default"
                        busy={creatingToken}
                        disabled={!entitledWeb || creatingToken}
                        data-testid="copilot-token-create"
                    >
                        <KeyRound className="size-4" aria-hidden />
                        {__('Generate key')}
                    </Button>
                </form>

                {newSecret && (
                    <Alert variant="success" className="min-w-0" data-testid="copilot-token-secret-alert">
                        <div className="grid min-w-0 flex-1 gap-2">
                            <p className="text-sm font-medium text-label-1">
                                {__('Copy this key now — it will never be shown again.')}
                            </p>
                            <div className="flex min-w-0 flex-wrap items-center gap-2">
                                <code className="min-w-0 flex-1 break-all rounded bg-fill-1 px-2 py-1 font-mono text-xs text-label-1">
                                    {newSecret}
                                </code>
                                <Button
                                    type="button"
                                    size="xs"
                                    variant="outline"
                                    onClick={() => copyText(newSecret, __('Copilot key copied.'))}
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
                    <p className="text-xs text-label-3" data-testid="copilot-tokens-empty">
                        {__('No extension key generated yet.')}
                    </p>
                ) : (
                    <ul className="grid min-w-0 gap-2" data-testid="copilot-tokens-list">
                        {tokens.map((tok) => (
                            <li
                                key={tok.id}
                                className="flex min-w-0 flex-col gap-2 rounded-lg border border-stroke px-3 py-2.5 text-sm sm:flex-row sm:items-center sm:justify-between"
                            >
                                <div className="min-w-0 flex-1">
                                    <div className="flex min-w-0 flex-wrap items-center gap-1.5">
                                        <span className="font-medium text-label-1 break-words">{tok.label}</span>
                                        <Badge variant={tok.active ? 'success' : 'outline'}>
                                            {tok.active ? __('Active') : __('Revoked')}
                                        </Badge>
                                    </div>
                                    <div className="mt-0.5 flex min-w-0 flex-wrap items-center gap-x-2 gap-y-0.5 font-mono text-xs text-label-3">
                                        <span>{tok.token_prefix}</span>
                                        {tok.user_name && (
                                            <>
                                                <span aria-hidden>·</span>
                                                <span className="font-sans">{tok.user_name}</span>
                                            </>
                                        )}
                                        <span aria-hidden>·</span>
                                        <span className="font-sans whitespace-nowrap">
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
            </Card>
        </div>
    );
}

/**
 * Lot 16, PR 16.1 & 16.2 (C6): In-The-Flow Copilot analytics, friction points, unanswered queries,
 * enterprise domain allowlist, and Chrome/Edge extension setup (`/app/copilot`).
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
            toast.error(humanError(err));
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
            toast.error(humanError(err));
        } finally {
            setBusyGapId(null);
        }
    };

    return (
        <div className="grid min-w-0 gap-5" data-testid="copilot-insights-panel">
            {!data.entitled_web && (
                <Alert variant="warning" className="min-w-0" data-testid="copilot-upgrade-notice">
                    <Lock className="size-4 shrink-0 text-warning" aria-hidden />
                    <p className="min-w-0 flex-1 text-sm text-label-1">
                        {__('The In-The-Flow Web Copilot is included in the Pro plan, and the hybrid Web + Windows Desktop Copilot is included in the Enterprise plan.')}
                    </p>
                </Alert>
            )}

            {/* KPI Summary Row */}
            <div className="grid min-w-0 grid-cols-2 gap-3 lg:grid-cols-4" data-testid="copilot-kpi-grid">
                <Card className="grid min-w-0 gap-1 p-4">
                    <span className="text-xs font-medium text-label-3">{__('Guided helps')}</span>
                    <span className="text-2xl font-semibold tabular-nums text-label-1">{kpis.total_hits ?? 0}</span>
                </Card>
                <Card className="grid min-w-0 gap-1 p-4">
                    <span className="text-xs font-medium text-label-3">{__('Coverage rate')}</span>
                    <span className="text-2xl font-semibold tabular-nums text-label-1">
                        {kpis.coverage_rate === null || kpis.coverage_rate === undefined ? '—' : `${kpis.coverage_rate} %`}
                    </span>
                </Card>
                <Card className="grid min-w-0 gap-1 p-4">
                    <span className="text-xs font-medium text-label-3">{__('Friction points')}</span>
                    <span className="text-2xl font-semibold tabular-nums text-label-1">{kpis.total_frictions ?? 0}</span>
                </Card>
                <Card className="grid min-w-0 gap-1 p-4">
                    <span className="text-xs font-medium text-label-3">{__('Unanswered questions')}</span>
                    <span className="text-2xl font-semibold tabular-nums text-label-1">{kpis.open_gaps_count ?? 0}</span>
                </Card>
            </div>

            {/* Enterprise Domain Allowlist & Chrome/Edge Extension Setup */}
            <CopilotExtensionSetup base={base} entitledWeb={Boolean(data.entitled_web)} />

            {/* C6 Per-Step Friction Points */}
            <Card className="grid min-w-0 gap-4 p-5 sm:p-6" data-testid="copilot-friction-card">
                <div className="flex min-w-0 flex-wrap items-center justify-between gap-2">
                    <div className="flex min-w-0 items-center gap-2">
                        <AlertTriangle className="size-4 shrink-0 text-warning" aria-hidden />
                        <h2 className="text-base font-semibold text-label-1">{__('Steps with highest friction')}</h2>
                    </div>
                    <div className="flex flex-wrap items-center gap-1.5">
                        <Badge variant={data.entitled_web ? 'success' : 'outline'}>{__('Web Copilot')}</Badge>
                        <Badge variant={data.entitled_desktop ? 'success' : 'outline'}>{__('Windows Desktop')}</Badge>
                    </div>
                </div>
                <p className="text-sm text-label-2">
                    {__('Identify the exact software steps where learners repeatedly ask for help or get stuck, so you can clarify or re-record only what matters.')}
                </p>

                {frictionSteps.length === 0 ? (
                    <div
                        className="flex items-start gap-3 rounded-lg border border-dashed border-stroke bg-fill-1/40 px-4 py-3.5 text-sm text-label-2"
                        data-testid="copilot-friction-empty"
                    >
                        <Compass className="mt-0.5 size-4 shrink-0 text-label-3" aria-hidden />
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
                                    className="flex min-w-0 flex-col gap-2 rounded-lg border border-stroke px-3.5 py-2.5 text-sm sm:flex-row sm:items-center sm:justify-between"
                                >
                                    <div className="min-w-0 flex-1">
                                        <div className="flex min-w-0 flex-wrap items-center gap-1.5">
                                            <Badge variant="outline">{__('Step :n', { n: step.step_index })}</Badge>
                                            <p className="font-medium text-label-1 break-words">{step.step_label}</p>
                                            <Badge variant="default">
                                                {step.channel === 'desktop' ? __('Windows') : __('Web')}
                                            </Badge>
                                        </div>
                                        {step.context && (
                                            <p className="mt-0.5 break-all font-mono text-xs text-label-3">{step.context}</p>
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
                        <HelpCircle className="size-4 shrink-0 text-primary" aria-hidden />
                        <h2 className="text-base font-semibold text-label-1">{__('Unanswered Copilot questions')}</h2>
                    </div>
                    <Badge variant="outline">{unansweredGaps.length}</Badge>
                </div>
                <p className="text-sm text-label-2">
                    {__('Screens and questions where no verified procedure matched yet. Turn recurring needs into a draft tutorial request in one click.')}
                </p>

                {unansweredGaps.length === 0 ? (
                    <div
                        className="flex items-start gap-3 rounded-lg border border-dashed border-stroke bg-fill-1/40 px-4 py-3.5 text-sm text-label-2"
                        data-testid="copilot-gaps-empty"
                    >
                        <CheckCircle2 className="mt-0.5 size-4 shrink-0 text-success" aria-hidden />
                        <span>
                            {__('No unanswered Copilot questions right now. Every recurring gap detected in the field will appear here for your creators.')}
                        </span>
                    </div>
                ) : (
                    <ul className="grid min-w-0 gap-2" data-testid="copilot-gaps-list">
                        {unansweredGaps.map((gap) => (
                            <li
                                key={gap.id}
                                className="flex min-w-0 flex-col gap-2.5 rounded-lg border border-stroke px-3.5 py-3 text-sm sm:flex-row sm:items-center sm:justify-between"
                            >
                                <div className="min-w-0 flex-1">
                                    <div className="flex min-w-0 flex-wrap items-center gap-1.5">
                                        <p className="font-medium text-label-1">{gap.query_text}</p>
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
                                    <div className="mt-1 flex min-w-0 flex-wrap items-center gap-x-2 gap-y-0.5 font-mono text-xs text-label-3">
                                        {gap.context && <span className="break-all">{gap.context}</span>}
                                        {gap.context && <span aria-hidden>·</span>}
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
