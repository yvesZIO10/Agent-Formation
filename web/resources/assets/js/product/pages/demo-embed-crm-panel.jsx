import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import {
    Check, ChevronDown, ChevronRight, Code2, Copy, ExternalLink, Flame, Link2, Plug, Plus, Radio, RefreshCw, Save, SlidersHorizontal, Trash2, Zap,
} from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { api, cn, humanError } from '../lib';
import { Button } from '../ui/button';
import { DateTimePicker } from '../ui/date-picker';
import { Input, Label, NumberInput } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { timezoneOptions } from '../ui/schedule-options';
import { Select } from '../ui/select';

const SCHEDULE_OPTIONS = () => [
    { value: 'evergreen', label: __('Evergreen (on demand)') },
    { value: 'fixed', label: __('Fixed date and time') },
    { value: 'both', label: __('Fixed date + on demand') },
];

const FALLBACK_TOOLKITS = [
    { value: 'hubspot', label: 'HubSpot' },
    { value: 'salesforce', label: 'Salesforce' },
    { value: 'pipedrive', label: 'Pipedrive' },
    { value: 'slack', label: 'Slack' },
    { value: 'microsoft_teams', label: 'Microsoft Teams' },
    { value: 'googlesheets', label: 'Google Sheets' },
    { value: 'googlecalendar', label: 'Google Calendar' },
    { value: 'calendly', label: 'Calendly' },
    { value: 'notion', label: 'Notion' },
];

const CRM_RECIPES = () => [
    {
        id: 'slack-hot',
        label: __('Slack alert (hot leads)'),
        action: {
            trigger: 'funnel_end',
            only_hot: true,
            toolkit: 'slack',
            tool: '',
            params: {
                text: 'Lead chaud ({qualification_score}/100) : {first_name} ({company}, {email}) — {summary}',
            },
        },
    },
    {
        id: 'hubspot',
        label: __('HubSpot contact'),
        action: {
            trigger: 'funnel_end',
            only_hot: false,
            toolkit: 'hubspot',
            tool: '',
            params: {
                email: '{email}',
                first_name: '{first_name}',
                last_name: '{last_name}',
                company: '{company}',
                score: '{qualification_score}',
                summary: '{summary}',
            },
        },
    },
    {
        id: 'sheets',
        label: __('Google Sheets row'),
        action: {
            trigger: 'funnel_end',
            only_hot: false,
            toolkit: 'googlesheets',
            tool: '',
            params: {
                email: '{email}',
                first_name: '{first_name}',
                company: '{company}',
                score: '{qualification_score}',
                tier: '{qualification_tier}',
                summary: '{summary}',
            },
        },
    },
    {
        id: 'teams-hot',
        label: __('Teams alert (hot leads)'),
        action: {
            trigger: 'funnel_end',
            only_hot: true,
            toolkit: 'microsoft_teams',
            tool: '',
            params: {
                message: 'Lead chaud ({qualification_score}/100) : {first_name} ({company}, {email}) — {summary}',
            },
        },
    },
];

const LIVE_TOOL_CHIPS = () => [
    { id: 'googlecalendar', toolkit: 'googlecalendar', label: __('Google Calendar (book meeting)') },
    { id: 'calendly', toolkit: 'calendly', label: __('Calendly (booking)') },
    { id: 'slack', toolkit: 'slack', label: __('Slack (live alert)') },
    { id: 'hubspot', toolkit: 'hubspot', label: __('HubSpot (lookup contact)') },
];

/**
 * Step 4: Guided Website Embed + CRM / Alerts & Live Tools panel.
 * Zero internal infrastructure jargon (no "Composio" / "MCP" mentions for end users).
 */
export function DemoEmbedCrmPanel({
    workspace,
    webinar,
    meta,
    savedMeta,
    setMeta,
    savingMeta,
    onSaveEmbed,
    mcpPolicy,
    savedMcpPolicy,
    setMcpPolicy,
    savingMcp,
    setSavingMcp,
    reload,
}) {
    const [showBindSnippet, setShowBindSnippet] = useState(meta.embed_config?.floating === false);
    const [showSchedule, setShowSchedule] = useState(meta.schedule_mode !== 'evergreen' || Boolean(meta.max_seats));
    const [expandedParams, setExpandedParams] = useState({});
    const [toolsByToolkit, setToolsByToolkit] = useState({});
    const [loadingToolkit, setLoadingToolkit] = useState({});
    const [toolErrors, setToolErrors] = useState({});

    const agentName = webinar?.agent_name || 'Aria';
    const isActive = webinar && (webinar.status === 'live' || webinar.status === 'scheduled');
    const hotThreshold = Number(meta.hot_score_threshold ?? webinar?.hot_score_threshold ?? 70);
    const isFloating = meta.embed_config?.floating !== false;

    const embedScriptTag = `<script src="${webinar.embed_script_url || `${window.location.origin}/embed/demo.js`}" data-demo="${webinar.slug}" data-label="${(meta.embed_config?.button_label || 'Demander une démo').replace(/"/g, '&quot;')}"${!isFloating ? ' data-floating="false"' : ''}${meta.embed_config?.position === 'bottom-left' ? ' data-position="bottom-left"' : ''} async></script>`;
    const triggerButtonSnippet = `<button data-demo-trigger="${webinar.slug}">${meta?.embed_config?.button_label || 'Demander une démo'}</button>`;

    const embedDirty = Boolean(savedMeta && (
        JSON.stringify(meta.embed_config || {}) !== JSON.stringify(savedMeta.embed_config || {})
        || meta.schedule_mode !== savedMeta.schedule_mode
        || meta.starts_at !== savedMeta.starts_at
        || meta.max_seats !== savedMeta.max_seats
        || meta.timezone !== savedMeta.timezone
    ));

    const mcpDirty = Boolean(
        JSON.stringify(mcpPolicy || { funnel_actions: [], live_tools: [] })
        !== JSON.stringify(savedMcpPolicy || { funnel_actions: [], live_tools: [] }),
    );

    const copyText = (text, msg = __('Copied to clipboard.')) => {
        navigator.clipboard?.writeText(text)
            .then(() => toast.success(msg))
            .catch(() => {});
    };

    // Build toolkit select options from connected workspace apps + common business tools
    const activeConnected = (webinar.connected_toolkits || []).filter((ct) => ct?.toolkit && ct.status === 'active');
    const optionMap = new Map();
    (webinar.connected_toolkits || []).forEach((ct) => {
        if (ct?.toolkit) {
            const suffix = ct.status === 'active' ? ` (${__('connected')})` : '';
            optionMap.set(ct.toolkit, { value: ct.toolkit, label: `${ct.name || ct.toolkit}${suffix}` });
        }
    });
    FALLBACK_TOOLKITS.forEach((opt) => {
        if (!optionMap.has(opt.value)) {
            optionMap.set(opt.value, opt);
        }
    });
    [...(mcpPolicy.funnel_actions || []), ...(mcpPolicy.live_tools || [])].forEach((entry) => {
        if (entry?.toolkit && !optionMap.has(entry.toolkit)) {
            optionMap.set(entry.toolkit, { value: entry.toolkit, label: entry.toolkit });
        }
    });
    const toolkitOptions = Array.from(optionMap.values());
    const defaultFunnelToolkit = activeConnected[0]?.toolkit || 'hubspot';
    const defaultLiveToolkit = activeConnected[0]?.toolkit || 'googlecalendar';

    const loadTools = async (tk, force = false) => {
        if (!tk || loadingToolkit[tk]) return;
        if (!force && Array.isArray(toolsByToolkit[tk]) && toolsByToolkit[tk].length > 0) return;
        setLoadingToolkit((cur) => ({ ...cur, [tk]: true }));
        setToolErrors((cur) => ({ ...cur, [tk]: '' }));
        try {
            const res = await api('GET', `/api/workspaces/${workspace.id}/integrations/composio/tools?toolkit=${encodeURIComponent(tk)}`);
            setToolsByToolkit((cur) => ({ ...cur, [tk]: Array.isArray(res?.data) ? res.data : [] }));
        } catch (err) {
            setToolErrors((cur) => ({ ...cur, [tk]: humanError(err) }));
        } finally {
            setLoadingToolkit((cur) => ({ ...cur, [tk]: false }));
        }
    };

    const referencedToolkits = Array.from(new Set([
        ...(mcpPolicy.funnel_actions || []).map((a) => a.toolkit).filter(Boolean),
        ...(mcpPolicy.live_tools || []).map((l) => l.toolkit).filter(Boolean),
    ])).join(',');

    useEffect(() => {
        if (!referencedToolkits) return;
        referencedToolkits.split(',').forEach((tk) => loadTools(tk));
    }, [referencedToolkits, workspace.id]);

    const defaultValueForParam = (paramName) => {
        const lower = String(paramName || '').toLowerCase();
        if (lower.includes('email')) return '{email}';
        if (lower.includes('first') || lower === 'prenom') return '{first_name}';
        if (lower.includes('last') || lower === 'nom') return '{last_name}';
        if (lower.includes('company') || lower.includes('org')) return '{company}';
        if (lower.includes('score')) return '{qualification_score}';
        if (lower.includes('summary') || lower.includes('note') || lower.includes('text') || lower.includes('message')) return '{summary}';
        if (lower.includes('url') || lower.includes('link')) return '{public_url}';
        return '';
    };

    const buildToolOptions = (tk, currentTool) => {
        const discovered = toolsByToolkit[tk] || [];
        const opts = [
            { value: '__none__', label: loadingToolkit[tk] ? __('Loading actions…') : __('Choose an action…') },
            ...discovered.map((t) => ({ value: t.name, label: t.label || t.name })),
        ];
        if (currentTool && !discovered.some((t) => t.name === currentTool)) {
            opts.push({ value: currentTool, label: currentTool });
        }
        return opts;
    };

    const updateFunnelAction = (actionIdx, patch) => {
        setMcpPolicy((p) => ({
            ...p,
            funnel_actions: (p.funnel_actions || []).map((x, idx) => (idx === actionIdx ? { ...x, ...patch } : x)),
        }));
    };

    const updateFunnelParam = (actionIdx, oldKey, newKey, newVal) => {
        setMcpPolicy((p) => ({
            ...p,
            funnel_actions: (p.funnel_actions || []).map((x, idx) => {
                if (idx !== actionIdx) return x;
                const nextParams = { ...(x.params || {}) };
                if (oldKey !== newKey) {
                    delete nextParams[oldKey];
                }
                if (newKey !== null) {
                    nextParams[newKey] = newVal;
                }
                return { ...x, params: nextParams };
            }),
        }));
    };

    const addRecipe = (recipe) => {
        loadTools(recipe.action.toolkit);
        setMcpPolicy((p) => ({
            ...p,
            funnel_actions: [
                ...(p.funnel_actions || []),
                {
                    ...recipe.action,
                    params: { ...recipe.action.params },
                },
            ],
        }));
    };

    const addLiveTool = (toolkit) => {
        loadTools(toolkit);
        setMcpPolicy((p) => ({
            ...p,
            live_tools: [...(p.live_tools || []), { toolkit, tool: '' }],
        }));
    };

    const saveIntegrations = async () => {
        setSavingMcp(true);
        try {
            await api('PATCH', `/api/workspaces/${workspace.id}/webinars/${webinar.id}`, { mcp_policy: mcpPolicy });
            await reload();
            toast.success(__('Integrations saved.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSavingMcp(false);
        }
    };

    return (
        <div className="grid gap-5" data-testid="demo-step-embed">
            {/* STEP 1 OF 2: PUBLISH ON WEBSITE OR SHARE DIRECT LINK */}
            <Card className="grid gap-5 p-5 sm:p-6">
                <div>
                    <div className="flex items-center gap-2">
                        <span className="grid size-6 shrink-0 place-items-center rounded-full bg-primary/12 text-xs font-semibold text-primary">1</span>
                        <h2 className="flex items-center gap-2 text-base font-semibold text-label-1">
                            <Code2 className="size-4 text-primary" />{__('Publish the demo on your website')}
                        </h2>
                    </div>
                    <p className="mt-1 text-xs leading-relaxed text-muted-foreground">
                        {__('Share the direct link right away or add a live demo button to your website with one line of code.')}
                    </p>
                </div>

                {/* Direct shareable link — fastest way to start */}
                <div className="grid gap-2 rounded-xl border border-hairline bg-fill-1/40 p-3.5">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <Label className="flex items-center gap-1.5 text-xs font-medium text-label-1">
                            <Link2 className="size-3.5 text-primary" />{__('Direct demo link')}
                        </Label>
                        {!isActive && (
                            <span className="text-[11px] text-label-3">{__('Activate your agent above so prospects can open this page.')}</span>
                        )}
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Input value={webinar.public_url} readOnly className="min-w-0 flex-1 bg-surface font-mono text-xs" />
                        <Button type="button" variant="outline" size="sm" onClick={() => copyText(webinar.public_url, __('Demo link copied.'))}>
                            <Copy className="size-3.5" />{__('Copy')}
                        </Button>
                        {isActive && (
                            <Button type="button" variant="outline" size="sm" asChild>
                                <a href={webinar.public_path} target="_blank" rel="noopener noreferrer">
                                    <ExternalLink className="size-3.5" />{__('Open')}
                                </a>
                            </Button>
                        )}
                    </div>
                </div>

                {/* Website embed mode picker */}
                <div className="grid gap-3">
                    <Label className="text-xs font-medium text-label-2">{__('Install on your website')}</Label>
                    <div className="grid gap-2.5 sm:grid-cols-2" role="radiogroup" aria-label={__('Floating launcher')}>
                        {[
                            {
                                floating: true,
                                title: __('Floating button'),
                                desc: __('Adds a floating demo launcher on your pages automatically.'),
                            },
                            {
                                floating: false,
                                title: __('Existing buttons only'),
                                desc: __('Bind your own “Request a demo” buttons without adding a floating widget.'),
                            },
                        ].map((opt) => {
                            const active = isFloating === opt.floating;
                            return (
                                <button
                                    key={String(opt.floating)}
                                    type="button"
                                    role="radio"
                                    aria-checked={active}
                                    onClick={() => {
                                        setMeta((m) => ({
                                            ...m,
                                            embed_config: { ...m.embed_config, floating: opt.floating },
                                        }));
                                        if (!opt.floating) {
                                            setShowBindSnippet(true);
                                        }
                                    }}
                                    data-testid={opt.floating ? 'embed-mode-floating' : 'embed-mode-existing'}
                                    className={cn(
                                        'flex items-start gap-2.5 rounded-xl border p-3.5 text-left transition-all',
                                        active
                                            ? 'border-primary bg-primary/8 ring-1 ring-primary/25'
                                            : 'border-hairline bg-surface hover:border-stroke hover:bg-fill-1/40',
                                    )}
                                >
                                    <span className={cn('mt-0.5 grid size-4 shrink-0 place-items-center rounded-full border', active ? 'border-primary bg-primary text-primary-foreground' : 'border-stroke bg-surface')}>
                                        {active && <Check className="size-2.5" />}
                                    </span>
                                    <div className="min-w-0">
                                        <p className="text-xs font-semibold text-label-1">{opt.title}</p>
                                        <p className="mt-0.5 text-[11px] leading-snug text-label-3">{opt.desc}</p>
                                    </div>
                                </button>
                            );
                        })}
                    </div>

                    {isFloating && (
                        <div className="grid gap-3 rounded-xl border border-hairline bg-surface p-3.5 sm:grid-cols-[1fr_180px_auto] sm:items-end">
                            <div className="grid gap-1.5">
                                <Label htmlFor="da-emb-lbl">{__('Floating button label')}</Label>
                                <Input
                                    id="da-emb-lbl"
                                    value={meta.embed_config?.button_label || ''}
                                    onChange={(e) => setMeta((m) => ({
                                        ...m,
                                        embed_config: { ...m.embed_config, button_label: e.target.value },
                                    }))}
                                    placeholder={__('Book a live demo')}
                                />
                            </div>
                            <div className="grid gap-1.5">
                                <Label>{__('Launcher position')}</Label>
                                <Select
                                    value={meta.embed_config?.position || 'bottom-right'}
                                    onValueChange={(position) => setMeta((m) => ({
                                        ...m,
                                        embed_config: { ...m.embed_config, position },
                                    }))}
                                    options={[
                                        { value: 'bottom-right', label: __('Bottom right') },
                                        { value: 'bottom-left', label: __('Bottom left') },
                                    ]}
                                />
                            </div>
                            <div className="grid gap-1.5">
                                <span className="text-[11px] font-medium text-label-3">{__('Live preview')}</span>
                                <span className="inline-flex h-9 items-center gap-1.5 rounded-full bg-primary px-3.5 text-xs font-medium text-primary-foreground shadow-sm">
                                    <Radio className="size-3.5" aria-hidden />
                                    {meta.embed_config?.button_label?.trim() || __('Book a live demo')}
                                </span>
                            </div>
                        </div>
                    )}
                </div>

                {/* One-line install script */}
                <div className="grid gap-2">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <Label className="text-xs font-medium text-label-2">{__('Script to paste before </body>')}</Label>
                        <Button type="button" variant="outline" size="sm" onClick={() => copyText(embedScriptTag, __('Embed script copied.'))}>
                            <Copy className="size-3.5" />{__('Copy script')}
                        </Button>
                    </div>
                    <pre className="overflow-x-auto rounded-xl border border-hairline bg-fill-1/60 p-3.5 font-mono text-xs text-label-1">
                        <code>{embedScriptTag}</code>
                    </pre>
                </div>

                {/* Optional collapsible snippets & webinar scheduling */}
                <div className="grid gap-2 border-t border-hairline pt-3">
                    <div>
                        <button
                            type="button"
                            onClick={() => setShowBindSnippet((v) => !v)}
                            aria-expanded={showBindSnippet}
                            className="inline-flex items-center gap-1.5 text-xs font-medium text-label-2 hover:text-label-1"
                        >
                            {showBindSnippet ? <ChevronDown className="size-3.5 text-label-3" /> : <ChevronRight className="size-3.5 text-label-3" />}
                            {__('Bind one of your existing buttons (optional)')}
                        </button>
                        {showBindSnippet && (
                            <div className="mt-2.5 grid gap-2 rounded-xl border border-hairline bg-fill-1/35 p-3.5">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <p className="text-xs text-label-2">{__('Add this attribute to any existing button on your website so clicking it opens the live demo:')}</p>
                                    <Button type="button" variant="outline" size="sm" onClick={() => copyText(triggerButtonSnippet, __('Button attribute copied.'))}>
                                        <Copy className="size-3.5" />{__('Copy snippet')}
                                    </Button>
                                </div>
                                <pre className="overflow-x-auto rounded-lg border border-hairline bg-surface p-3 font-mono text-xs text-label-1">
                                    <code>{triggerButtonSnippet}</code>
                                </pre>
                            </div>
                        )}
                    </div>

                    <div>
                        <button
                            type="button"
                            onClick={() => setShowSchedule((v) => !v)}
                            aria-expanded={showSchedule}
                            className="inline-flex items-center gap-1.5 text-xs font-medium text-label-2 hover:text-label-1"
                        >
                            {showSchedule ? <ChevronDown className="size-3.5 text-label-3" /> : <ChevronRight className="size-3.5 text-label-3" />}
                            {__('Advanced scheduling & seat limit (optional webinar mode)')}
                        </button>
                        {showSchedule && (
                            <div className="mt-2.5 grid gap-3 rounded-xl border border-hairline bg-fill-1/35 p-3.5 sm:grid-cols-2 lg:grid-cols-4">
                                <div className="grid gap-1.5">
                                    <Label>{__('Availability mode')}</Label>
                                    <Select value={meta.schedule_mode} onValueChange={(schedule_mode) => setMeta((m) => ({ ...m, schedule_mode }))} options={SCHEDULE_OPTIONS()} />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="da-start">{__('Start date & time')}</Label>
                                    <DateTimePicker id="da-start" value={meta.starts_at} onChange={(starts_at) => setMeta((m) => ({ ...m, starts_at }))} />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="da-seats">{__('Max seats')}</Label>
                                    <NumberInput
                                        id="da-seats"
                                        min={1}
                                        max={100000}
                                        value={meta.max_seats}
                                        onChange={(e) => setMeta((m) => ({ ...m, max_seats: e.target.value }))}
                                        placeholder={__('Unlimited')}
                                    />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="da-tz">{__('Time zone')}</Label>
                                    <Select id="da-tz" value={meta.timezone} onValueChange={(timezone) => setMeta((m) => ({ ...m, timezone }))} options={timezoneOptions({ current: meta.timezone })} />
                                </div>
                            </div>
                        )}
                    </div>
                </div>

                {/* Card 1 save bar */}
                <div className="flex flex-wrap items-center justify-between gap-3 border-t border-hairline pt-4">
                    <div className="flex items-center gap-2 text-xs text-label-2">
                        {embedDirty ? (
                            <>
                                <span className="size-2 shrink-0 rounded-full bg-warning" aria-hidden />
                                <span className="font-medium text-label-1">{__('Unsaved changes')}</span>
                            </>
                        ) : (
                            <>
                                <Check className="size-3.5 shrink-0 text-success" aria-hidden />
                                <span>{__('All changes saved')}</span>
                            </>
                        )}
                    </div>
                    <Button
                        type="button"
                        variant={embedDirty ? 'default' : 'outline'}
                        busy={savingMeta}
                        onClick={onSaveEmbed}
                        data-testid="save-embed-btn"
                    >
                        <Save className="size-4" aria-hidden />{__('Save embed settings')}
                    </Button>
                </div>
            </Card>

            {/* STEP 2 OF 2: CRM, TEAM ALERTS & LIVE TOOLS */}
            <Card className="grid gap-5 p-5 sm:p-6" data-testid="webinar-mcp-policy">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0 flex-1">
                        <div className="flex items-center gap-2">
                            <span className="grid size-6 shrink-0 place-items-center rounded-full bg-primary/12 text-xs font-semibold text-primary">2</span>
                            <h2 className="flex items-center gap-2 text-base font-semibold text-label-1">
                                <Plug className="size-4 text-primary" />{__('CRM, team alerts & live tools')}
                            </h2>
                        </div>
                        <p className="mt-1 text-xs leading-relaxed text-muted-foreground">
                            {__('Automatically send qualified leads to your CRM or Slack, and choose which tools :agent can use live during calls.', { agent: agentName })}
                        </p>
                    </div>
                    <Button variant="outline" size="sm" asChild>
                        <Link to="/app/company?tab=integrations">
                            <Plug className="size-3.5" />{__('Connect my apps')}
                        </Link>
                    </Button>
                </div>

                {/* Connected apps status strip */}
                {activeConnected.length > 0 ? (
                    <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-hairline bg-fill-1/40 px-3.5 py-2.5">
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="text-xs font-medium text-label-2">{__('Connected apps:')}</span>
                            {activeConnected.map((ct) => (
                                <Badge key={ct.toolkit} variant="success">
                                    {ct.name || ct.toolkit}
                                </Badge>
                            ))}
                        </div>
                        <Link to="/app/company?tab=integrations" className="text-xs font-medium text-primary hover:underline">
                            {__('Manage')}
                        </Link>
                    </div>
                ) : (
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-hairline bg-fill-1/40 px-4 py-3">
                        <p className="min-w-0 flex-1 text-xs leading-relaxed text-label-2">
                            {__('No app connected yet — connect HubSpot, Slack, Google Calendar or Sheets in one click to turn on automations.')}
                        </p>
                        <Button variant="outline" size="sm" className="shrink-0" asChild>
                            <Link to="/app/company?tab=integrations">{__('Connect an app')}</Link>
                        </Button>
                    </div>
                )}

                {/* SUB-SECTION A: POST-DEMO / FUNNEL AUTOMATIONS */}
                <div className="grid gap-3 border-t border-hairline pt-4">
                    <div className="flex flex-wrap items-start justify-between gap-2">
                        <div>
                            <h3 className="flex items-center gap-1.5 text-sm font-semibold text-label-1">
                                <Zap className="size-4 text-primary" />{__('Automatic workflows (after or around the demo)')}
                            </h3>
                            <p className="mt-0.5 text-xs text-muted-foreground">
                                {__('Runs automatically after each demo, on registration or when a prospect clicks your CTA.')}
                            </p>
                        </div>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            data-testid="add-funnel-action-btn"
                            onClick={() => {
                                loadTools(defaultFunnelToolkit);
                                setMcpPolicy((p) => ({
                                    ...p,
                                    funnel_actions: [...(p.funnel_actions || []), {
                                        trigger: 'funnel_end',
                                        only_hot: false,
                                        toolkit: defaultFunnelToolkit,
                                        tool: '',
                                        params: { email: '{email}', first_name: '{first_name}', score: '{qualification_score}', summary: '{summary}' },
                                    }],
                                }));
                            }}
                        >
                            <Plus className="size-3.5" />{__('Custom action')}
                        </Button>
                    </div>

                    {/* One-click starter recipes — aligned with Quick add chips */}
                    <div className="flex flex-wrap items-center gap-1.5" data-testid="crm-starter-recipes">
                        <span className="text-xs text-label-3">{__('Quick recipes:')}</span>
                        {CRM_RECIPES().map((recipe) => (
                            <button
                                key={recipe.id}
                                type="button"
                                onClick={() => addRecipe(recipe)}
                                data-testid={`crm-recipe-${recipe.id}`}
                                className="rounded-full border border-hairline bg-surface px-2.5 py-1 text-xs text-label-2 transition-colors hover:border-primary/30 hover:bg-primary/5 hover:text-label-1"
                            >
                                + {recipe.label}
                            </button>
                        ))}
                    </div>

                    {(mcpPolicy.funnel_actions || []).length === 0 ? (
                        <div className="rounded-xl border border-dashed border-stroke p-5 text-center">
                            <p className="text-xs text-muted-foreground">
                                {__('No automation yet — click a quick recipe above to set up your first CRM sync or team alert in seconds.')}
                            </p>
                        </div>
                    ) : (
                        <div className="grid gap-2.5" data-testid="crm-funnel-actions-list">
                            {(mcpPolicy.funnel_actions || []).map((act, i) => {
                                const discovered = toolsByToolkit[act.toolkit] || [];
                                const selectedToolObj = discovered.find((t) => t.name === act.tool);
                                const paramEntries = Object.entries(act.params || {});
                                const paramsOpen = Boolean(expandedParams[i]);
                                return (
                                    <div key={`fa-${i}`} className="grid gap-3 rounded-xl border border-hairline bg-surface p-3.5">
                                        <div className="grid gap-2 sm:grid-cols-[24px_220px_155px_1fr_auto] sm:items-center">
                                            <span className="grid size-6 shrink-0 place-items-center rounded-md bg-fill-1 text-xs font-semibold tabular-nums text-label-2">
                                                {i + 1}
                                            </span>
                                            <Select
                                                value={act.trigger}
                                                onValueChange={(trigger) => updateFunnelAction(i, {
                                                    trigger,
                                                    ...(trigger !== 'funnel_end' ? { only_hot: false } : {}),
                                                })}
                                                options={[
                                                    { value: 'funnel_end', label: __('After demo (scored)') },
                                                    { value: 'funnel_register', label: __('On lead capture') },
                                                    { value: 'funnel_cta', label: __('On link click') },
                                                ]}
                                            />
                                            <Select
                                                value={act.toolkit}
                                                onValueChange={(toolkit) => {
                                                    loadTools(toolkit);
                                                    updateFunnelAction(i, { toolkit, tool: '' });
                                                }}
                                                options={toolkitOptions}
                                            />
                                            <div className="min-w-0">
                                                {(toolErrors[act.toolkit] && discovered.length === 0 && !loadingToolkit[act.toolkit]) ? (
                                                    <div className="flex items-center justify-between gap-2 rounded-md border border-destructive/40 bg-destructive/5 px-3 py-1.5 text-xs text-destructive">
                                                        <span className="truncate">{toolErrors[act.toolkit]}</span>
                                                        <Button type="button" variant="outline" size="sm" onClick={() => loadTools(act.toolkit, true)}>
                                                            <RefreshCw className="size-3" />{__('Try again')}
                                                        </Button>
                                                    </div>
                                                ) : (discovered.length > 0 || loadingToolkit[act.toolkit] || !Array.isArray(toolsByToolkit[act.toolkit])) ? (
                                                    <Select
                                                        value={act.tool || '__none__'}
                                                        onValueChange={(tool) => {
                                                            if (tool === '__none__') return;
                                                            const metaTool = discovered.find((t) => t.name === tool);
                                                            const nextParams = { ...(act.params || {}) };
                                                            (metaTool?.required_params || []).forEach((reqKey) => {
                                                                if (!(reqKey in nextParams)) {
                                                                    nextParams[reqKey] = defaultValueForParam(reqKey);
                                                                }
                                                            });
                                                            updateFunnelAction(i, { tool, params: nextParams });
                                                        }}
                                                        options={buildToolOptions(act.toolkit, act.tool)}
                                                    />
                                                ) : (
                                                    <Input
                                                        value={act.tool}
                                                        onChange={(e) => updateFunnelAction(i, { tool: e.target.value })}
                                                        placeholder={__('Choose an action…')}
                                                    />
                                                )}
                                            </div>
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                className="text-destructive"
                                                aria-label={__('Delete')}
                                                onClick={() => setMcpPolicy((p) => ({
                                                    ...p,
                                                    funnel_actions: (p.funnel_actions || []).filter((_, idx) => idx !== i),
                                                }))}
                                            >
                                                <Trash2 className="size-4" />
                                            </Button>
                                        </div>

                                        {selectedToolObj?.description && (
                                            <p className="pl-8 text-xs text-muted-foreground">{selectedToolObj.description}</p>
                                        )}

                                        {/* Filter toggle + collapsible parameters */}
                                        <div className="flex flex-wrap items-center justify-between gap-2 border-t border-hairline/70 pt-2.5 sm:pl-8">
                                            <div className="flex flex-wrap items-center gap-2">
                                                {act.trigger === 'funnel_end' && (
                                                    <button
                                                        type="button"
                                                        onClick={() => updateFunnelAction(i, { only_hot: !act.only_hot })}
                                                        data-testid={`funnel-only-hot-${i}`}
                                                        className={cn(
                                                            'inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-medium transition-colors',
                                                            act.only_hot
                                                                ? 'border-primary/35 bg-primary/10 text-primary hover:bg-primary/15'
                                                                : 'border-hairline bg-fill-1/50 text-label-2 hover:bg-fill-1 hover:text-label-1',
                                                        )}
                                                    >
                                                        {act.only_hot && <Flame className="size-3" />}
                                                        {act.only_hot
                                                            ? __('Hot leads only (≥ :score)', { score: hotThreshold })
                                                            : __('All leads')}
                                                    </button>
                                                )}
                                            </div>

                                            <button
                                                type="button"
                                                onClick={() => setExpandedParams((cur) => ({ ...cur, [i]: !cur[i] }))}
                                                aria-expanded={paramsOpen}
                                                data-testid={`toggle-action-params-${i}`}
                                                className="inline-flex items-center gap-1.5 text-xs font-medium text-label-3 transition-colors hover:text-label-1"
                                            >
                                                <SlidersHorizontal className="size-3.5" />
                                                {paramsOpen
                                                    ? __('Hide sent fields')
                                                    : __('Customize sent fields (:count)', { count: paramEntries.length })}
                                            </button>
                                        </div>

                                        {paramsOpen && (
                                            <div className="grid gap-2 rounded-lg border border-hairline bg-fill-1/35 p-3 sm:ml-8">
                                                <div className="flex flex-wrap items-center justify-between gap-2">
                                                    <span className="text-[11px] text-label-3">
                                                        {__('Variables:')} {'{email}'}, {'{first_name}'}, {'{company}'}, {'{qualification_score}'}, {'{qualification_tier}'}, {'{summary}'}
                                                    </span>
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="sm"
                                                        onClick={() => updateFunnelParam(i, `field_${paramEntries.length + 1}`, `field_${paramEntries.length + 1}`, '')}
                                                    >
                                                        <Plus className="size-3" />{__('Add parameter')}
                                                    </Button>
                                                </div>
                                                {paramEntries.map(([pKey, pVal], pIdx) => (
                                                    <div key={`p-${i}-${pIdx}`} className="grid gap-2 sm:grid-cols-[170px_1fr_auto]">
                                                        <Input
                                                            value={pKey}
                                                            onChange={(e) => updateFunnelParam(i, pKey, e.target.value, String(pVal ?? ''))}
                                                            placeholder={__('Parameter name')}
                                                            className="bg-surface font-mono text-xs"
                                                        />
                                                        <Input
                                                            value={String(pVal ?? '')}
                                                            onChange={(e) => updateFunnelParam(i, pKey, pKey, e.target.value)}
                                                            placeholder="{email}"
                                                            className="bg-surface text-xs"
                                                        />
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="icon"
                                                            className="text-destructive"
                                                            aria-label={__('Delete')}
                                                            onClick={() => updateFunnelParam(i, pKey, null, '')}
                                                        >
                                                            <Trash2 className="size-3.5" />
                                                        </Button>
                                                    </div>
                                                ))}
                                            </div>
                                        )}
                                    </div>
                                );
                            })}
                        </div>
                    )}
                </div>

                {/* SUB-SECTION B: LIVE TOOLS ALLOWED DURING CALLS */}
                <div className="grid gap-3 border-t border-hairline pt-4">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div className="min-w-0 flex-1">
                            <h3 className="text-sm font-semibold text-label-1">{__('Live tools allowed during the call')}</h3>
                            <p className="mt-0.5 text-xs text-muted-foreground">
                                {__('For safety, :agent cannot touch your external tools during a live call unless you explicitly allow them below (e.g. booking a calendar slot).', { agent: agentName })}
                            </p>
                        </div>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            className="shrink-0"
                            data-testid="add-live-tool-btn"
                            onClick={() => addLiveTool(defaultLiveToolkit)}
                        >
                            <Plus className="size-3.5" />{__('Allow live tool')}
                        </Button>
                    </div>

                    {/* Quick-add live tool chips */}
                    <div className="flex flex-wrap items-center gap-1.5" data-testid="live-tool-quick-chips">
                        <span className="text-xs text-label-3">{__('Quick add:')}</span>
                        {LIVE_TOOL_CHIPS().map((chip) => (
                            <button
                                key={chip.id}
                                type="button"
                                onClick={() => addLiveTool(chip.toolkit)}
                                className="rounded-full border border-hairline bg-surface px-2.5 py-1 text-xs text-label-2 transition-colors hover:border-primary/30 hover:bg-primary/5 hover:text-label-1"
                            >
                                + {chip.label}
                            </button>
                        ))}
                    </div>

                    {(mcpPolicy.live_tools || []).length === 0 ? (
                        <p className="rounded-xl border border-dashed border-stroke px-4 py-3 text-xs text-muted-foreground">
                            {__('No external tool allowed live — :agent stays focused on running the product demo and answering from your knowledge base.', { agent: agentName })}
                        </p>
                    ) : (
                        <div className="grid gap-2" data-testid="crm-live-tools-list">
                            {(mcpPolicy.live_tools || []).map((lt, i) => {
                                const discovered = toolsByToolkit[lt.toolkit] || [];
                                return (
                                    <div key={`lt-${i}`} className="grid gap-2 rounded-xl border border-hairline bg-surface p-3 sm:grid-cols-[190px_1fr_auto] sm:items-center">
                                        <Select
                                            value={lt.toolkit}
                                            onValueChange={(toolkit) => {
                                                loadTools(toolkit);
                                                setMcpPolicy((p) => ({
                                                    ...p,
                                                    live_tools: (p.live_tools || []).map((x, idx) => (idx === i ? { ...x, toolkit, tool: '' } : x)),
                                                }));
                                            }}
                                            options={toolkitOptions}
                                        />
                                        <div className="min-w-0">
                                            {(discovered.length > 0 || loadingToolkit[lt.toolkit] || !Array.isArray(toolsByToolkit[lt.toolkit])) ? (
                                                <Select
                                                    value={lt.tool || '__none__'}
                                                    onValueChange={(tool) => {
                                                        if (tool === '__none__') return;
                                                        setMcpPolicy((p) => ({
                                                            ...p,
                                                            live_tools: (p.live_tools || []).map((x, idx) => (idx === i ? { ...x, tool } : x)),
                                                        }));
                                                    }}
                                                    options={buildToolOptions(lt.toolkit, lt.tool)}
                                                />
                                            ) : (
                                                <Input
                                                    value={lt.tool}
                                                    onChange={(e) => setMcpPolicy((p) => ({
                                                        ...p,
                                                        live_tools: (p.live_tools || []).map((x, idx) => (idx === i ? { ...x, tool: e.target.value } : x)),
                                                    }))}
                                                    placeholder={__('Choose an action…')}
                                                />
                                            )}
                                        </div>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            className="text-destructive"
                                            aria-label={__('Delete')}
                                            onClick={() => setMcpPolicy((p) => ({
                                                ...p,
                                                live_tools: (p.live_tools || []).filter((_, idx) => idx !== i),
                                            }))}
                                        >
                                            <Trash2 className="size-4" />
                                        </Button>
                                    </div>
                                );
                            })}
                        </div>
                    )}
                </div>

                {/* Card 2 save bar */}
                <div className="flex flex-wrap items-center justify-between gap-3 border-t border-hairline pt-4">
                    <div className="flex items-center gap-2 text-xs text-label-2">
                        {mcpDirty ? (
                            <>
                                <span className="size-2 shrink-0 rounded-full bg-warning" aria-hidden />
                                <span className="font-medium text-label-1">{__('Unsaved changes')}</span>
                            </>
                        ) : (
                            <>
                                <Check className="size-3.5 shrink-0 text-success" aria-hidden />
                                <span>{__('All changes saved')}</span>
                            </>
                        )}
                    </div>
                    <Button
                        type="button"
                        variant={mcpDirty ? 'default' : 'outline'}
                        busy={savingMcp}
                        onClick={saveIntegrations}
                        data-testid="save-integrations-btn"
                    >
                        <Save className="size-4" aria-hidden />{__('Save integrations')}
                    </Button>
                </div>
            </Card>
        </div>
    );
}
