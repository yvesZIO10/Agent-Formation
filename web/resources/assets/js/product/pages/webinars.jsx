import { useEffect, useMemo, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { IconAlertCircle as AlertCircle, IconArrowLeft as ArrowLeft, IconBook as BookOpen, IconCalendar as Calendar, IconCheck as Check, IconCircleCheck as CheckCircle2, IconChevronDown as ChevronDown, IconChevronRight as ChevronRight, IconCode as Code2, IconCopy as Copy, IconDownload as Download, IconExternalLink as ExternalLink, IconFileText as FileText, IconFlame as Flame, IconWorld as Globe, IconSchool as GraduationCap, IconHelpCircle as HelpCircle, IconStack2 as Layers, IconLayoutGrid as LayoutGrid, IconLink as Link2, IconList as List, IconLoader2 as Loader2, IconLock as Lock, IconMessageCircle as MessageCircle, IconDots as MoreHorizontal, IconPlayerPause as Pause, IconPlayerPlay as Play, IconPlus as Plus, IconPresentation as Presentation, IconRadio as Radio, IconRefresh as RefreshCw, IconDeviceFloppy as Save, IconSettings as Settings, IconShieldCheck as ShieldCheck, IconAdjustmentsHorizontal as SlidersHorizontal, IconSparkles as Sparkles, IconTrash as Trash2, IconTrendingUp as TrendingUp, IconUsers as Users, IconUsersGroup as UsersRound } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ActionMenuButton, ConfirmDialog, EmptyState, Forbidden, LoadError, Loading, PageHeader, SideSubMenuLayout, useListTools } from '../common';
import { api, canSeeTeams, cn, dateTimeOf, humanError, requestHeaders, useResource } from '../lib';
import { useSession } from '../shell';
import { ArtifactCard, ArtifactSubToolbar } from '../ui/artifact-card';
import { Button } from '../ui/button';
import { Dialog, DialogContent, DialogTrigger } from '../ui/dialog';
import {
    AdaptiveContextMenu,
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
    MenuDivider,
    MenuPanel,
    MenuRowItem,
    createContextAnchor,
} from '../ui/dropdown-menu';
import { IconButton } from '../ui/icon-button';
import { Input, Label, Textarea } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { webinarDurationOptions } from '../ui/schedule-options';
import { Select } from '../ui/select';
import { Switch } from '../ui/switch';
import { roleColorStyle } from './roles';
import { DemoEmbedCrmPanel } from './demo-embed-crm-panel';
import { DemoKnowledgePanel } from './demo-knowledge-panel';
import { LiveDemoConfigCard, LiveInteractionsCard } from './demo-live-config';
import { DemoQualificationPanel } from './demo-qualification-panel';
import { WebinarDeckConfigPanel } from './webinar-deck-config';

const STATUS_META = () => ({
    draft: { label: __('Draft'), variant: 'default' },
    published: { label: __('Active'), variant: 'success' },
    scheduled: { label: __('Active'), variant: 'success' },
    live: { label: __('Active'), variant: 'success' },
    ended: { label: __('Ended'), variant: 'outline' },
    archived: { label: __('Archived webinar'), variant: 'default' },
});

const isActiveAgentStatus = (status) => status === 'live' || status === 'scheduled' || status === 'published';

const AGENT_MODE_META = () => ({
    sales: {
        id: 'sales',
        label: __('Sales demo'),
        shortLabel: __('Sales demo'),
        description: __('Walks prospects through your product live, qualifies leads and syncs with your CRM.'),
        icon: Radio,
        defaultAgent: 'Aria',
        defaultSchedule: 'evergreen',
        defaultStage: 'live_app',
        defaultVisibility: 'public',
        titlePlaceholder: __('e.g. Discover Acme live in under 10 minutes'),
        urlLabel: __('Application URL to pilot live'),
        urlPlaceholder: 'https://app.monproduit.com',
    },
    onboarding: {
        id: 'onboarding',
        label: __('Onboarding'),
        shortLabel: __('Onboarding'),
        description: __('Guides employees in E-learning or SaaS sign-ups step by step — instructor tone, zero sales pitch.'),
        icon: GraduationCap,
        defaultAgent: 'Alex',
        defaultSchedule: 'evergreen',
        defaultStage: 'live_app',
        defaultVisibility: 'workspace',
        titlePlaceholder: __('e.g. Getting started with our internal CRM'),
        urlLabel: __('Software URL to guide users through'),
        urlPlaceholder: 'https://app.monoutil.com',
    },
    webinar: {
        id: 'webinar',
        label: __('Webinar'),
        shortLabel: __('Webinar'),
        description: __('Presents a PDF deck or web link on a schedule with live Q&A for multiple attendees.'),
        icon: Presentation,
        defaultAgent: 'Clara',
        defaultSchedule: 'fixed',
        defaultStage: 'pdf_deck',
        defaultVisibility: 'public',
        titlePlaceholder: __('e.g. Monthly product walkthrough & live Q&A'),
        urlLabel: __('Presentation or web link (optional)'),
        urlPlaceholder: 'https://docs.google.com/presentation/...',
    },
});

function modeMetaOf(mode) {
    const map = AGENT_MODE_META();
    return map[mode] || map.sales;
}

const VOICE_OPTIONS = () => [
    { value: 'brise', label: 'Brise' },
    { value: 'sillage', label: 'Sillage' },
    { value: 'marin', label: 'Marin' },
    { value: 'cedar', label: 'Cedar' },
];

const LANGUAGE_OPTIONS = () => [
    { value: 'fr', label: 'Français' },
    { value: 'en', label: 'English' },
    { value: 'es', label: 'Español' },
    { value: 'de', label: 'Deutsch' },
    { value: 'it', label: 'Italiano' },
    { value: 'pt', label: 'Português' },
    { value: 'nl', label: 'Nederlands' },
];

const LANGUAGE_LABELS = {
    fr: 'Français',
    en: 'English',
    es: 'Español',
    de: 'Deutsch',
    it: 'Italiano',
    pt: 'Português',
    nl: 'Nederlands',
};

const normalizeLanguage = (raw) => {
    const clean = String(raw || '').trim().toLowerCase().split(/[-_]/)[0];
    return Object.prototype.hasOwnProperty.call(LANGUAGE_LABELS, clean) ? clean : 'fr';
};

const normalizeVoice = (raw) => {
    const clean = String(raw || '').trim().toLowerCase();
    const valid = VOICE_OPTIONS().map((o) => o.value);
    return valid.includes(clean) ? clean : 'brise';
};

const DEFAULT_DEMO_PLAN = () => [
    __('1. Quick intro & check the prospect context'),
    __('2. Main problem solved & who the product is built for'),
    __('3. Walkthrough of the 3 core features'),
    __('4. Pricing overview & key integrations'),
    __('5. Next step (book a founder call or start a trial)'),
].join('\n');

function formatDateTimeInput(ts) {
    if (!ts) {
        return '';
    }
    const d = new Date(ts * 1000);
    const pad = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

function tierBadge(tier, score, isOnboarding = false) {
    if (score === null || score === undefined) {
        return <Badge variant="outline">{__('Not scored')}</Badge>;
    }
    if (tier === 'hot') {
        return <Badge variant="success">{isOnboarding ? __('Activated') : __('Hot')} · {score}/100</Badge>;
    }
    if (tier === 'warm') {
        return <Badge variant="warning">{isOnboarding ? __('In progress') : __('Warm lead')} · {score}/100</Badge>;
    }
    return <Badge variant="default">{isOnboarding ? __('Needs follow-up') : __('Cold')} · {score}/100</Badge>;
}

/** Granular Internal Team & Public Sharing Dialog for any Live Agent (Onboarding / Demo / Webinar). */
function ShareAgentDialog({ open, onOpenChange, workspaceId, webinar, onSaved, onActivate = null }) {
    const [tab, setTab] = useState('team'); // 'team' | 'public'
    const [directory, setDirectory] = useState({ roles: [], teams: [], members: [] });
    const [rules, setRules] = useState([]);
    const [showInCatalogue, setShowInCatalogue] = useState(true);
    const [publicEnabled, setPublicEnabled] = useState(false);
    const [granteeType, setGranteeType] = useState('workspace');
    const [granteeId, setGranteeId] = useState('');
    const [saving, setSaving] = useState(false);
    const [activating, setActivating] = useState(false);
    const [localStatus, setLocalStatus] = useState('draft');

    useEffect(() => {
        if (!open || !webinar) return;
        setTab('team');
        setLocalStatus(webinar.status || 'draft');
        const cfg = webinar.live_demo_config || {};
        const rawRules = Array.isArray(cfg.share_rules) ? cfg.share_rules : [];
        const isOnb = (webinar.agent_mode || 'sales') === 'onboarding';
        const vis = webinar.visibility || (isOnb ? 'workspace' : 'public');
        const hasInternal = vis === 'workspace' || vis === 'both';
        const initialRules = rawRules.length > 0
            ? rawRules.map((r) => ({ grantee_type: r.grantee_type, grantee_id: r.grantee_id || null }))
            : (isOnb && hasInternal && cfg.show_in_catalogue !== false
                ? [{ grantee_type: 'workspace', grantee_id: null }]
                : []);
        setShowInCatalogue(hasInternal && cfg.show_in_catalogue !== false && (initialRules.length > 0 || isOnb));
        setPublicEnabled(vis === 'public' || vis === 'both');
        setRules(initialRules);
        setGranteeType('role');
        setGranteeId('');
        api('GET', `/api/workspaces/${workspaceId}/roles`)
            .then((res) => {
                if (res?.data) {
                    setDirectory({
                        roles: res.data.roles || [],
                        teams: res.data.teams || [],
                        members: res.data.members || [],
                    });
                }
            })
            .catch(() => {});
    }, [open, webinar, workspaceId]);

    const typeOptions = [
        { value: 'workspace', label: __('Entire organization') },
        { value: 'role', label: __('Business role (@)') },
        { value: 'team', label: __('Team') },
        { value: 'user', label: __('Member') },
    ];

    const targetOptions = useMemo(() => {
        if (granteeType === 'role') {
            return (directory.roles || []).map((r) => ({ value: r.id, label: `@${r.name}` }));
        }
        if (granteeType === 'team') {
            return (directory.teams || []).map((t) => ({ value: t.id, label: t.name }));
        }
        if (granteeType === 'user') {
            return (directory.members || []).map((m) => ({ value: m.id, label: `${m.name} (${m.email})` }));
        }
        return [];
    }, [granteeType, directory]);

    const hydrateRule = (r) => {
        if (r.grantee_type === 'workspace') {
            return { ...r, label: __('Entire organization'), subtitle: __('All workspace members'), color: null };
        }
        if (r.grantee_type === 'role') {
            const found = (directory.roles || []).find((x) => x.id === r.grantee_id);
            return { ...r, label: found ? `@${found.name}` : r.grantee_id, subtitle: __('Business role'), color: found?.color || 'orange' };
        }
        if (r.grantee_type === 'team') {
            const found = (directory.teams || []).find((x) => x.id === r.grantee_id);
            return { ...r, label: found?.name || r.grantee_id, subtitle: __('Team'), color: null };
        }
        const found = (directory.members || []).find((x) => x.id === r.grantee_id);
        return { ...r, label: found?.name || r.grantee_id, subtitle: found?.email || __('Member'), color: null };
    };

    const addRule = () => {
        if (granteeType !== 'workspace' && !granteeId) return;
        const gid = granteeType === 'workspace' ? null : granteeId;
        const key = `${granteeType}:${gid || 'all'}`;
        if (!rules.some((r) => `${r.grantee_type}:${r.grantee_id || 'all'}` === key)) {
            setRules((prev) => [...prev, { grantee_type: granteeType, grantee_id: gid }]);
        }
        setShowInCatalogue(true);
        setGranteeId('');
    };

    const activateDirectly = async () => {
        if (!webinar) return false;
        setActivating(true);
        try {
            if (onActivate) {
                await onActivate();
            } else {
                await api('PATCH', `/api/workspaces/${workspaceId}/webinars/${webinar.id}`, {
                    status: 'live',
                    ...(webinar.schedule_mode === 'fixed' && !webinar.starts_at ? { schedule_mode: 'evergreen' } : {}),
                });
                toast.success(__('Demo agent is now live and ready for visitors.'));
            }
            setLocalStatus('live');
            onSaved?.();
            return true;
        } catch (err) {
            toast.error(humanError(err));
            return false;
        } finally {
            setActivating(false);
        }
    };

    const submit = async (e) => {
        e.preventDefault();
        if (!webinar) return;
        setSaving(true);
        try {
            let finalRules = [...rules];
            if (showInCatalogue && (granteeType === 'workspace' || granteeId)) {
                const pendingGid = granteeType === 'workspace' ? null : granteeId;
                const pendingKey = `${granteeType}:${pendingGid || 'all'}`;
                if (!finalRules.some((r) => `${r.grantee_type}:${r.grantee_id || 'all'}` === pendingKey)) {
                    finalRules.push({ grantee_type: granteeType, grantee_id: pendingGid });
                }
            }
            if (showInCatalogue && finalRules.length === 0) {
                finalRules = [{ grantee_type: 'workspace', grantee_id: null }];
            }
            const internalActive = showInCatalogue && finalRules.length > 0;
            const nextVisibility = internalActive && publicEnabled
                ? 'both'
                : internalActive
                    ? 'workspace'
                    : publicEnabled
                        ? 'public'
                        : 'workspace';
            const res = await api('PUT', `/api/workspaces/${workspaceId}/webinars/${webinar.id}/access`, {
                rules: internalActive ? finalRules : [],
                visibility: nextVisibility,
                show_in_catalogue: internalActive,
            });
            // If sharing internally while still in draft, also activate immediately so employees see it right away!
            if (internalActive && localStatus !== 'live' && localStatus !== 'scheduled') {
                try {
                    await api('PATCH', `/api/workspaces/${workspaceId}/webinars/${webinar.id}`, {
                        status: 'live',
                        ...(webinar.schedule_mode === 'fixed' && !webinar.starts_at ? { schedule_mode: 'evergreen' } : {}),
                    });
                    setLocalStatus('live');
                    toast.success(__('Agent activated and shared with your team.'));
                } catch (actErr) {
                    toast.warning(humanError(actErr));
                }
            } else {
                toast.success(__('Sharing settings saved.'));
            }
            onSaved?.(res.data);
            onOpenChange(false);
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSaving(false);
        }
    };

    if (!webinar) return null;
    const isActive = localStatus === 'live' || localStatus === 'scheduled';
    const internalUrl = `${window.location.origin}/app/live-agents?agent=${webinar.id}`;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                title={__('Share this live agent')}
                description={__('Share with your employees (whole organization, @roles, teams or members) or via a public link.')}
                className="max-w-xl"
            >
                <div className="mb-1 inline-flex w-fit items-center rounded-full bg-[var(--ds-fill-ghost-hover)] p-0.5 text-xs font-medium" role="tablist">
                    {[
                        ['team', Users, __('Team (internal)')],
                        ['public', Globe, __('Public link')],
                    ].map(([key, Icon, label]) => (
                        <button
                            key={key}
                            type="button"
                            role="tab"
                            aria-selected={tab === key}
                            data-testid={`agent-share-tab-${key}`}
                            onClick={() => setTab(key)}
                            className={cn(
                                'inline-flex hit h-7 items-center gap-1.5 whitespace-nowrap rounded-full px-3.5 transition-colors [&_svg]:size-3.5',
                                tab === key ? 'bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)] shadow-2xs' : 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                            )}
                        >
                            <Icon /><span>{label}</span>
                        </button>
                    ))}
                </div>

                <form onSubmit={submit} className="grid gap-4 pt-1">
                    {tab === 'team' ? (
                        <>
                            {!isActive && (
                                <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-[color-mix(in_srgb,var(--ds-yellow)_28%,transparent)] bg-[var(--ds-yellow-bg)] px-3.5 py-2.5 text-xs text-[var(--ds-text-primary)]">
                                    <span className="min-w-0 flex-1">{__('This agent is currently a draft. Activate it so employees can launch it in 1 click.')}</span>
                                    <Button
                                        type="button"
                                        size="xs"
                                        variant="outline"
                                        disabled={activating}
                                        data-testid="agent-share-activate-btn"
                                        onClick={activateDirectly}
                                        className="shrink-0 whitespace-nowrap"
                                    >
                                        {activating && <Loader2 className="size-3 animate-spin" />}
                                        {__('Activate now')}
                                    </Button>
                                </div>
                            )}

                            <div className="flex items-center justify-between gap-4 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/50 px-3.5 py-2.5">
                                <div className="grid gap-0.5">
                                    <span className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Share in employee space')}</span>
                                    <span className="text-xs text-[var(--ds-text-muted)]">{__('Appears in Live agents with 1-click launch (no sign-up form).')}</span>
                                </div>
                                <Switch
                                    checked={showInCatalogue}
                                    onCheckedChange={(checked) => {
                                        setShowInCatalogue(checked);
                                        if (checked && rules.length === 0) {
                                            setRules([{ grantee_type: 'workspace', grantee_id: null }]);
                                        }
                                    }}
                                    data-testid="agent-share-internal-switch"
                                />
                            </div>

                            {showInCatalogue && (
                                <>
                                    <div className="grid gap-2">
                                        <Label>{__('Who can access this agent?')}</Label>
                                        <div className="flex flex-wrap items-center gap-2 sm:flex-nowrap">
                                            <Select
                                                className="h-9 w-full sm:w-44"
                                                value={granteeType}
                                                onValueChange={(v) => { setGranteeType(v); setGranteeId(''); }}
                                                options={typeOptions}
                                                aria-label={__('Audience type')}
                                            />
                                            {granteeType !== 'workspace' && (
                                                <Select
                                                    className="h-9 min-w-0 flex-1"
                                                    value={granteeId}
                                                    onValueChange={setGranteeId}
                                                    options={targetOptions}
                                                    placeholder={__('Select…')}
                                                    aria-label={__('Target')}
                                                />
                                            )}
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                onClick={addRule}
                                                disabled={granteeType !== 'workspace' && !granteeId}
                                                data-testid="agent-share-add-rule"
                                                className="shrink-0 whitespace-nowrap"
                                            >
                                                <Plus className="size-4" />
                                                <span>{__('Add')}</span>
                                            </Button>
                                        </div>
                                    </div>

                                    {rules.length === 0 ? (
                                        <p className="rounded-xl border border-[var(--ds-border)] px-4 py-5 text-center text-xs text-[var(--ds-text-muted)]">
                                            {__('Add the whole organization, a @role, a team, or specific members above.')}
                                        </p>
                                    ) : (
                                        <ul className="divide-y divide-[var(--ds-border-divider)] rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)]" data-testid="agent-share-rules-list">
                                            {rules.map((raw) => {
                                                const r = hydrateRule(raw);
                                                const st = r.grantee_type === 'role' ? roleColorStyle(r.color) : null;
                                                return (
                                                    <li key={`${r.grantee_type}:${r.grantee_id || 'all'}`} className="flex items-center gap-2.5 px-3.5 py-2.5">
                                                        {r.grantee_type === 'workspace' && <Globe className="size-4 shrink-0 text-[var(--ds-text-muted)]" />}
                                                        {r.grantee_type === 'team' && <UsersRound className="size-4 shrink-0 text-[var(--ds-text-muted)]" />}
                                                        {r.grantee_type === 'user' && <Users className="size-4 shrink-0 text-[var(--ds-text-muted)]" />}
                                                        {r.grantee_type === 'role' && <span className={cn('size-2.5 shrink-0 rounded-full', st.dot)} />}
                                                        <div className="min-w-0 flex-1">
                                                            <div className="truncate text-sm font-medium text-[var(--ds-text-primary)]">{r.label}</div>
                                                            {r.subtitle && <div className="truncate text-xs text-[var(--ds-text-muted)]">{r.subtitle}</div>}
                                                        </div>
                                                        <IconButton
                                                            size="sm"
                                                            label={__('Remove')}
                                                            onClick={() => setRules((prev) => prev.filter((it) => it !== raw))}
                                                        >
                                                            <Trash2 />
                                                        </IconButton>
                                                    </li>
                                                );
                                            })}
                                        </ul>
                                    )}
                                </>
                            )}
                        </>
                    ) : (
                        <div className="grid gap-4">
                            <div className="flex items-center justify-between gap-4 rounded-xl border border-[var(--ds-border)] bg-[var(--ds-fill-ghost-hover)]/50 px-3.5 py-2.5">
                                <div className="grid gap-0.5">
                                    <span className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Enable external public link')}</span>
                                    <span className="text-xs text-[var(--ds-text-muted)]">{__('Allows prospects or external visitors to open this agent via its public URL.')}</span>
                                </div>
                                <Switch
                                    checked={publicEnabled}
                                    onCheckedChange={setPublicEnabled}
                                    data-testid="agent-share-public-switch"
                                />
                            </div>
                            {publicEnabled && webinar.public_url && (
                                <div className="flex items-center gap-2">
                                    <Input readOnly value={webinar.public_url} className="font-mono text-xs" />
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        className="shrink-0 whitespace-nowrap"
                                        onClick={() => {
                                            navigator.clipboard?.writeText(webinar.public_url).then(() => toast.success(__('Link copied.'))).catch(() => {});
                                        }}
                                    >
                                        <Copy className="size-3.5" />{__('Copy')}
                                    </Button>
                                    {isActive && webinar.public_path && (
                                        <Button type="button" size="sm" variant="outline" asChild className="shrink-0 whitespace-nowrap">
                                            <a href={webinar.public_path} target="_blank" rel="noopener noreferrer">
                                                <ExternalLink className="size-3.5" />{__('Open')}
                                            </a>
                                        </Button>
                                    )}
                                </div>
                            )}
                        </div>
                    )}

                    <div className="flex flex-wrap items-center justify-between gap-2 pt-1">
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            onClick={() => {
                                navigator.clipboard?.writeText(internalUrl).then(() => toast.success(__('Internal link copied.'))).catch(() => {});
                            }}
                            className="gap-1.5 whitespace-nowrap text-xs text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]"
                        >
                            <Link2 className="size-3.5" />
                            <span>{__('Copy internal link')}</span>
                        </Button>
                        <div className="flex items-center gap-2">
                            <Button type="button" variant="outline" onClick={() => onOpenChange(false)}>{__('Cancel')}</Button>
                            <Button type="submit" disabled={saving} data-testid="agent-share-save-btn">
                                {saving && <Loader2 className="size-4 animate-spin" />}
                                {!isActive && showInCatalogue ? __('Activate & share') : __('Save sharing')}
                            </Button>
                        </div>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Create unified Live Agent modal (Sales Demo / Onboarding / Webinar). */
function CreateDemoAgentDialog({ workspace, onCreated, open: controlledOpen, onOpenChange: controlledOnOpenChange, showTrigger = true }) {
    const [uncontrolledOpen, setUncontrolledOpen] = useState(false);
    const open = controlledOpen !== undefined ? controlledOpen : uncontrolledOpen;
    const setOpen = controlledOnOpenChange ?? setUncontrolledOpen;
    const [agentMode, setAgentMode] = useState('sales');
    const [title, setTitle] = useState('');
    const [agentName, setAgentName] = useState('Aria');
    const [agentNameTouched, setAgentNameTouched] = useState(false);
    const [language, setLanguage] = useState('fr');
    const [productUrl, setProductUrl] = useState('');
    const [voice, setVoice] = useState('brise');
    const [durationMin, setDurationMin] = useState('15');
    const [busy, setBusy] = useState(false);

    const modes = AGENT_MODE_META();
    const currentMode = modes[agentMode] || modes.sales;

    const selectMode = (nextMode) => {
        setAgentMode(nextMode);
        if (!agentNameTouched) {
            setAgentName(modes[nextMode]?.defaultAgent || 'Aria');
        }
        if (nextMode === 'webinar') {
            setDurationMin('30');
        } else if (nextMode === 'onboarding') {
            setDurationMin('10');
        } else {
            setDurationMin('15');
        }
    };

    const submit = async (e) => {
        e.preventDefault();
        if (!title.trim()) {
            return;
        }
        setBusy(true);
        try {
            const cleanTitle = title.trim();
            const cleanAgent = agentName.trim() || currentMode.defaultAgent;
            const cleanUrl = productUrl.trim() || null;
            const res = await api('POST', `/api/workspaces/${workspace.id}/webinars`, {
                title: cleanTitle,
                subtitle: '',
                agent_mode: agentMode,
                stage_type: currentMode.defaultStage,
                visibility: currentMode.defaultVisibility,
                schedule_mode: currentMode.defaultSchedule,
                demo_mode: 'live_demo',
                duration_min: Number(durationMin) || 15,
                voice,
                agent_name: cleanAgent,
                language,
                product_url: cleanUrl,
                live_demo_config: cleanUrl ? { target_url: cleanUrl, allow_improvisation: true } : null,
                demo_plan: '',
                slides: [],
            });
            setOpen(false);
            setTitle('');
            setProductUrl('');
            setAgentNameTouched(false);
            toast.success(__('Live agent created.'));
            onCreated?.(res.data);
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            {showTrigger && (
                <DialogTrigger asChild>
                    <Button data-testid="new-webinar-btn"><Plus className="size-4" />{__('New live agent')}</Button>
                </DialogTrigger>
            )}
            <DialogContent
                title={__('New live AI agent')}
                description={__('Choose the mode your agent will run. Every mode shares your knowledge base, voice engine and integrations.')}
                className="sm:max-w-xl"
            >
                <form className="grid gap-4 py-2" onSubmit={submit}>
                    {/* 3-card Mode Picker */}
                    <div className="grid gap-2">
                        <Label>{__('Agent mode')}</Label>
                        <div className="grid gap-2 sm:grid-cols-3" role="radiogroup" aria-label={__('Agent mode')} data-testid="create-agent-mode-picker">
                            {Object.values(modes).map((m) => {
                                const Icon = m.icon;
                                const active = agentMode === m.id;
                                return (
                                    <button
                                        key={m.id}
                                        type="button"
                                        role="radio"
                                        aria-checked={active}
                                        onClick={() => selectMode(m.id)}
                                        data-testid={`create-mode-${m.id}`}
                                        className={cn(
                                            'flex flex-col items-start gap-2 rounded-xl border p-3 text-left transition-all',
                                            active
                                                ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/8 ring-1 ring-[var(--ds-brand)]/25'
                                                : 'border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] hover:border-[var(--ds-border)] hover:bg-[var(--ds-fill-ghost-hover)]/40',
                                        )}
                                    >
                                        <span className={cn('grid size-8 place-items-center rounded-lg', active ? 'bg-[var(--ds-brand)] text-[var(--ds-on-brand)]' : 'bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-secondary)]')}>
                                            <Icon className="size-4" />
                                        </span>
                                        <div className="grid gap-0.5">
                                            <p className="text-xs font-semibold text-[var(--ds-text-primary)]">{m.label}</p>
                                            <p className="text-[12px] leading-snug text-[var(--ds-text-muted)]">{m.description}</p>
                                        </div>
                                    </button>
                                );
                            })}
                        </div>
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="da-new-title">{__('Title')}</Label>
                        <Input
                            id="da-new-title"
                            value={title}
                            onChange={(e) => setTitle(e.target.value)}
                            placeholder={currentMode.titlePlaceholder}
                            maxLength={160}
                            required
                            autoFocus
                        />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="da-new-url">{currentMode.urlLabel}</Label>
                        <Input
                            id="da-new-url"
                            value={productUrl}
                            onChange={(e) => setProductUrl(e.target.value)}
                            placeholder={currentMode.urlPlaceholder}
                            maxLength={500}
                        />
                    </div>

                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="da-new-agent">{__('Agent first name')}</Label>
                            <Input
                                id="da-new-agent"
                                value={agentName}
                                onChange={(e) => {
                                    setAgentNameTouched(true);
                                    setAgentName(e.target.value);
                                }}
                                placeholder={currentMode.defaultAgent}
                                maxLength={80}
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label>{__('Primary language')}</Label>
                            <Select value={language} onValueChange={setLanguage} options={LANGUAGE_OPTIONS()} />
                        </div>
                    </div>

                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label>{__('Voice')}</Label>
                            <Select value={voice} onValueChange={setVoice} options={VOICE_OPTIONS()} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="da-new-dur">{__('Target duration (min)')}</Label>
                            <Select
                                id="da-new-dur"
                                value={durationMin}
                                onValueChange={setDurationMin}
                                options={webinarDurationOptions({ current: durationMin })}
                            />
                        </div>
                    </div>
                    <div className="flex justify-end gap-2 pt-2">
                        <Button type="button" variant="outline" onClick={() => setOpen(false)}>{__('Cancel')}</Button>
                        <Button type="submit" busy={busy} data-testid="create-agent-submit-btn">{__('Create agent')}</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Dashboard of unified company Live Agents (Sales Demo · Onboarding · Webinar). */
export function Webinars() {
    const { role, workspace } = useSession();
    const navigate = useNavigate();
    const [modeFilter, setModeFilter] = useState('all');
    const [createOpen, setCreateOpen] = useState(false);
    const [viewMode, setViewMode] = useState('grid');
    const tools = useListTools({ placeholder: 'Rechercher un agent', testId: 'webinars-tools' });
    const [deleteTarget, setDeleteTarget] = useState(null);
    const [shareTarget, setShareTarget] = useState(null);
    const [deleting, setDeleting] = useState(false);
    const [ctxMenu, setCtxMenu] = useState(null);
    const allowed = canSeeTeams(role);
    const { data, error, loading, reload } = useResource(
        () => (allowed ? api('GET', `/api/workspaces/${workspace.id}/webinars`) : null),
        `webinars-${workspace.id}-${allowed ? '1' : '0'}`,
    );

    const handleDeleteWebinar = async () => {
        if (!deleteTarget || deleting) return;
        setDeleting(true);
        try {
            await api('DELETE', `/api/workspaces/${workspace.id}/webinars/${deleteTarget.id}`);
            toast.success(__('Demo agent deleted.'));
            setDeleteTarget(null);
            reload();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setDeleting(false);
        }
    };

    if (!canSeeTeams(role)) {
        return <><PageHeader title={__('Live agents')} /><Forbidden /></>;
    }

    const list = data?.data ?? [];
    const statuses = STATUS_META();
    const modes = AGENT_MODE_META();
    const filteredList = tools.apply(modeFilter === 'all'
        ? list
        : list.filter((w) => (w.agent_mode || 'sales') === modeFilter));

    const activeCount = list.filter((w) => isActiveAgentStatus(w.status)).length;
    const totalDemos = list.reduce((s, w) => s + (Number(w.attendees_count) || 0), 0);
    const totalHot = list.reduce((s, w) => s + (Number(w.hot_leads_count) || 0), 0);
    const scoredAgents = list.filter((w) => w.avg_score !== null && w.avg_score !== undefined);
    const globalAvgScore = scoredAgents.length > 0
        ? Math.round(scoredAgents.reduce((s, w) => s + Number(w.avg_score), 0) / scoredAgents.length)
        : null;

    const duplicate = async (wid) => {
        try {
            const res = await api('POST', `/api/workspaces/${workspace.id}/webinars/${wid}/duplicate`);
            toast.success(__('Agent duplicated.'));
            navigate(`/app/webinars/${res.data.id}`);
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    const modeTabs = [
        { key: 'all', label: __('All'), count: list.length, testId: 'filter-mode-all' },
        ...Object.values(modes).map((m) => ({
            key: m.id,
            label: m.label,
            count: list.filter((w) => (w.agent_mode || 'sales') === m.id).length,
            testId: `filter-mode-${m.id}`,
        })),
    ];

    const renderAgentMenu = (w, triggerClassName = '') => {
        const isOnboarding = (w.agent_mode || 'sales') === 'onboarding';
        const isWebinarMode = (w.agent_mode || 'sales') === 'webinar';
        const isInternalOnly = w.visibility === 'workspace';
        const isLive = w.status === 'live' || w.status === 'scheduled';
        return (
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <IconButton size="xs" label={__('Actions')} className={triggerClassName}>
                        <MoreHorizontal />
                    </IconButton>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" className="w-auto min-w-[13.5rem]">
                    <DropdownMenuItem asChild className="whitespace-nowrap">
                        <Link to={`/app/webinars/${w.id}/rehearsal`}>
                            <Play /><span>{__('Test live')}</span>
                        </Link>
                    </DropdownMenuItem>
                    <DropdownMenuItem asChild className="whitespace-nowrap">
                        <Link to={`/app/webinars/${w.id}`}>
                            <Settings /><span>{__('Configure')}</span>
                        </Link>
                    </DropdownMenuItem>
                    <DropdownMenuItem className="whitespace-nowrap" onSelect={() => setShareTarget(w)} data-testid={`webinar-list-share-${w.id}`}>
                        <Users /><span>{__('Share with team')}</span>
                    </DropdownMenuItem>
                    <DropdownMenuItem className="whitespace-nowrap" onSelect={() => duplicate(w.id)}>
                        <Copy /><span>{__('Duplicate')}</span>
                    </DropdownMenuItem>
                    {!isInternalOnly && w.public_url && (
                        <DropdownMenuItem
                            className="whitespace-nowrap"
                            onSelect={() => {
                                if (!isLive) {
                                    toast.warning(__('Link copied — activate this agent before sharing it.'));
                                } else {
                                    toast.success(__('Link copied.'));
                                }
                                navigator.clipboard?.writeText(w.public_url).catch(() => {});
                            }}
                        >
                            <Link2 /><span>{__('Copy public link')}</span>
                        </DropdownMenuItem>
                    )}
                    {!isInternalOnly && isLive && w.public_path && (
                        <DropdownMenuItem asChild className="whitespace-nowrap">
                            <a href={w.public_path} target="_blank" rel="noopener noreferrer">
                                <ExternalLink />
                                <span>
                                    {isOnboarding
                                        ? __('Open onboarding page')
                                        : isWebinarMode
                                            ? __('Open webinar page')
                                            : __('Open demo page')}
                                </span>
                            </a>
                        </DropdownMenuItem>
                    )}
                    <DropdownMenuSeparator />
                    <DropdownMenuItem
                        className="whitespace-nowrap text-[var(--ds-danger)] focus:text-[var(--ds-danger)]"
                        onSelect={() => setDeleteTarget(w)}
                        data-testid={`webinar-list-delete-${w.id}`}
                    >
                        <Trash2 /><span>{__('Delete')}</span>
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
        );
    };

    const renderAgentMenuPanel = (w, close) => {
        if (!w) return null;
        const isOnboarding = (w.agent_mode || 'sales') === 'onboarding';
        const isWebinarMode = (w.agent_mode || 'sales') === 'webinar';
        const isInternalOnly = w.visibility === 'workspace';
        const isLive = w.status === 'live' || w.status === 'scheduled';
        return (
            <MenuPanel minWidth={216}>
                <MenuRowItem
                    icon={Play}
                    label={__('Test live')}
                    onClick={() => {
                        close();
                        navigate(`/app/webinars/${w.id}/rehearsal`);
                    }}
                />
                <MenuRowItem
                    icon={Settings}
                    label={__('Configure')}
                    onClick={() => {
                        close();
                        navigate(`/app/webinars/${w.id}`);
                    }}
                />
                <MenuRowItem
                    icon={Users}
                    label={__('Share with team')}
                    data-testid={`webinar-list-share-${w.id}`}
                    onClick={() => {
                        close();
                        setShareTarget(w);
                    }}
                />
                <MenuRowItem
                    icon={Copy}
                    label={__('Duplicate')}
                    onClick={() => {
                        close();
                        duplicate(w.id);
                    }}
                />
                {!isInternalOnly && w.public_url && (
                    <MenuRowItem
                        icon={Link2}
                        label={__('Copy public link')}
                        onClick={() => {
                            close();
                            if (!isLive) {
                                toast.warning(__('Link copied — activate this agent before sharing it.'));
                            } else {
                                toast.success(__('Link copied.'));
                            }
                            navigator.clipboard?.writeText(w.public_url).catch(() => {});
                        }}
                    />
                )}
                {!isInternalOnly && isLive && w.public_path && (
                    <MenuRowItem
                        icon={ExternalLink}
                        label={
                            isOnboarding
                                ? __('Open onboarding page')
                                : isWebinarMode
                                    ? __('Open webinar page')
                                    : __('Open demo page')
                        }
                        onClick={() => {
                            close();
                            window.open(w.public_path, '_blank', 'noopener,noreferrer');
                        }}
                    />
                )}
                <MenuDivider />
                <MenuRowItem
                    icon={Trash2}
                    danger
                    label={__('Delete')}
                    data-testid={`webinar-list-delete-${w.id}`}
                    onClick={() => {
                        close();
                        setDeleteTarget(w);
                    }}
                />
            </MenuPanel>
        );
    };

    return (
        <div className="mx-auto grid w-full max-w-[1000px] min-w-0 grid-cols-1 gap-6 pb-10">
            <h1
                style={{ fontFamily: 'var(--font-editorial)' }}
                className="text-[26px] font-medium leading-tight tracking-[-0.02em] text-[var(--ds-text-primary)]"
            >
                {__('Live agents')}
            </h1>

            <ArtifactSubToolbar
                className="-mt-3"
                tabs={modeTabs}
                value={modeFilter}
                onChange={setModeFilter}
                ariaLabel={__('Filter by mode')}
                right={(
                    <div className="flex items-center gap-1" data-testid="webinars-header-actions">
                        <IconButton
                            size="xs"
                            label={viewMode === 'grid' ? __('List view') : __('Grid view')}
                            tooltip="bottom"
                            onClick={() => setViewMode((v) => (v === 'grid' ? 'list' : 'grid'))}
                            data-testid="webinars-view-toggle"
                        >
                            {viewMode === 'grid' ? <List /> : <LayoutGrid />}
                        </IconButton>
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button data-testid="webinars-new-menu"><Plus />{__('New live agent')}</Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="end" className="w-auto min-w-[13.5rem]">
                                <DropdownMenuItem
                                    className="whitespace-nowrap"
                                    data-testid="draft-webinar-agent-btn"
                                    onSelect={() => navigate('/app/chat', { state: { creationMode: 'webinar', draft: __('Prepare a live AI agent for: ') } })}
                                >
                                    <MessageCircle /><span>{__('Create with AI')}</span>
                                </DropdownMenuItem>
                                <DropdownMenuItem
                                    className="whitespace-nowrap"
                                    data-testid="new-webinar-btn"
                                    onSelect={() => setCreateOpen(true)}
                                >
                                    <Settings /><span>{__('Set up manually')}</span>
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </div>
                )}
            />

            <CreateDemoAgentDialog
                workspace={workspace}
                open={createOpen}
                onOpenChange={setCreateOpen}
                showTrigger={false}
                onCreated={(w) => navigate(`/app/webinars/${w.id}`)}
            />
            <ShareAgentDialog
                open={Boolean(shareTarget)}
                onOpenChange={(v) => { if (!v) setShareTarget(null); }}
                workspaceId={workspace.id}
                webinar={shareTarget}
                onSaved={() => reload()}
            />

            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}

            {data && list.length === 0 && (
                <EmptyState
                    icon={Radio}
                    title={__('No live agent yet')}
                    action={<CreateDemoAgentDialog workspace={workspace} onCreated={(w) => navigate(`/app/webinars/${w.id}`)} />}
                >
                    {__('Create your first live AI agent: sales demo, employee/SaaS onboarding or automated webinar.')}
                </EmptyState>
            )}

            {data && list.length > 0 && (
                <div className="grid min-w-0 gap-5" data-testid="webinars-mode-filter">
                    {/* Compact unified 4-column KPI bar */}
                    <div className="grid min-w-0 grid-cols-2 divide-y divide-[var(--ds-border-divider)] overflow-hidden rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] sm:grid-cols-4 sm:divide-x sm:divide-y-0">
                        <div className="min-w-0 px-4 py-3">
                            <p className="truncate text-xs text-[var(--ds-text-muted)]">{__('Active agents')}</p>
                            <p className="mt-0.5 text-lg font-semibold tabular-nums text-[var(--ds-text-primary)]">{activeCount}</p>
                        </div>
                        <div className="min-w-0 px-4 py-3">
                            <p className="truncate text-xs text-[var(--ds-text-muted)]">{__('Sessions run')}</p>
                            <p className="mt-0.5 text-lg font-semibold tabular-nums text-[var(--ds-text-primary)]">{totalDemos}</p>
                        </div>
                        <div className="min-w-0 px-4 py-3">
                            <p className="truncate text-xs text-[var(--ds-text-muted)]">{__('Validated / hot')}</p>
                            <p className="mt-0.5 text-lg font-semibold tabular-nums text-[var(--ds-text-primary)]">{totalHot}</p>
                        </div>
                        <div className="min-w-0 px-4 py-3">
                            <p className="truncate text-xs text-[var(--ds-text-muted)]">{__('Average score')}</p>
                            <p className="mt-0.5 text-lg font-semibold tabular-nums text-[var(--ds-text-primary)]">{globalAvgScore !== null ? `${globalAvgScore}/100` : '—'}</p>
                        </div>
                    </div>

                    {tools.tools(list.length)}
                    {filteredList.length === 0 && (
                        <div className="rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] px-6 py-14 text-center">
                            <p className="text-sm font-medium text-[var(--ds-text-primary)]">{tools.searching ? 'Aucun résultat pour cette recherche.' : __('No agent in this mode yet')}</p>
                            <p className="mt-1 text-xs text-[var(--ds-text-muted)]">
                                {__('Create your first live AI agent: sales demo, employee/SaaS onboarding or automated webinar.')}
                            </p>
                        </div>
                    )}

                    {filteredList.length > 0 && viewMode === 'grid' && (
                        <ul className="grid grid-cols-1 gap-x-5 gap-y-7 sm:grid-cols-2 lg:grid-cols-3" data-testid="webinars-grid">
                            {filteredList.map((w) => {
                                const st = statuses[w.status] ?? { label: w.status, variant: 'default' };
                                const mMeta = modeMetaOf(w.agent_mode || 'sales');
                                const ModeIcon = mMeta.icon;
                                const isOnboarding = (w.agent_mode || 'sales') === 'onboarding';
                                const isWebinarMode = (w.agent_mode || 'sales') === 'webinar';
                                const isLive = isActiveAgentStatus(w.status);
                                const wash = isOnboarding
                                    ? 'bg-[var(--ds-tint-aqua-tile)] text-[var(--ds-tint-aqua-fg)]'
                                    : isWebinarMode
                                        ? 'bg-[var(--ds-tint-violet-tile)] text-[var(--ds-tint-violet-fg)]'
                                        : 'bg-[var(--ds-tint-orange-tile)] text-[var(--ds-tint-orange-fg)]';
                                const countPill = isOnboarding
                                    ? __(':n learner(s)', { n: w.registrations_count })
                                    : isWebinarMode
                                        ? __(':n registrant(s)', { n: w.registrations_count })
                                        : __(':n lead(s)', { n: w.registrations_count });

                                return (
                                    <li key={w.id} className="min-w-0">
                                        <ArtifactCard
                                            variant="live"
                                            to={`/app/webinars/${w.id}`}
                                            title={w.title}
                                            bottomRightPill={countPill}
                                            statusDot={isLive ? 'success' : 'muted'}
                                            statusDotPulse={isLive}
                                            metaParts={[
                                                mMeta.shortLabel,
                                                st.label,
                                                w.agent_name || mMeta.defaultAgent,
                                                __(':min min', { min: w.duration_min }),
                                            ]}
                                            titleClamp={1}
                                            artwork={(
                                                <div className={cn('relative flex size-full flex-col items-center justify-center gap-2.5 overflow-hidden p-5 text-center', wash)}>
                                                    <span
                                                        aria-hidden="true"
                                                        className="pointer-events-none absolute inset-0 opacity-[0.08]"
                                                        style={{
                                                            backgroundImage: 'radial-gradient(circle at 22% 28%, currentColor 1px, transparent 1px), radial-gradient(circle at 78% 74%, currentColor 1px, transparent 1px)',
                                                            backgroundSize: '18px 18px',
                                                        }}
                                                    />
                                                    {/* Minimalist voice waveform / slide miniature */}
                                                    <div className="relative flex items-center gap-2 rounded-xl border border-[var(--ds-border-tile)] bg-[var(--ds-surface-2)] px-3.5 py-2">
                                                        <ModeIcon className="size-4 shrink-0" aria-hidden />
                                                        <span className="text-xs font-medium text-[var(--ds-text-primary)]">{w.agent_name || mMeta.defaultAgent}</span>
                                                        <span className="flex items-end gap-[2px] pl-1" aria-hidden>
                                                            {[8, 14, 10, 16, 7].map((h, idx) => (
                                                                <span
                                                                    key={idx}
                                                                    className="w-[2px] rounded-full bg-current opacity-65"
                                                                    style={{ height: `${h}px` }}
                                                                />
                                                            ))}
                                                        </span>
                                                    </div>
                                                    {w.subtitle && (
                                                        <p className="relative line-clamp-1 max-w-[85%] text-[12px] text-[var(--ds-text-secondary)]">
                                                            {w.subtitle}
                                                        </p>
                                                    )}
                                                </div>
                                            )}
                                            menuContent={(close) => renderAgentMenuPanel(w, close)}
                                        />
                                    </li>
                                );
                            })}
                        </ul>
                    )}

                    {filteredList.length > 0 && viewMode === 'list' && (
                        <div className="min-w-0 overflow-hidden rounded-2xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)]" data-testid="webinars-list">
                            <ul className="divide-y divide-[var(--ds-border-divider)]">
                                {filteredList.map((w) => {
                                    const st = statuses[w.status] ?? { label: w.status, variant: 'default' };
                                    const mMeta = modeMetaOf(w.agent_mode || 'sales');
                                    const ModeIcon = mMeta.icon;
                                    const isOnboarding = (w.agent_mode || 'sales') === 'onboarding';
                                    const isWebinarMode = (w.agent_mode || 'sales') === 'webinar';
                                    const isLive = isActiveAgentStatus(w.status);
                                    return (
                                        <li
                                            key={w.id}
                                            onContextMenu={(e) => setCtxMenu({ agent: w, anchor: createContextAnchor(e) })}
                                            className="group flex min-h-[54px] min-w-0 items-center justify-between gap-3 px-4 py-2.5 transition-colors hover:bg-[var(--ds-fill-ghost-hover)]/60"
                                        >
                                            <Link to={`/app/webinars/${w.id}`} className="flex min-w-0 flex-1 items-center gap-3 overflow-hidden">
                                                <span className="grid size-8 shrink-0 place-items-center rounded-lg bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-secondary)]" aria-hidden>
                                                    <ModeIcon className="size-4" />
                                                </span>
                                                <span className="grid min-w-0 flex-1 gap-0.5 overflow-hidden">
                                                    <span className="truncate text-[13.5px] font-medium text-[var(--ds-text-primary)] group-hover:text-[var(--ds-brand)]">
                                                        {w.title}
                                                    </span>
                                                    <span className="flex items-center gap-1.5 truncate text-[12px] text-[var(--ds-text-muted)]">
                                                        <span className={cn('size-1.5 shrink-0 rounded-full', isLive ? 'bg-[var(--ds-green)]' : 'bg-[var(--ds-text-muted)]/50')} aria-hidden />
                                                        <span className="truncate">
                                                            {[
                                                                mMeta.shortLabel,
                                                                st.label,
                                                                w.agent_name || mMeta.defaultAgent,
                                                                isOnboarding
                                                                    ? __(':n learner(s)', { n: w.registrations_count })
                                                                    : isWebinarMode
                                                                        ? __(':n registrant(s)', { n: w.registrations_count })
                                                                        : __(':n lead(s)', { n: w.registrations_count }),
                                                            ].join(' · ')}
                                                        </span>
                                                    </span>
                                                </span>
                                            </Link>

                                            <div className="flex shrink-0 items-center gap-1.5">
                                                <Button variant="ghost" size="sm" asChild>
                                                    <Link to={`/app/webinars/${w.id}/rehearsal`}>
                                                        <Play className="size-3.5" />{__('Test live')}
                                                    </Link>
                                                </Button>
                                                {renderAgentMenu(w)}
                                            </div>
                                        </li>
                                    );
                                })}
                            </ul>
                        </div>
                    )}
                </div>
            )}
            <AdaptiveContextMenu anchor={ctxMenu?.anchor || null} onClose={() => setCtxMenu(null)}>
                {renderAgentMenuPanel(ctxMenu?.agent || null, () => setCtxMenu(null))}
            </AdaptiveContextMenu>
            <Dialog open={Boolean(deleteTarget)} onOpenChange={(v) => !v && setDeleteTarget(null)}>
                <DialogContent
                    title={__('Delete this live agent?')}
                    description={__('Its configuration, sessions, transcripts and analytics will be permanently deleted.')}
                    className="max-w-md"
                >
                    <div className="flex flex-col-reverse gap-2 pt-1 sm:flex-row sm:justify-end">
                        <Button type="button" variant="outline" disabled={deleting} onClick={() => setDeleteTarget(null)}>
                            {__('Cancel')}
                        </Button>
                        <Button type="button" variant="destructive" busy={deleting} onClick={handleDeleteWebinar} data-testid="webinar-list-delete-confirm">
                            {!deleting && <Trash2 />}
                            {__('Delete')}
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>
        </div>
    );
}

/** Detailed Lead / Learner Card modal with AI score, structured summary, answers, steps & transcript. */
function LeadDetailDialog({ lead, open, onOpenChange, hotThreshold, isOnboarding = false }) {
    if (!lead) return null;
    const summary = lead.ai_summary || null;
    const breakdown = summary?.fit_breakdown || null;
    const answers = Object.entries(lead.qualification_answers || {});
    const completedSteps = Array.isArray(lead.completed_steps) ? lead.completed_steps : [];
    const links = Array.isArray(lead.shared_links) ? lead.shared_links : [];
    const turns = (lead.turns || []).filter((t) => t.kind === 'participant_q' || t.kind === 'presenter_a');
    const fullName = [lead.first_name, lead.last_name].filter(Boolean).join(' ') || lead.email;

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent
                title={fullName}
                description={`${lead.email}${lead.company_name ? ` · ${lead.company_name}` : ''}`}
                className="sm:max-w-2xl"
            >
                <div className="subtle-scroll grid max-h-[72vh] gap-5 overflow-y-auto overscroll-contain pr-1">
                    {/* Score & Metadata Banner */}
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/60 p-4">
                        <div className="flex flex-wrap items-center gap-2">
                            {tierBadge(lead.qualification_tier, lead.qualification_score, isOnboarding)}
                            {!isOnboarding && summary?.urgency && (
                                <Badge variant="outline">{__('Urgency')}: {summary.urgency}</Badge>
                            )}
                            {!isOnboarding && summary?.buying_intent && (
                                <Badge variant="outline">{__('Intent')}: {summary.buying_intent}</Badge>
                            )}
                        </div>
                        <div className="text-xs text-[var(--ds-text-secondary)] tabular-nums">
                            {lead.duration_sec > 0
                                ? __(':min min session', { min: Math.max(1, Math.round(lead.duration_sec / 60)) })
                                : (lead.attended_at ? __('Session started') : __('Registered only'))}
                            {lead.registered_at ? ` · ${dateTimeOf(lead.registered_at)}` : ''}
                        </div>
                    </div>

                    {/* Completed Onboarding Steps */}
                    {isOnboarding && completedSteps.length > 0 && (
                        <div className="grid gap-2">
                            <h3 className="text-sm font-semibold text-[var(--ds-text-primary)]">{__('Onboarding steps')}</h3>
                            <div className="flex flex-wrap gap-1.5">
                                {completedSteps.map((st, idx) => (
                                    <Badge
                                        key={`${st.step_id || idx}`}
                                        variant={st.status === 'completed' ? 'success' : st.status === 'waiting_user' ? 'warning' : 'outline'}
                                    >
                                        {st.status === 'completed' ? '✓ ' : ''}{st.title || st.step_id}
                                    </Badge>
                                ))}
                            </div>
                        </div>
                    )}

                    {/* AI Executive Summary */}
                    <div className="grid gap-3">
                        <h3 className="text-sm font-semibold text-[var(--ds-text-primary)]">
                            {isOnboarding ? __('AI learner summary') : __('AI lead summary')}
                        </h3>
                        {summary ? (
                            <div className="grid gap-3 rounded-xl border border-[var(--ds-border-divider)] p-4 text-sm">
                                {summary.overview && (
                                    <p className="leading-relaxed text-[var(--ds-text-primary)]">{summary.overview}</p>
                                )}
                                {summary.use_case && (
                                    <div className="grid gap-1">
                                        <p className="text-xs font-medium text-[var(--ds-text-muted)]">{isOnboarding ? __('Goal') : __('Use case')}</p>
                                        <p className="text-[var(--ds-text-secondary)]">{summary.use_case}</p>
                                    </div>
                                )}
                                {summary.pain_points?.length > 0 && (
                                    <div className="grid gap-1">
                                        <p className="text-xs font-medium text-[var(--ds-text-muted)]">{isOnboarding ? __('Friction points') : __('Pain points')}</p>
                                        <ul className="list-disc space-y-1 pl-4 text-[var(--ds-text-secondary)]">
                                            {summary.pain_points.map((p, i) => <li key={i}>{p}</li>)}
                                        </ul>
                                    </div>
                                )}
                                {summary.objections?.length > 0 && (
                                    <div className="grid gap-1">
                                        <p className="text-xs font-medium text-[var(--ds-text-muted)]">{isOnboarding ? __('Open questions') : __('Objections expressed')}</p>
                                        <ul className="list-disc space-y-1 pl-4 text-[var(--ds-text-secondary)]">
                                            {summary.objections.map((o, i) => <li key={i}>{o}</li>)}
                                        </ul>
                                    </div>
                                )}
                                {summary.next_steps?.length > 0 && (
                                    <div className="grid gap-1">
                                        <p className="text-xs font-medium text-[var(--ds-text-muted)]">{__('Recommended next steps')}</p>
                                        <ul className="list-disc space-y-1 pl-4 text-[var(--ds-text-primary)]">
                                            {summary.next_steps.map((s, i) => <li key={i}>{s}</li>)}
                                        </ul>
                                    </div>
                                )}
                                {breakdown && (
                                    <div className="grid gap-2 border-t border-[var(--ds-border-divider)] pt-3 sm:grid-cols-2">
                                        {(isOnboarding ? [
                                            ['product_fit', __('Comprehension')],
                                            ['budget', __('Steps completed')],
                                            ['urgency', __('Autonomy')],
                                            ['intent', __('Engagement')],
                                        ] : [
                                            ['product_fit', __('Product fit')],
                                            ['budget', __('Budget')],
                                            ['urgency', __('Urgency')],
                                            ['intent', __('Buying intent')],
                                        ]).map(([k, lbl]) => {
                                            const val = Math.min(25, Math.max(0, Number(breakdown[k]) || 0));
                                            return (
                                                <div key={k} className="grid gap-1 text-xs">
                                                    <div className="flex justify-between text-[var(--ds-text-secondary)]">
                                                        <span>{lbl}</span>
                                                        <span className="tabular-nums font-medium">{val}/25</span>
                                                    </div>
                                                    <div className="h-1.5 overflow-hidden rounded-full bg-[var(--ds-fill-nav-active)]">
                                                        <div className="h-full rounded-full bg-[var(--ds-brand)]" style={{ width: `${(val / 25) * 100}%` }} />
                                                    </div>
                                                </div>
                                            );
                                        })}
                                    </div>
                                )}
                            </div>
                        ) : (
                            <p className="rounded-xl border border-[var(--ds-border-divider)] p-4 text-sm text-[var(--ds-text-secondary)]">
                                {__('The AI score and summary are generated automatically as soon as the prospect concludes their live demo (threshold for hot leads: :n/100).', { n: hotThreshold })}
                            </p>
                        )}
                    </div>

                    {/* Qualification Answers */}
                    {answers.length > 0 && (
                        <div className="grid gap-2">
                            <h3 className="text-sm font-semibold text-[var(--ds-text-primary)]">{__('Qualification answers')}</h3>
                            <div className="grid gap-2 sm:grid-cols-2">
                                {answers.map(([k, v]) => (
                                    <div key={k} className="rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-3">
                                        <p className="font-mono text-[12px] text-[var(--ds-text-muted)]">{k}</p>
                                        <p className="mt-1 text-sm text-[var(--ds-text-primary)]">{String(v)}</p>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}

                    {/* Shared & Opened Smart Links */}
                    {links.length > 0 && (
                        <div className="grid gap-2">
                            <h3 className="text-sm font-semibold text-[var(--ds-text-primary)]">{__('Smart links')}</h3>
                            <div className="grid gap-2">
                                {links.map((lk, idx) => (
                                    <div key={idx} className="flex items-center justify-between gap-2 rounded-lg border border-[var(--ds-border-divider)] p-3 text-sm">
                                        <div className="min-w-0">
                                            <p className="font-medium text-[var(--ds-text-primary)]">{lk.label}</p>
                                            <p className="truncate text-xs text-[var(--ds-text-muted)]">{lk.url}</p>
                                        </div>
                                        <Badge variant={lk.opened_at ? 'success' : 'outline'}>
                                            {lk.opened_at ? __('Opened') : __('Link shared')}
                                        </Badge>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}

                    {/* Full Conversation Transcript */}
                    <div className="grid gap-2">
                        <h3 className="text-sm font-semibold text-[var(--ds-text-primary)]">{__('Conversation transcript')} ({turns.length})</h3>
                        {turns.length === 0 ? (
                            <p className="text-sm text-[var(--ds-text-secondary)]">{__('No spoken or written exchange recorded for this lead yet.')}</p>
                        ) : (
                            <div className="grid gap-2 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/30 p-3.5">
                                {turns.map((t, idx) => {
                                    const isUser = t.kind === 'participant_q';
                                    return (
                                        <div key={idx} className={cn('flex', isUser ? 'justify-end' : 'justify-start')}>
                                            <div className={cn(
                                                'max-w-[85%] rounded-xl px-3 py-2 text-xs leading-relaxed',
                                                isUser ? 'bg-[var(--ds-brand)] text-[var(--ds-on-brand)]' : 'bg-[var(--ds-surface-1)] border border-[var(--ds-border-divider)] text-[var(--ds-text-primary)]',
                                            )}>
                                                <p className="mb-0.5 text-[12px] font-semibold opacity-70">{t.author_name || (isUser ? fullName : 'Agent')}</p>
                                                <p className="whitespace-pre-line">{t.content}</p>
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        )}
                    </div>
                </div>
            </DialogContent>
        </Dialog>
    );
}

/** Leads & Insights panel: Demo Funnel bars, Score Mix, Qualified Lead Cards & CSV export. */
function DemoInsightsPanel({ workspace, webinar, onUpdated }) {
    const [publishingReplay, setPublishingReplay] = useState(false);
    const [exportingCsv, setExportingCsv] = useState(false);
    const [tierFilter, setTierFilter] = useState('all');
    const [selectedLead, setSelectedLead] = useState(null);

    const { data, error, loading, reload } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/webinars/${webinar.id}/analytics`),
        `webinar-analytics-${workspace.id}-${webinar.id}-${webinar.updated_at}`,
    );

    const isOnboarding = (webinar?.agent_mode || 'sales') === 'onboarding';
    const isWebinar = (webinar?.agent_mode || 'sales') === 'webinar';
    const report = data?.data && typeof data.data === 'object' ? data.data : null;
    const topObjections = Array.isArray(report?.top_objections) ? report.top_objections : [];
    const topQuestions = Array.isArray(report?.top_questions) ? report.top_questions : [];
    const stepDropoff = Array.isArray(report?.step_dropoff) ? report.step_dropoff : [];
    const slideRetention = Array.isArray(report?.slide_retention) ? report.slide_retention : [];
    const webinarQuestions = Array.isArray(report?.webinar_questions) ? report.webinar_questions : [];
    const metrics = {
        registrations: webinar?.registrations_count ?? 0,
        attendees: webinar?.attendees_count ?? 0,
        visit_to_demo_rate: 0,
        hot_leads: 0,
        engaged_demos: 0,
        links_opened: 0,
        avg_duration_min: 0,
        avg_score: null,
        ...(report?.metrics && typeof report.metrics === 'object' ? report.metrics : {}),
    };
    const funnel = {
        page_visits: 0,
        form_started: 0,
        leads_captured: 0,
        demos: 0,
        engaged_demos: 0,
        links_shared: 0,
        links_opened: 0,
        ...(report?.funnel && typeof report.funnel === 'object' ? report.funnel : {}),
    };
    const scoreMix = {
        hot: 0,
        warm: 0,
        cold: 0,
        unscored: 0,
        scored: 0,
        avg_score: null,
        hot_threshold: webinar?.hot_score_threshold ?? 70,
        ...(report?.score_mix && typeof report.score_mix === 'object' ? report.score_mix : {}),
    };

    const funnelSteps = (isOnboarding
        ? [
            { key: 'leads_captured', label: __('Learners enrolled'), hint: __('Launched from Catalogue, course or link'), count: funnel.leads_captured },
            { key: 'demos', label: __('Sessions started'), hint: __('Joined the live onboarding instructor'), count: funnel.demos },
            { key: 'engaged_demos', label: __('Engaged sessions'), hint: __('2+ minutes or active Q&A'), count: funnel.engaged_demos },
            { key: 'links_shared', label: __('Resources shared'), hint: __('Sent by the instructor during the session'), count: funnel.links_shared },
            { key: 'links_opened', label: __('Resources opened'), hint: __('Clicked by the learner'), count: funnel.links_opened },
        ]
        : isWebinar
            ? [
                { key: 'page_visits', label: __('Page visits'), hint: __('Webinar registration page viewed'), count: funnel.page_visits },
                { key: 'leads_captured', label: __('Registrants'), hint: __('Seat reserved'), count: funnel.leads_captured },
                { key: 'demos', label: __('Attendees'), hint: __('Joined the live webinar room'), count: funnel.demos },
                { key: 'stayed_for_qa', label: __('Stayed for Q&A'), hint: __('Present during the live Q&A block'), count: funnel.stayed_for_qa ?? metrics.stayed_for_qa ?? 0 },
                { key: 'links_opened', label: __('CTA & links clicked'), hint: __('Clicked final CTA or shared link'), count: funnel.links_opened },
            ]
            : [
                { key: 'page_visits', label: __('Page visits'), hint: __('Demo page or embed opened'), count: funnel.page_visits },
                { key: 'form_started', label: __('Form started'), hint: __('Visitor began entering details'), count: funnel.form_started },
                { key: 'leads_captured', label: __('Leads captured'), hint: __('Form submitted'), count: funnel.leads_captured },
                { key: 'demos', label: __('Demos'), hint: __('Joined the live AI agent'), count: funnel.demos },
                { key: 'engaged_demos', label: __('Engaged demos'), hint: __('2+ minutes or active Q&A'), count: funnel.engaged_demos },
                { key: 'links_shared', label: __('Smart links shared'), hint: __('Sent by the agent during the call'), count: funnel.links_shared },
                { key: 'links_opened', label: __('Smart links opened'), hint: __('Clicked by the prospect'), count: funnel.links_opened },
            ]).map((s) => ({ ...s, count: Number(s.count) || 0 }));
    const maxFunnel = Math.max(1, ...funnelSteps.map((s) => s.count));

    const registrants = Array.isArray(report?.registrants) ? report.registrants : [];
    const filteredLeads = registrants.filter((r) => {
        if (tierFilter === 'all') return true;
        return r.qualification_tier === tierFilter;
    });

    const publishReplay = async () => {
        setPublishingReplay(true);
        try {
            await api('POST', `/api/workspaces/${workspace.id}/webinars/${webinar.id}/replay`);
            toast.success(__('Chaptered replay & Q&A summary published.'));
            await onUpdated?.();
            await reload();
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setPublishingReplay(false);
        }
    };

    const downloadCsv = async () => {
        setExportingCsv(true);
        try {
            const response = await fetch(`/api/workspaces/${workspace.id}/webinars/${webinar.id}/registrants.csv`, {
                credentials: 'same-origin',
                headers: requestHeaders({}, false),
            });
            if (!response.ok) {
                throw new Error(__('CSV export failed.'));
            }
            const blob = await response.blob();
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `${webinar.slug || 'demo'}-leads.csv`;
            document.body.appendChild(a);
            a.click();
            a.remove();
            URL.revokeObjectURL(url);
            toast.success(__('Leads CSV downloaded.'));
        } catch (err) {
            toast.error(err.message || __('CSV export failed.'));
        } finally {
            setExportingCsv(false);
        }
    };

    return (
        <div className="grid gap-4" data-testid="webinar-analytics">
            {loading && !report && <Loading />}
            {error && <LoadError error={error} retry={reload} />}

            {/* Top 4 Insight KPI Cards */}
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                {isOnboarding ? (
                    <>
                        <Card className="p-4">
                            <p className="text-xs text-[var(--ds-text-secondary)]">{__('Activation rate')}</p>
                            <p className="mt-1 text-2xl font-semibold tabular-nums">{metrics.activation_rate ?? 0}%</p>
                            <p className="mt-0.5 text-xs text-[var(--ds-text-muted)]">{__(':n activated out of :total', { n: metrics.activated_count ?? 0, total: metrics.attendees ?? 0 })}</p>
                        </Card>
                        <Card className="p-4">
                            <p className="text-xs text-[var(--ds-text-secondary)]">{__('Learners guided')}</p>
                            <p className="mt-1 text-2xl font-semibold tabular-nums">{metrics.attendees ?? 0}</p>
                            <p className="mt-0.5 text-xs text-[var(--ds-text-muted)]">{__('Average score: :score', { score: metrics.avg_score !== null ? `${metrics.avg_score}/100` : '—' })}</p>
                        </Card>
                        <Card className="p-4">
                            <p className="text-xs text-[var(--ds-text-secondary)]">{__('Engaged sessions')}</p>
                            <p className="mt-1 text-2xl font-semibold tabular-nums">{metrics.engaged_demos ?? 0}</p>
                            <p className="mt-0.5 text-xs text-[var(--ds-text-muted)]">{__('Avg. duration: :min min', { min: metrics.avg_duration_min })}</p>
                        </Card>
                        <Card className="p-4">
                            <p className="text-xs text-[var(--ds-text-secondary)]">{__('Questions asked')}</p>
                            <p className="mt-1 text-2xl font-semibold tabular-nums">{metrics.questions_count ?? 0}</p>
                            <p className="mt-0.5 text-xs text-[var(--ds-text-muted)]">{__('Answered live from KB')}</p>
                        </Card>
                    </>
                ) : isWebinar ? (
                    <>
                        <Card className="p-4">
                            <p className="text-xs text-[var(--ds-text-secondary)]">{__('Registrants')}</p>
                            <p className="mt-1 text-2xl font-semibold tabular-nums">{metrics.registrations ?? 0}</p>
                            <p className="mt-0.5 text-xs text-[var(--ds-text-muted)]">{__(':n attended (:rate%)', { n: metrics.attendees ?? 0, rate: metrics.show_up_rate ?? 0 })}</p>
                        </Card>
                        <Card className="p-4">
                            <p className="text-xs text-[var(--ds-text-secondary)]">{__('Stayed for Q&A')}</p>
                            <p className="mt-1 text-2xl font-semibold tabular-nums">{metrics.stayed_for_qa ?? 0}</p>
                            <p className="mt-0.5 text-xs text-[var(--ds-text-muted)]">{__(':rate% of live attendees', { rate: metrics.qa_retention_rate ?? 0 })}</p>
                        </Card>
                        <Card className="p-4">
                            <p className="text-xs text-[var(--ds-text-secondary)]">{__('Live Q&A questions')}</p>
                            <p className="mt-1 text-2xl font-semibold tabular-nums">{metrics.questions_count ?? 0}</p>
                            <p className="mt-0.5 text-xs text-[var(--ds-text-muted)]">{__('Avg. watch time: :min min', { min: metrics.avg_duration_min })}</p>
                        </Card>
                        <Card className="p-4">
                            <p className="text-xs text-[var(--ds-text-secondary)]">{__('CTA clicks')}</p>
                            <p className="mt-1 text-2xl font-semibold tabular-nums">{metrics.cta_clicks ?? 0}</p>
                            <p className="mt-0.5 text-xs text-[var(--ds-text-muted)]">{__(':rate% conversion rate', { rate: metrics.cta_rate ?? 0 })}</p>
                        </Card>
                    </>
                ) : (
                    <>
                        <Card className="p-4">
                            <p className="text-xs text-[var(--ds-text-secondary)]">{__('Visit → Demo')}</p>
                            <p className="mt-1 text-2xl font-semibold tabular-nums">{metrics.visit_to_demo_rate ?? 0}%</p>
                            <p className="mt-0.5 text-xs text-[var(--ds-text-muted)]">{__(':demos demo(s) from :visits visit(s)', { demos: funnel.demos, visits: funnel.page_visits })}</p>
                        </Card>
                        <Card className="p-4">
                            <p className="text-xs text-[var(--ds-text-secondary)]">{__('Hot leads')}</p>
                            <p className="mt-1 text-2xl font-semibold tabular-nums">{metrics.hot_leads ?? 0}</p>
                            <p className="mt-0.5 text-xs text-[var(--ds-text-muted)]">{__('Score :n/100 or higher', { n: scoreMix.hot_threshold })}</p>
                        </Card>
                        <Card className="p-4">
                            <p className="text-xs text-[var(--ds-text-secondary)]">{__('Engaged demos')}</p>
                            <p className="mt-1 text-2xl font-semibold tabular-nums">{metrics.engaged_demos ?? 0}</p>
                            <p className="mt-0.5 text-xs text-[var(--ds-text-muted)]">{__('Avg. duration: :min min', { min: metrics.avg_duration_min })}</p>
                        </Card>
                        <Card className="p-4">
                            <p className="text-xs text-[var(--ds-text-secondary)]">{__('Smart links opened')}</p>
                            <p className="mt-1 text-2xl font-semibold tabular-nums">{metrics.links_opened ?? 0}</p>
                            <p className="mt-0.5 text-xs text-[var(--ds-text-muted)]">{__(':n shared during demos', { n: funnel.links_shared })}</p>
                        </Card>
                    </>
                )}
            </div>

            {/* Onboarding Step Completion & Drop-off Analysis (Hyper-inspired!) */}
            {isOnboarding && stepDropoff.length > 0 && (
                <Card className="grid gap-4 p-5 sm:p-6" data-testid="onboarding-dropoff-card">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 className="flex items-center gap-2 text-base font-semibold text-[var(--ds-text-primary)]">
                                <GraduationCap className="size-4 text-[var(--ds-brand)]" />{__('Step completion & drop-off')}
                            </h2>
                            <p className="text-xs text-[var(--ds-text-secondary)]">
                                {__('Spot exactly where learners complete steps or hesitate during the guided walkthrough.')}
                            </p>
                        </div>
                        <Button variant="outline" size="sm" busy={exportingCsv} onClick={downloadCsv}>
                            <Download className="size-3.5" aria-hidden />
                            {__('Export CSV')}
                        </Button>
                    </div>
                    <div className="grid gap-2.5">
                        {stepDropoff.map((st) => (
                            <div key={st.id} className="grid items-center gap-2 sm:grid-cols-[220px_1fr_110px]">
                                <div className="min-w-0">
                                    <p className="truncate text-sm font-medium text-[var(--ds-text-primary)]">{st.position}. {st.title}</p>
                                    <p className="text-[12px] text-[var(--ds-text-muted)]">
                                        {st.actor === 'user' ? __('User step (hand-over)') : __('Agent step')}
                                    </p>
                                </div>
                                <div className="h-5 overflow-hidden rounded-md bg-[var(--ds-fill-ghost-hover)]">
                                    {st.completion_rate > 0 && (
                                        <div
                                            className="h-full rounded-md bg-[var(--ds-brand)]/80 transition-[width] duration-300"
                                            style={{ width: `${Math.max(4, st.completion_rate)}%` }}
                                        />
                                    )}
                                </div>
                                <div className="flex items-baseline justify-end gap-2 text-xs tabular-nums">
                                    <span className="font-semibold text-[var(--ds-text-primary)]">{st.completion_rate}%</span>
                                    {st.dropoff_rate > 0 && (
                                        <span className="text-[var(--ds-danger)]">−{st.dropoff_rate}%</span>
                                    )}
                                </div>
                            </div>
                        ))}
                    </div>
                </Card>
            )}

            {/* Top Objections & Questions Aggregated Card (Sales & Onboarding!) */}
            {(topObjections.length > 0 || topQuestions.length > 0) && (
                <div className="grid gap-4 md:grid-cols-2" data-testid="aggregated-insights-row">
                    {!isOnboarding && topObjections.length > 0 && (
                        <Card className="grid gap-3 p-5">
                            <h3 className="flex items-center gap-2 text-sm font-semibold text-[var(--ds-text-primary)]">
                                <AlertCircle className="size-4 text-[var(--ds-brand)]" />{__('Top objections')}
                            </h3>
                            <ul className="grid gap-2">
                                {topObjections.map((obj, idx) => (
                                    <li key={idx} className="flex items-center justify-between gap-2 text-xs">
                                        <span className="truncate text-[var(--ds-text-primary)]">{obj.label}</span>
                                        <span className="shrink-0 tabular-nums font-medium text-[var(--ds-text-secondary)]">{obj.pct}% ({obj.count})</span>
                                    </li>
                                ))}
                            </ul>
                        </Card>
                    )}
                    {topQuestions.length > 0 && (
                        <Card className={cn('grid gap-3 p-5', (isOnboarding || topObjections.length === 0) && 'md:col-span-2')}>
                            <h3 className="flex items-center gap-2 text-sm font-semibold text-[var(--ds-text-primary)]">
                                <HelpCircle className="size-4 text-[var(--ds-brand)]" />{__('Top questions asked')}
                            </h3>
                            <ul className="grid gap-1.5">
                                {topQuestions.slice(0, 6).map((q, idx) => (
                                    <li key={idx} className="rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 px-3 py-2 text-xs text-[var(--ds-text-secondary)]">
                                        {typeof q === 'string' ? q : (q?.question || q?.label || '')}
                                    </li>
                                ))}
                            </ul>
                        </Card>
                    )}
                </div>
            )}

            {/* Webinar Per-Slide Retention Curve (Lot 3) */}
            {isWebinar && slideRetention.length > 0 && (
                <Card className="grid gap-4 p-5 sm:p-6" data-testid="webinar-retention-card">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 className="flex items-center gap-2 text-base font-semibold text-[var(--ds-text-primary)]">
                                <Presentation className="size-4 text-[var(--ds-brand)]" />{__('Retention by slide')}
                            </h2>
                            <p className="text-xs text-[var(--ds-text-secondary)]">
                                {__('Track audience retention slide by slide and spot exactly where attendees drop off.')}
                            </p>
                        </div>
                    </div>
                    <div className="grid gap-2.5">
                        {slideRetention.map((sr) => (
                            <div key={sr.page} className="grid items-center gap-2 sm:grid-cols-[220px_1fr_110px]">
                                <div className="min-w-0">
                                    <p className="truncate text-sm font-medium text-[var(--ds-text-primary)]">#{sr.page} · {sr.title}</p>
                                    <p className="text-[12px] text-[var(--ds-text-muted)]">{__(':n attendee(s)', { n: sr.viewers })}</p>
                                </div>
                                <div className="h-5 overflow-hidden rounded-md bg-[var(--ds-fill-ghost-hover)]">
                                    {sr.pct > 0 && (
                                        <div
                                            className="h-full rounded-md bg-[var(--ds-brand)]/80 transition-[width] duration-300"
                                            style={{ width: `${Math.max(4, sr.pct)}%` }}
                                        />
                                    )}
                                </div>
                                <div className="flex items-baseline justify-end gap-2 text-xs tabular-nums">
                                    <span className="font-semibold text-[var(--ds-text-primary)]">{sr.pct}%</span>
                                    {sr.dropoff_pct > 0 && (
                                        <span className="text-[var(--ds-danger)]">−{sr.dropoff_pct}%</span>
                                    )}
                                </div>
                            </div>
                        ))}
                    </div>
                </Card>
            )}

            {/* Webinar Live Q&A Ledger (Lot 3) */}
            {isWebinar && webinarQuestions.length > 0 && (
                <Card className="grid gap-3 p-5 sm:p-6" data-testid="webinar-qa-insights-card">
                    <h2 className="flex items-center gap-2 text-base font-semibold text-[var(--ds-text-primary)]">
                        <HelpCircle className="size-4 text-[var(--ds-brand)]" />{__('Live Q&A questions')} ({webinarQuestions.length})
                    </h2>
                    <div className="grid gap-2.5">
                        {webinarQuestions.map((wq) => (
                            <div key={wq.id} className="grid gap-1.5 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/35 p-3.5 text-xs">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div className="flex items-center gap-2">
                                        <Badge variant="outline">+{wq.upvotes}</Badge>
                                        <span className="font-semibold text-[var(--ds-text-primary)]">{wq.author_name}</span>
                                    </div>
                                    <Badge variant={wq.status === 'answered' ? 'success' : 'default'}>
                                        {wq.status === 'answered' ? __('Answered') : __('Pending')}
                                    </Badge>
                                </div>
                                <p className="text-sm font-medium text-[var(--ds-text-primary)]">{wq.question}</p>
                                {wq.answer_text && (
                                    <p className="rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-3 py-2 text-xs leading-relaxed text-[var(--ds-text-secondary)]">
                                        {wq.answer_text}
                                    </p>
                                )}
                            </div>
                        ))}
                    </div>
                </Card>
            )}

            {/* Demo / Onboarding / Webinar Funnel Card */}
            <Card className="grid gap-4 p-5 sm:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 className="flex items-center gap-2 text-base font-semibold">
                            <TrendingUp className="size-4 text-[var(--ds-brand)]" />
                            {isOnboarding ? __('Onboarding funnel') : isWebinar ? __('Webinar funnel') : __('Demo funnel')}
                        </h2>
                        <p className="text-xs text-[var(--ds-text-secondary)]">
                            {isOnboarding
                                ? __('From session launch to resources opened and mastery validation.')
                                : isWebinar
                                    ? __('From registration page visit to live attendance, Q&A and CTA clicks.')
                                    : __('From first website visit to smart link opened.')}
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Button variant="outline" size="sm" busy={publishingReplay} onClick={publishReplay}>
                            <RefreshCw className="size-3.5" aria-hidden />
                            {webinar.has_replay ? __('Refresh replay') : __('Publish replay')}
                        </Button>
                        <Button variant="outline" size="sm" busy={exportingCsv} onClick={downloadCsv}>
                            <Download className="size-3.5" aria-hidden />
                            {__('Export CSV')}
                        </Button>
                    </div>
                </div>

                <div className="grid gap-2.5">
                    {funnelSteps.map((step, idx) => {
                        const prevCount = idx === 0 ? null : funnelSteps[idx - 1].count;
                        const conv = prevCount !== null && prevCount > 0 ? Math.min(100, Math.round((step.count / prevCount) * 100)) : null;
                        const widthPct = step.count > 0 ? Math.max(4, Math.round((step.count / maxFunnel) * 100)) : 0;
                        return (
                            <div key={step.key} className="grid items-center gap-2 sm:grid-cols-[200px_1fr_92px]">
                                <div className="min-w-0">
                                    <p className="truncate text-sm font-medium text-[var(--ds-text-primary)]">{step.label}</p>
                                    <p className="truncate text-xs text-[var(--ds-text-muted)]">{step.hint}</p>
                                </div>
                                <div className="h-6 overflow-hidden rounded-md bg-[var(--ds-fill-ghost-hover)]">
                                    {widthPct > 0 && (
                                        <div
                                            className="h-full rounded-md bg-[var(--ds-brand)]/80 transition-[width] duration-300"
                                            style={{ width: `${widthPct}%`, opacity: Math.max(0.45, 1 - idx * 0.07) }}
                                        />
                                    )}
                                </div>
                                <div className="flex items-baseline justify-end gap-2 tabular-nums">
                                    <span className="text-sm font-semibold text-[var(--ds-text-primary)]">{step.count}</span>
                                    <span className="w-11 text-right text-xs text-[var(--ds-text-muted)]">{conv !== null ? `${conv}%` : '—'}</span>
                                </div>
                            </div>
                        );
                    })}
                </div>

                {/* Score Mix Bar (hidden in pure Webinar mode when no scoring is used) */}
                {!isWebinar && (
                <div className="grid gap-2 border-t border-[var(--ds-border-divider)] pt-4">
                    <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
                        <span className="font-medium text-[var(--ds-text-secondary)]">{isOnboarding ? __('Mastery breakdown') : __('Score mix of demos')}</span>
                        <div className="flex flex-wrap items-center gap-3 text-[var(--ds-text-secondary)]">
                            <span className="inline-flex items-center gap-1.5">
                                <span className="size-2 rounded-full bg-[var(--ds-green)]" />
                                {isOnboarding ? __('Activated') : __('Hot')} ({scoreMix.hot})
                            </span>
                            <span className="inline-flex items-center gap-1.5">
                                <span className="size-2 rounded-full bg-[var(--ds-yellow)]" />
                                {isOnboarding ? __('In progress') : __('Warm lead')} ({scoreMix.warm})
                            </span>
                            <span className="inline-flex items-center gap-1.5">
                                <span className="size-2 rounded-full bg-[var(--ds-text-primary)]/26" />
                                {isOnboarding ? __('Needs follow-up') : __('Cold')} ({scoreMix.cold})
                            </span>
                        </div>
                    </div>
                    <div className="flex h-2.5 overflow-hidden rounded-full bg-[var(--ds-fill-nav-active)]">
                        {scoreMix.scored > 0 && (
                            <>
                                {scoreMix.hot > 0 && <div className="bg-[var(--ds-green)]" style={{ width: `${(scoreMix.hot / scoreMix.scored) * 100}%` }} />}
                                {scoreMix.warm > 0 && <div className="bg-[var(--ds-yellow)]" style={{ width: `${(scoreMix.warm / scoreMix.scored) * 100}%` }} />}
                                {scoreMix.cold > 0 && <div className="bg-[var(--ds-text-primary)]/26" style={{ width: `${(scoreMix.cold / scoreMix.scored) * 100}%` }} />}
                            </>
                        )}
                    </div>
                </div>
                )}
            </Card>

            {/* Lead / Learner / Attendee List */}
            {report && (
                <Card className="grid gap-4 p-5 sm:p-6">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h3 className="text-base font-semibold">
                            {isOnboarding ? __('Guided learners') : isWebinar ? __('Webinar attendees') : __('Captured leads')} ({filteredLeads.length})
                        </h3>
                        {!isWebinar && (
                        <div className="flex flex-wrap items-center gap-1">
                            {[
                                ['all', __('All')],
                                ['hot', isOnboarding ? __('Activated') : __('Hot')],
                                ['warm', isOnboarding ? __('In progress') : __('Warm lead')],
                                ['cold', isOnboarding ? __('Needs follow-up') : __('Cold')],
                            ].map(([k, lbl]) => (
                                <button
                                    key={k}
                                    type="button"
                                    onClick={() => setTierFilter(k)}
                                    className={cn(
                                        'rounded-full px-3 py-1 text-xs font-medium transition-colors',
                                        tierFilter === k ? 'bg-[var(--ds-brand)] text-[var(--ds-on-brand)]' : 'text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)]',
                                    )}
                                >
                                    {lbl}
                                </button>
                            ))}
                        </div>
                        )}
                    </div>

                    {filteredLeads.length === 0 ? (
                        <p className="text-sm text-[var(--ds-text-secondary)]">
                            {registrants.length === 0
                                ? (isOnboarding
                                    ? __('No learner yet. Activate this onboarding agent so employees can launch it from the Catalogue or a course.')
                                    : isWebinar
                                        ? __('No registrant yet. Activate and share your webinar registration link.')
                                        : __('No lead yet. Activate your agent and install the embed script on your website or share the direct demo link.'))
                                : __('No lead matches this score filter.')}
                        </p>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-sm">
                                <thead className="border-b border-[var(--ds-border-divider)] text-xs text-[var(--ds-text-muted)]">
                                    <tr>
                                        <th className="py-2 pr-3 font-medium">{isOnboarding ? __('Learner') : isWebinar ? __('Attendee') : __('Prospect')}</th>
                                        <th className="py-2 pr-3 font-medium">{isOnboarding ? __('Mastery score') : isWebinar ? __('Watch progress') : __('Qualification score')}</th>
                                        <th className="py-2 pr-3 font-medium">{isOnboarding ? __('Session') : isWebinar ? __('Q&A / CTA') : __('Demo')}</th>
                                        <th className="py-2 pr-3 font-medium">{__('AI summary')}</th>
                                        <th className="py-2 text-right font-medium">{__('Details')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[var(--ds-border-divider)]">
                                    {filteredLeads.map((r) => (
                                        <tr
                                            key={r.id}
                                            className="cursor-pointer transition-colors hover:bg-[var(--ds-fill-ghost-hover)]/60"
                                            onClick={() => setSelectedLead(r)}
                                        >
                                            <td className="py-3 pr-3">
                                                <p className="font-medium text-[var(--ds-text-primary)]">{[r.first_name, r.last_name].filter(Boolean).join(' ') || r.email}</p>
                                                <p className="text-xs text-[var(--ds-text-muted)]">{r.email}{r.company_name ? ` · ${r.company_name}` : ''}</p>
                                            </td>
                                            <td className="py-3 pr-3">
                                                {isWebinar ? (
                                                    <div className="text-xs">
                                                        {r.attended_at ? (
                                                            <>
                                                                <span className="font-semibold text-[var(--ds-text-primary)] tabular-nums">{r.watch_pct ?? 0}%</span>
                                                                <span className="text-[var(--ds-text-muted)]">
                                                                    {r.watch_seconds > 0 ? ` · ${Math.max(1, Math.round(r.watch_seconds / 60))} min` : ''}
                                                                    {r.max_slide_seen > 0 ? ` · #${r.max_slide_seen}` : ''}
                                                                </span>
                                                            </>
                                                        ) : (
                                                            <Badge variant="outline">{__('Registered')}</Badge>
                                                        )}
                                                    </div>
                                                ) : tierBadge(r.qualification_tier, r.qualification_score, isOnboarding)}
                                            </td>
                                            <td className="py-3 pr-3 text-xs text-[var(--ds-text-secondary)]">
                                                {isWebinar ? (
                                                    <div className="flex flex-wrap gap-1">
                                                        {r.stayed_for_qa && <Badge variant="outline">{__('Q&A')}</Badge>}
                                                        {r.cta_clicked_at && <Badge variant="success">{__('CTA')}</Badge>}
                                                        {!r.stayed_for_qa && !r.cta_clicked_at && <span className="text-[var(--ds-text-muted)]">—</span>}
                                                    </div>
                                                ) : (r.attended_at
                                                    ? (r.duration_sec > 0 ? `${Math.max(1, Math.round(r.duration_sec / 60))} min` : __('Attended'))
                                                    : <span className="text-[var(--ds-text-muted)]">—</span>)}
                                            </td>
                                            <td className="max-w-xs py-3 pr-3 text-xs text-[var(--ds-text-secondary)]">
                                                <p className="line-clamp-2">{r.ai_summary?.overview || __('Waiting for call completion…')}</p>
                                            </td>
                                            <td className="py-3 text-right">
                                                <div className="inline-flex items-center justify-end gap-1" onClick={(e) => e.stopPropagation()}>
                                                    <Button type="button" variant="outline" size="sm" onClick={() => setSelectedLead(r)}>
                                                        {__('Open lead card')}
                                                    </Button>
                                                    <ConfirmDialog
                                                        trigger={(
                                                            <IconButton
                                                                size="sm"
                                                                label={__('Delete')}
                                                                data-testid={`webinar-reg-delete-${r.id}`}
                                                                className="text-[var(--ds-text-muted)] hover:text-[var(--ds-danger)]"
                                                            >
                                                                <Trash2 />
                                                            </IconButton>
                                                        )}
                                                        title={__('Delete « :name »?', { name: [r.first_name, r.last_name].filter(Boolean).join(' ') || r.email })}
                                                        description={__('This participant, their session transcript and analytics entry will be permanently deleted.')}
                                                        confirm={__('Delete')}
                                                        onConfirm={async () => {
                                                            await api('DELETE', `/api/workspaces/${workspace.id}/webinars/${webinar.id}/registrations/${r.id}`);
                                                            if (selectedLead?.id === r.id) setSelectedLead(null);
                                                            toast.success(__('Participant deleted.'));
                                                            await reload();
                                                            await onUpdated?.();
                                                        }}
                                                    />
                                                </div>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </Card>
            )}

            <LeadDetailDialog
                lead={selectedLead}
                open={selectedLead !== null}
                onOpenChange={(next) => !next && setSelectedLead(null)}
                hotThreshold={scoreMix.hot_threshold}
                isOnboarding={isOnboarding}
            />
        </div>
    );
}

/** 4-Step Guided AI Demo Agent Studio (/app/webinars/:id & /app/demos/:id). */
export function WebinarStudio() {
    const { id } = useParams();
    const { role, workspace } = useSession();
    const navigate = useNavigate();
    const [tab, setTab] = useState('agent');

    const allowed = canSeeTeams(role);
    const { data, error, loading, reload } = useResource(
        () => (allowed ? api('GET', `/api/workspaces/${workspace.id}/webinars/${id}`) : null),
        `webinar-${workspace.id}-${id}-${allowed ? '1' : '0'}`,
    );

    const webinar = data?.data ?? null;
    const [showDirectives, setShowDirectives] = useState(false);

    const [meta, setMeta] = useState(null);
    const [savedMeta, setSavedMeta] = useState(null);
    const [savingMeta, setSavingMeta] = useState(false);
    const [togglingLive, setTogglingLive] = useState(false);
    const [shareOpen, setShareOpen] = useState(false);
    const [mcpPolicy, setMcpPolicy] = useState({ funnel_actions: [], live_tools: [] });
    const [savedMcpPolicy, setSavedMcpPolicy] = useState({ funnel_actions: [], live_tools: [] });

    useEffect(() => {
        if (!webinar) {
            return;
        }
        const nextMcp = webinar.mcp_policy ?? { funnel_actions: [], live_tools: [] };
        setMcpPolicy(nextMcp);
        setSavedMcpPolicy(nextMcp);
        const nextMeta = {
            title: webinar.title || '',
            subtitle: webinar.subtitle || '',
            description: webinar.description || '',
            status: webinar.status || 'draft',
            agent_mode: webinar.agent_mode || 'sales',
            stage_type: webinar.stage_type || (webinar.agent_mode === 'webinar' ? 'pdf_deck' : 'live_app'),
            visibility: webinar.visibility || (webinar.agent_mode === 'onboarding' ? 'workspace' : 'public'),
            listed: Boolean(webinar.listed),
            deck_kb_item_id: webinar.deck_kb_item_id || null,
            webinar_config: webinar.webinar_config || {
                deck_pages: [],
                qa_duration_min: 5,
                recurrence: { type: 'none', days: [2, 4], time: '17:00', skip_holidays: false },
            },
            schedule_mode: webinar.schedule_mode || (webinar.agent_mode === 'webinar' ? 'fixed' : 'evergreen'),
            starts_at: formatDateTimeInput(webinar.starts_at),
            duration_min: String(webinar.duration_min || 15),
            timezone: webinar.timezone || 'Europe/Paris',
            max_seats: webinar.max_seats ? String(webinar.max_seats) : '',
            voice: normalizeVoice(webinar.voice),
            agent_name: webinar.agent_name || (webinar.agent_mode === 'onboarding' ? 'Alex' : webinar.agent_mode === 'webinar' ? 'Clara' : 'Aria'),
            language: normalizeLanguage(webinar.language),
            product_url: webinar.product_url || '',
            live_demo_config: {
                target_url: webinar.live_demo_config?.target_url || webinar.product_url || '',
                allowed_domains: Array.isArray(webinar.live_demo_config?.allowed_domains) ? webinar.live_demo_config.allowed_domains : [],
                allow_improvisation: webinar.live_demo_config?.allow_improvisation !== false,
                auto_login: Boolean(webinar.live_demo_config?.auto_login),
                login_url: webinar.live_demo_config?.login_url || '',
                demo_username: webinar.live_demo_config?.demo_username || '',
                demo_password: '',
                has_demo_password: Boolean(webinar.live_demo_config?.has_demo_password),
                clear_demo_password: false,
                guide_steps: Array.isArray(webinar.live_demo_config?.guide_steps) ? webinar.live_demo_config.guide_steps : [],
                forbidden_actions: Array.isArray(webinar.live_demo_config?.forbidden_actions) ? webinar.live_demo_config.forbidden_actions : [],
                scoring_criteria: webinar.live_demo_config?.scoring_criteria || '',
                auto_complete_lesson: webinar.live_demo_config?.auto_complete_lesson !== false,
                show_in_catalogue: webinar.live_demo_config?.show_in_catalogue !== false,
            },
            live_polls: Array.isArray(webinar.live_polls) ? webinar.live_polls : [],
            demo_plan: webinar.demo_plan || '',
            qualification_questions: Array.isArray(webinar.qualification_questions) ? webinar.qualification_questions : [],
            smart_links: Array.isArray(webinar.smart_links) ? webinar.smart_links : [],
            hot_score_threshold: Number(webinar.hot_score_threshold ?? 70),
            kb_folder_id: webinar.kb_folder_id || null,
            kb_item_ids: Array.isArray(webinar.kb_item_ids) ? webinar.kb_item_ids : null,
            embed_config: {
                button_label: webinar.embed_config?.button_label || __('Book a live demo'),
                floating: webinar.embed_config?.floating !== false,
                position: webinar.embed_config?.position || 'bottom-right',
            },
            presenter_instructions: webinar.presenter_instructions || '',
            cta_label: webinar.cta?.label || '',
            cta_url: webinar.cta?.url || '',
            cta_description: webinar.cta?.description || '',
        };
        setMeta(nextMeta);
        setSavedMeta(nextMeta);
        setShowDirectives((prev) => prev || Boolean(nextMeta.demo_plan.trim() || nextMeta.presenter_instructions.trim()));
    }, [webinar?.updated_at, webinar?.id]);

    if (!canSeeTeams(role)) {
        return <><PageHeader title={__('Demo agent studio')} /><Forbidden /></>;
    }

    const patchAgent = async (overrides = {}, successMsg = __('Agent settings saved.')) => {
        if (!meta) return;
        setSavingMeta(true);
        try {
            const m = { ...meta, ...overrides };
            const body = {
                title: m.title,
                subtitle: m.subtitle,
                description: m.description,
                status: m.status,
                agent_mode: m.agent_mode || 'sales',
                stage_type: m.stage_type || 'live_app',
                visibility: m.visibility || 'public',
                // taken into account for the super-admin only (Webinars::update)
                listed: Boolean(m.listed),
                deck_kb_item_id: m.deck_kb_item_id || null,
                webinar_config: m.webinar_config || {
                    deck_pages: [],
                    qa_duration_min: 5,
                    recurrence: { type: 'none', days: [2, 4], time: '17:00', skip_holidays: false },
                },
                schedule_mode: m.schedule_mode,
                starts_at: m.starts_at ? new Date(m.starts_at).toISOString() : null,
                duration_min: Number(m.duration_min) || 15,
                timezone: m.timezone,
                max_seats: m.max_seats ? Number(m.max_seats) : null,
                voice: m.voice,
                agent_name: m.agent_name,
                language: m.language,
                demo_mode: 'live_demo',
                product_url: m.live_demo_config?.target_url || m.product_url || null,
                live_demo_config: {
                    target_url: m.live_demo_config?.target_url || m.product_url || null,
                    allowed_domains: m.live_demo_config?.allowed_domains || [],
                    allow_improvisation: m.live_demo_config?.allow_improvisation !== false,
                    auto_login: Boolean(m.live_demo_config?.auto_login),
                    login_url: m.live_demo_config?.login_url || null,
                    demo_username: m.live_demo_config?.demo_username || '',
                    ...(m.live_demo_config?.demo_password ? { demo_password: m.live_demo_config.demo_password } : {}),
                    ...(m.live_demo_config?.clear_demo_password ? { clear_demo_password: true } : {}),
                    guide_steps: (m.live_demo_config?.guide_steps || []).filter((st) => st.title?.trim() || st.goal?.trim()),
                    forbidden_actions: (m.live_demo_config?.forbidden_actions || []).filter((r) => String(r).trim()),
                    scoring_criteria: m.live_demo_config?.scoring_criteria || '',
                    auto_complete_lesson: m.live_demo_config?.auto_complete_lesson !== false,
                    show_in_catalogue: m.live_demo_config?.show_in_catalogue !== false,
                },
                live_polls: (m.live_polls || [])
                    .map((p) => ({ ...p, options: (p.options || []).map((o) => String(o).trim()).filter(Boolean) }))
                    .filter((p) => p.question?.trim() && p.options.length >= 2),
                demo_plan: m.demo_plan,
                qualification_questions: m.qualification_questions,
                smart_links: m.smart_links.filter((l) => l.label?.trim() && l.url?.trim()),
                hot_score_threshold: Number(m.hot_score_threshold) || 70,
                kb_folder_id: m.kb_folder_id || null,
                kb_item_ids: Array.isArray(m.kb_item_ids) ? m.kb_item_ids : null,
                embed_config: m.embed_config,
                presenter_instructions: m.presenter_instructions,
                cta: (m.cta_label?.trim() || m.cta_url?.trim())
                    ? { label: m.cta_label.trim(), url: m.cta_url.trim(), description: (m.cta_description || '').trim() }
                    : null,
                ...(overrides.mcp_policy !== undefined ? { mcp_policy: overrides.mcp_policy } : {}),
            };
            await api('PATCH', `/api/workspaces/${workspace.id}/webinars/${id}`, body);
            await reload();
            toast.success(successMsg);
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSavingMeta(false);
        }
    };

    const toggleActivation = async () => {
        if (!webinar || !meta) return;
        const isActive = webinar.status === 'live' || webinar.status === 'scheduled';
        setTogglingLive(true);
        try {
            const hasFixedSchedule = meta.schedule_mode === 'fixed'
                && (Boolean(meta.starts_at) || meta.webinar_config?.recurrence?.type === 'weekly');
            const nextStatus = isActive ? 'draft' : (hasFixedSchedule ? 'scheduled' : 'live');
            await api('PATCH', `/api/workspaces/${workspace.id}/webinars/${id}`, {
                status: nextStatus,
                ...(nextStatus === 'live' && meta.schedule_mode === 'fixed' && !hasFixedSchedule ? { schedule_mode: 'evergreen' } : {}),
            });
            await reload();
            toast.success(
                nextStatus === 'draft'
                    ? __('Demo agent paused (draft).')
                    : nextStatus === 'scheduled'
                        ? __('Webinar scheduled and open for registrations.')
                        : __('Demo agent is now live and ready for visitors.'),
            );
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setTogglingLive(false);
        }
    };

    const removeWebinar = async () => {
        try {
            await api('DELETE', `/api/workspaces/${workspace.id}/webinars/${id}`);
            toast.success(__('Demo agent deleted.'));
            navigate('/app/webinars');
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    const statuses = STATUS_META();
    const agentFieldsDirty = Boolean(meta && savedMeta && (
        meta.title !== savedMeta.title
        || meta.subtitle !== savedMeta.subtitle
        || meta.agent_name !== savedMeta.agent_name
        || meta.language !== savedMeta.language
        || meta.voice !== savedMeta.voice
        || meta.duration_min !== savedMeta.duration_min
        || meta.product_url !== savedMeta.product_url
        || meta.demo_plan !== savedMeta.demo_plan
        || meta.presenter_instructions !== savedMeta.presenter_instructions
        || meta.cta_label !== savedMeta.cta_label
        || meta.cta_url !== savedMeta.cta_url
        || meta.stage_type !== savedMeta.stage_type
        || meta.deck_kb_item_id !== savedMeta.deck_kb_item_id
        || JSON.stringify(meta.webinar_config) !== JSON.stringify(savedMeta.webinar_config)
        || JSON.stringify(meta.live_demo_config) !== JSON.stringify(savedMeta.live_demo_config)
        || JSON.stringify(meta.live_polls) !== JSON.stringify(savedMeta.live_polls)
        || JSON.stringify(meta.smart_links) !== JSON.stringify(savedMeta.smart_links)
    ));
    const isActive = Boolean(webinar && isActiveAgentStatus(webinar.status));
    const studioMode = meta?.agent_mode || webinar?.agent_mode || 'sales';
    const studioModeMeta = modeMetaOf(studioMode);
    const StudioModeIcon = studioModeMeta.icon;
    const isOnboardingStudio = studioMode === 'onboarding';
    const isWebinarStudio = studioMode === 'webinar';
    const isInternalOnlyStudio = (meta?.visibility || webinar?.visibility) === 'workspace';
    const studioSections = [
        {
            label: __('Configuration'),
            items: isOnboardingStudio
                ? [
                    { key: 'agent', icon: StudioModeIcon, label: __('1. Instructor & Path') },
                    { key: 'knowledge', icon: BookOpen, label: __('2. Knowledge') },
                    { key: 'qualification', icon: SlidersHorizontal, label: __('3. Mastery & Validation') },
                    { key: 'embed', icon: Code2, label: __('4. E-learning & Share') },
                ]
                : isWebinarStudio
                    ? [
                        { key: 'agent', icon: StudioModeIcon, label: __('1. Host & Stage') },
                        { key: 'knowledge', icon: BookOpen, label: __('2. Knowledge') },
                        { key: 'qualification', icon: SlidersHorizontal, label: __('3. Q&A & Engagement') },
                        { key: 'embed', icon: Calendar, label: __('4. Schedule & Share') },
                    ]
                    : [
                        { key: 'agent', icon: StudioModeIcon, label: __('1. Agent & Plan') },
                        { key: 'knowledge', icon: BookOpen, label: __('2. Knowledge') },
                        { key: 'qualification', icon: SlidersHorizontal, label: __('3. Qualification & Scoring') },
                        { key: 'embed', icon: Code2, label: __('4. Embed & CRM') },
                    ],
        },
        {
            label: __('Tracking'),
            items: [
                {
                    key: 'insights',
                    icon: TrendingUp,
                    label: isOnboardingStudio
                        ? __('Activation & Tracking')
                        : isWebinarStudio
                            ? __('Attendees & Insights')
                            : __('Leads & Insights'),
                    count: webinar?.registrations_count > 0 ? webinar.registrations_count : null,
                },
            ],
        },
    ];

    return (
        <>
            <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                <div className="flex flex-wrap items-center gap-2.5">
                    <Link to="/app/webinars" className="inline-flex items-center gap-1.5 text-sm text-[var(--ds-text-secondary)] transition-colors hover:text-[var(--ds-text-primary)]">
                        <ArrowLeft className="size-4" />{__('All live agents')}
                    </Link>
                    {webinar && (
                        <>
                            <span className="text-[var(--ds-text-muted)]/72" aria-hidden>·</span>
                            <Badge variant="outline">{studioModeMeta.label}</Badge>
                            <Badge variant={(statuses[webinar.status] ?? { variant: 'default' }).variant}>
                                {(statuses[webinar.status] ?? { label: webinar.status }).label}
                            </Badge>
                        </>
                    )}
                </div>
                {webinar && (
                    <ConfirmDialog
                        trigger={<Button variant="ghost" size="sm" className="text-[var(--ds-danger)]"><Trash2 className="size-3.5" />{__('Delete')}</Button>}
                        title={__('Delete this live agent?')}
                        description={__('Its configuration, sessions, transcripts and analytics will be permanently deleted.')}
                        confirm={__('Delete')}
                        onConfirm={removeWebinar}
                    />
                )}
            </div>

            {loading && !webinar && <Loading />}
            {error && <LoadError error={error} retry={reload} />}

            {webinar && meta && (
                <>
                    <header className="mb-6 grid gap-4">
                        <div className="flex items-start gap-3.5">
                            <span className="mt-1 grid size-10 shrink-0 place-items-center rounded-xl bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]" aria-hidden>
                                <StudioModeIcon className="size-5" />
                            </span>
                            <div className="grid min-w-0 flex-1 gap-1">
                                <h1 className="max-w-4xl text-2xl font-semibold tracking-tight text-[var(--ds-text-primary)] sm:text-3xl">{webinar.title}</h1>
                                <p className="max-w-3xl text-sm leading-relaxed text-[var(--ds-text-secondary)]">
                                    {webinar.agent_name || studioModeMeta.defaultAgent} · {LANGUAGE_LABELS[webinar.language] || 'Français'} ({__('25+ languages auto')})
                                    {webinar.product_url ? ` · ${webinar.product_url}` : ''}
                                </p>
                            </div>
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                            <Button
                                variant={isActive ? 'outline' : 'default'}
                                size="sm"
                                busy={togglingLive}
                                onClick={toggleActivation}
                                data-testid="toggle-demo-agent-btn"
                            >
                                {isActive ? <Pause className="size-3.5" /> : <Play className="size-3.5" />}
                                {isActive ? __('Pause agent') : __('Activate agent')}
                            </Button>
                            <Button variant={isActive ? 'default' : 'outline'} size="sm" asChild>
                                <Link to={`/app/webinars/${webinar.id}/rehearsal`}>
                                    <Radio className="size-3.5" />{__('Test live')}
                                </Link>
                            </Button>
                            {isWebinarStudio && isActive && (
                                <Button variant="outline" size="sm" asChild data-testid="webinar-host-moderate-btn">
                                    <Link to={`/app/webinars/${webinar.id}/rehearsal?mode=host`}>
                                        <ShieldCheck className="size-3.5" />{__('Moderate live')}
                                    </Link>
                                </Button>
                            )}
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() => setShareOpen(true)}
                                data-testid="agent-share-btn"
                                className="whitespace-nowrap"
                            >
                                <Users className="size-3.5" />
                                <span>{__('Share')}</span>
                                {(webinar.live_demo_config?.share_rules?.length || 0) > 0 && (
                                    <span className="rounded-full bg-[var(--ds-fill-nav-active)] px-1.5 text-[12px] font-semibold tabular-nums text-[var(--ds-text-primary)]">
                                        {webinar.live_demo_config.share_rules.length}
                                    </span>
                                )}
                            </Button>
                            {isInternalOnlyStudio ? (
                                <Badge variant="outline" className="h-8 gap-1.5 px-3 text-xs font-medium">
                                    <Lock className="size-3" />{__('Internal E-learning access')}
                                </Badge>
                            ) : (
                                <>
                                    {isActive && (
                                        <Button variant="outline" size="sm" asChild>
                                            <a href={webinar.public_path} target="_blank" rel="noopener noreferrer">
                                                <ExternalLink className="size-3.5" />
                                                {isOnboardingStudio
                                                    ? __('Open onboarding page')
                                                    : isWebinarStudio
                                                        ? __('Open webinar page')
                                                        : __('Open demo page')}
                                            </a>
                                        </Button>
                                    )}
                                    <Button
                                        variant="outline"
                                        size="sm"
                                        onClick={() => {
                                            if (!isActive) {
                                                toast.warning(__('Link copied — activate this agent before sharing it.'));
                                            } else {
                                                toast.success(__('Link copied.'));
                                            }
                                            navigator.clipboard?.writeText(webinar.public_url).catch(() => {});
                                        }}
                                    >
                                        <Copy className="size-3.5" />{__('Copy public link')}
                                    </Button>
                                </>
                            )}
                        </div>
                    </header>

                    {/* 4-Step Builder + Insights Vertical Sub-Menu */}
                    <SideSubMenuLayout
                        sections={studioSections}
                        value={tab}
                        onChange={setTab}
                        ariaLabel={__('Agent studio sections')}
                    >
                    {/* STEP 1: AGENT IDENTITY, LIVE SOFTWARE PILOTING & INTERACTIONS */}
                    {tab === 'agent' && (
                        <div className="grid gap-5" data-testid="demo-step-agent">
                            {/* 1. Agent Identity & Voice */}
                            <Card className="grid gap-5 p-5 sm:p-6">
                                <div>
                                    <h2 className="text-base font-semibold">{__('Agent identity & voice')}</h2>
                                    <p className="mt-0.5 text-xs text-[var(--ds-text-secondary)]">
                                        {__('How your AI presenter introduces itself on the lobby and during the live call.')}
                                    </p>
                                </div>

                                <div className="grid gap-3 sm:grid-cols-2">
                                    <div className="grid gap-2">
                                        <Label htmlFor="da-title">
                                            {isOnboardingStudio ? __('Onboarding title') : isWebinarStudio ? __('Webinar title') : __('Demo title')}
                                        </Label>
                                        <Input id="da-title" value={meta.title} onChange={(e) => setMeta((m) => ({ ...m, title: e.target.value }))} required maxLength={160} />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="da-sub">
                                            {__('Subtitle on the lobby')} <span className="font-normal text-[var(--ds-text-muted)]">({__('optional')})</span>
                                        </Label>
                                        <Input
                                            id="da-sub"
                                            value={meta.subtitle}
                                            onChange={(e) => setMeta((m) => ({ ...m, subtitle: e.target.value }))}
                                            placeholder={__('e.g. Live 10-minute walkthrough with Q&A')}
                                            maxLength={260}
                                        />
                                    </div>
                                </div>

                                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                    <div className="grid gap-2">
                                        <Label htmlFor="da-agent">{__('Agent name')}</Label>
                                        <Input id="da-agent" value={meta.agent_name} onChange={(e) => setMeta((m) => ({ ...m, agent_name: e.target.value }))} maxLength={80} />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label>{__('Primary language')}</Label>
                                        <Select value={normalizeLanguage(meta.language)} onValueChange={(language) => setMeta((m) => ({ ...m, language }))} options={LANGUAGE_OPTIONS()} />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label>{__('Voice')}</Label>
                                        <Select value={normalizeVoice(meta.voice)} onValueChange={(voice) => setMeta((m) => ({ ...m, voice }))} options={VOICE_OPTIONS()} />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label>{__('Target duration (min)')}</Label>
                                        <Select
                                            value={meta.duration_min}
                                            onValueChange={(duration_min) => setMeta((m) => ({ ...m, duration_min }))}
                                            options={webinarDurationOptions({ current: meta.duration_min })}
                                        />
                                    </div>
                                </div>

                                {/* Collapsible AI spoken directives */}
                                <div className="border-t border-[var(--ds-border-divider)] pt-3">
                                    <button
                                        type="button"
                                        onClick={() => setShowDirectives((v) => !v)}
                                        aria-expanded={showDirectives}
                                        className="flex w-full items-center justify-between gap-2 rounded-md py-1 text-left text-sm font-medium text-[var(--ds-text-primary)] hover:text-[var(--ds-brand)]"
                                        data-testid="toggle-ai-directives"
                                    >
                                        <span className="flex items-center gap-2">
                                            {showDirectives ? <ChevronDown className="size-4 text-[var(--ds-text-muted)]" /> : <ChevronRight className="size-4 text-[var(--ds-text-muted)]" />}
                                            {__('AI spoken guidelines')}
                                            <span className="text-xs font-normal text-[var(--ds-text-muted)]">({__('optional')})</span>
                                        </span>
                                        {(meta.demo_plan.trim() || meta.presenter_instructions.trim()) && !showDirectives && (
                                            <Badge variant="outline">{__('Configured')}</Badge>
                                        )}
                                    </button>
                                    {showDirectives && (
                                        <div className="mt-3 grid gap-4">
                                            <div className="grid gap-2">
                                                <Label htmlFor="da-plan">{__('Spoken demo outline')}</Label>
                                                <Textarea
                                                    id="da-plan"
                                                    rows={4}
                                                    value={meta.demo_plan}
                                                    onChange={(e) => setMeta((m) => ({ ...m, demo_plan: e.target.value }))}
                                                    placeholder={DEFAULT_DEMO_PLAN()}
                                                />
                                                <p className="text-xs text-[var(--ds-text-muted)]">{__('High-level order the agent follows orally during the call.')}</p>
                                            </div>
                                            <div className="grid gap-2">
                                                <Label htmlFor="da-inst">{__('Tone, positioning & boundaries')}</Label>
                                                <Textarea
                                                    id="da-inst"
                                                    rows={3}
                                                    value={meta.presenter_instructions}
                                                    onChange={(e) => setMeta((m) => ({ ...m, presenter_instructions: e.target.value }))}
                                                    placeholder={__('Tone of voice, ICP positioning, pricing guidelines or topics to avoid')}
                                                />
                                            </div>
                                        </div>
                                    )}
                                </div>
                            </Card>

                            {/* 2. Webinar Deck Stage OR Live Software Piloting */}
                            {isWebinarStudio && (
                                <WebinarDeckConfigPanel
                                    workspace={workspace}
                                    webinar={webinar}
                                    meta={meta}
                                    setMeta={setMeta}
                                    onReload={reload}
                                />
                            )}

                            {(!isWebinarStudio || meta.stage_type !== 'pdf_deck') && (
                                <LiveDemoConfigCard
                                    meta={meta}
                                    setMeta={setMeta}
                                    webinarId={webinar.id}
                                    agentMode={studioMode}
                                />
                            )}

                            {/* 3. Interactions (Quick Live Polls), Closing CTA & Smart Links */}
                            <LiveInteractionsCard meta={meta} setMeta={setMeta} />

                            {/* Single unified save bar: rests quietly at bottom when clean, floats sticky only when dirty */}
                            <div
                                className={cn(
                                    'flex flex-wrap items-center justify-between gap-3 px-4 py-3 transition-shadow',
                                    agentFieldsDirty
                                        ? 'sticky bottom-3 z-20 rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] shadow-[var(--ds-shadow-composer)]'
                                        : 'rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40',
                                )}
                                data-testid="demo-agent-savebar"
                            >
                                <div className="flex items-center gap-2 text-xs text-[var(--ds-text-secondary)]">
                                    {agentFieldsDirty ? (
                                        <>
                                            <span className="size-2 shrink-0 rounded-full bg-[var(--ds-yellow)]" aria-hidden />
                                            <span className="font-medium text-[var(--ds-text-primary)]">{__('Unsaved changes')}</span>
                                        </>
                                    ) : (
                                        <>
                                            <Check className="size-3.5 shrink-0 text-[var(--ds-green)]" aria-hidden />
                                            <span>{__('All changes saved')}</span>
                                        </>
                                    )}
                                </div>
                                <div className="ml-auto flex items-center gap-2">
                                    {agentFieldsDirty && (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            disabled={savingMeta}
                                            onClick={() => savedMeta && setMeta(savedMeta)}
                                        >
                                            {__('Discard')}
                                        </Button>
                                    )}
                                    <Button
                                        type="button"
                                        variant={agentFieldsDirty ? 'default' : 'outline'}
                                        busy={savingMeta}
                                        disabled={!agentFieldsDirty}
                                        onClick={() => patchAgent({}, __('Agent settings saved.'))}
                                        data-testid="save-agent-settings-btn"
                                    >
                                        <Save className="size-4" aria-hidden />{__('Save changes')}
                                    </Button>
                                </div>
                            </div>
                        </div>
                    )}

                    {/* STEP 2: KNOWLEDGE BASE */}
                    {tab === 'knowledge' && (
                        <DemoKnowledgePanel
                            workspace={workspace}
                            webinar={webinar}
                            meta={meta}
                            savedMeta={savedMeta}
                            setMeta={setMeta}
                            saving={savingMeta}
                            onSave={(overrides) => patchAgent(overrides || {}, __('Knowledge scope saved.'))}
                        />
                    )}

                    {/* STEP 3: QUALIFICATION & SCORING */}
                    {tab === 'qualification' && (
                        <DemoQualificationPanel
                            webinar={webinar}
                            meta={meta}
                            savedMeta={savedMeta}
                            setMeta={setMeta}
                            saving={savingMeta}
                            onSave={() => patchAgent({}, __('Qualification & scoring saved.'))}
                        />
                    )}

                    {/* STEP 4: WEBSITE EMBED SCRIPT & CRM */}
                    {tab === 'embed' && (
                        <DemoEmbedCrmPanel
                            workspace={workspace}
                            webinar={webinar}
                            meta={meta}
                            savedMeta={savedMeta}
                            setMeta={setMeta}
                            savingMeta={savingMeta}
                            onSaveAll={() => patchAgent({ mcp_policy: mcpPolicy }, __('Settings saved.'))}
                            mcpPolicy={mcpPolicy}
                            savedMcpPolicy={savedMcpPolicy}
                            setMcpPolicy={setMcpPolicy}
                        />
                    )}

                    {/* LEADS & INSIGHTS */}
                    {tab === 'insights' && (
                        <DemoInsightsPanel workspace={workspace} webinar={webinar} onUpdated={reload} />
                    )}
                    </SideSubMenuLayout>
                    <ShareAgentDialog
                        open={shareOpen}
                        onOpenChange={setShareOpen}
                        workspaceId={workspace.id}
                        webinar={webinar}
                        onSaved={() => reload()}
                        onActivate={!isActive ? toggleActivation : null}
                    />
                </>
            )}
        </>
    );
}
