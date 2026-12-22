import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { IconBell as Bell, IconBook as BookOpen, IconCalendar as Calendar, IconCheck as Check, IconChevronDown as ChevronDown, IconChevronRight as ChevronRight, IconCopy as Copy, IconExternalLink as ExternalLink, IconFlame as Flame, IconWorld as Globe, IconSchool as GraduationCap, IconPlug as Plug, IconPlus as Plus, IconRadio as Radio, IconRefresh as RefreshCw, IconDeviceFloppy as Save, IconSend as Send, IconAdjustmentsHorizontal as SlidersHorizontal, IconTrash as Trash2 } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { api, cn, humanError } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { DateTimePicker, TimeInput } from '../ui/date-picker';
import { Input, Label, NumberInput } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { timezoneOptions } from '../ui/schedule-options';
import { Select } from '../ui/select';
import { Switch } from '../ui/switch';

const SCHEDULE_OPTIONS = () => [
    { value: 'evergreen', label: __('Available 24/7 (on demand)') },
    { value: 'fixed', label: __('Fixed date and time') },
    { value: 'both', label: __('Fixed date + on demand') },
];

const CMS_GUIDES = () => [
    {
        id: 'wordpress',
        label: 'WordPress',
        steps: [
            __('Install the free WPCode plugin (or open Appearance › Footer).'),
            __('Go to Code Snippets › Header & Footer and paste the code into the Footer box.'),
            __('Click Save Changes and refresh your site — your demo button is live.'),
        ],
    },
    {
        id: 'webflow',
        label: 'Webflow',
        steps: [
            __('Open Project Settings › Custom Code in Webflow.'),
            __('Paste the code inside the Footer Code field.'),
            __('Click Save Changes and publish your site.'),
        ],
    },
    {
        id: 'shopify',
        label: 'Shopify',
        steps: [
            __('In Shopify, open Online Store › Themes › … › Edit code.'),
            __('Open theme.liquid and paste the line right before the closing </body> tag.'),
            __('Click Save — the demo button is now live across your store.'),
        ],
    },
    {
        id: 'wix',
        label: 'Wix / Framer',
        steps: [
            __('Open Settings › Custom Code (Wix) or Site Settings › Custom Code (Framer).'),
            __('Add a new snippet placed at Body - end on all pages.'),
            __('Save and publish your website.'),
        ],
    },
    {
        id: 'html',
        label: __('Other site (HTML)'),
        steps: [
            __('Open your website main layout file (e.g. index.html or global template).'),
            __('Paste the line right before the closing </body> tag.'),
            __('Deploy your site — no extra setup is required.'),
        ],
    },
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

const ONBOARDING_RECIPES = () => [
    {
        id: 'slack-onboarding',
        label: __('Slack recap (onboarding done)'),
        action: {
            trigger: 'funnel_end',
            only_hot: false,
            toolkit: 'slack',
            tool: '',
            params: {
                text: 'Onboarding terminé ({qualification_score}/100) : {first_name} ({email}) — {summary}',
            },
        },
    },
    {
        id: 'sheets-onboarding',
        label: __('Google Sheets tracking row'),
        action: {
            trigger: 'funnel_end',
            only_hot: false,
            toolkit: 'googlesheets',
            tool: '',
            params: {
                email: '{email}',
                first_name: '{first_name}',
                score: '{qualification_score}',
                summary: '{summary}',
            },
        },
    },
    {
        id: 'teams-onboarding',
        label: __('Teams alert (onboarding done)'),
        action: {
            trigger: 'funnel_end',
            only_hot: false,
            toolkit: 'microsoft_teams',
            tool: '',
            params: {
                message: 'Onboarding terminé ({qualification_score}/100) : {first_name} ({email}) — {summary}',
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
 * Step 4: Calm, low-noise Publishing + CRM & Live Tools panel.
 * - Tabbed publish card (Direct link default vs Website embed)
 * - Compact CRM & Live Tools card (no redundant empty banners or dashed boxes)
 * - Single unified save bar at the bottom
 */
export function DemoEmbedCrmPanel({
    workspace,
    webinar,
    meta,
    savedMeta,
    setMeta,
    savingMeta,
    onSaveAll,
    mcpPolicy,
    savedMcpPolicy,
    setMcpPolicy,
}) {
    const { user } = useSession();
    const [publishTab, setPublishTab] = useState('link');
    const [showCmsGuide, setShowCmsGuide] = useState(false);
    const [showSchedule, setShowSchedule] = useState(meta.schedule_mode !== 'evergreen' || Boolean(meta.max_seats));
    const [cmsGuide, setCmsGuide] = useState('wordpress');
    const [expandedParams, setExpandedParams] = useState({});
    const [toolsByToolkit, setToolsByToolkit] = useState({});
    const [loadingToolkit, setLoadingToolkit] = useState({});
    const [toolErrors, setToolErrors] = useState({});

    const agentMode = webinar?.agent_mode || meta?.agent_mode || 'sales';
    const isOnboarding = agentMode === 'onboarding';
    const isWebinar = agentMode === 'webinar';
    const isActive = webinar && (webinar.status === 'live' || webinar.status === 'scheduled' || webinar.status === 'published');
    const hotThreshold = Number(meta.hot_score_threshold ?? webinar?.hot_score_threshold ?? 70);
    const isFloating = meta.embed_config?.floating !== false;
    const visibility = meta.visibility || webinar?.visibility || (isOnboarding ? 'workspace' : 'public');
    const externalEnabled = visibility === 'public' || visibility === 'both';
    const showInCatalogue = meta.live_demo_config?.show_in_catalogue !== false;
    const defaultBtnLabel = isOnboarding
        ? __('Guided onboarding')
        : isWebinar
            ? __('Register for webinar')
            : __('Book a live demo');
    const recurrence = meta.webinar_config?.recurrence || { type: 'none', days: [2, 4], time: '17:00', skip_holidays: false };
    const webinarScheduleKind = meta.schedule_mode === 'evergreen'
        ? 'evergreen'
        : recurrence.type === 'weekly'
            ? 'weekly'
            : 'single';
    const upcomingOccurrences = Array.isArray(webinar?.upcoming_occurrences) ? webinar.upcoming_occurrences : [];

    const setRecurrence = (patch) => {
        setMeta((m) => ({
            ...m,
            webinar_config: {
                ...(m.webinar_config || { deck_pages: [], qa_duration_min: 5 }),
                recurrence: {
                    type: 'none',
                    days: [2, 4],
                    time: '17:00',
                    skip_holidays: false,
                    ...(m.webinar_config?.recurrence || {}),
                    ...patch,
                },
            },
        }));
    };

    const setWebinarScheduleKind = (kind) => {
        if (kind === 'evergreen') {
            setMeta((m) => ({
                ...m,
                schedule_mode: 'evergreen',
                webinar_config: {
                    ...(m.webinar_config || { deck_pages: [], qa_duration_min: 5 }),
                    recurrence: {
                        ...(m.webinar_config?.recurrence || { days: [2, 4], time: '17:00', skip_holidays: false }),
                        type: 'none',
                    },
                },
            }));
        } else if (kind === 'weekly') {
            setMeta((m) => ({
                ...m,
                schedule_mode: 'fixed',
                webinar_config: {
                    ...(m.webinar_config || { deck_pages: [], qa_duration_min: 5 }),
                    recurrence: {
                        days: [2, 4],
                        time: '17:00',
                        skip_holidays: false,
                        ...(m.webinar_config?.recurrence || {}),
                        type: 'weekly',
                    },
                },
            }));
        } else {
            setMeta((m) => ({
                ...m,
                schedule_mode: 'fixed',
                webinar_config: {
                    ...(m.webinar_config || { deck_pages: [], qa_duration_min: 5 }),
                    recurrence: {
                        ...(m.webinar_config?.recurrence || { days: [2, 4], time: '17:00', skip_holidays: false }),
                        type: 'none',
                    },
                },
            }));
        }
    };

    const toggleWeekDay = (isoDay) => {
        const current = Array.isArray(recurrence.days) ? recurrence.days : [2, 4];
        const exists = current.includes(isoDay);
        const next = exists ? current.filter((d) => d !== isoDay) : [...current, isoDay].sort((a, b) => a - b);
        if (next.length === 0) return;
        setRecurrence({ days: next });
    };

    const embedScriptTag = `<script src="${webinar.embed_script_url || `${window.location.origin}/embed/demo.js`}" data-demo="${webinar.slug}" data-label="${(meta.embed_config?.button_label || defaultBtnLabel).replace(/"/g, '&quot;')}"${!isFloating ? ' data-floating="false"' : ''}${meta.embed_config?.position === 'bottom-left' ? ' data-position="bottom-left"' : ''} async></script>`;
    const triggerButtonSnippet = `<button data-demo-trigger="${webinar.slug}">${meta?.embed_config?.button_label || defaultBtnLabel}</button>`;

    const embedDirty = Boolean(savedMeta && (
        JSON.stringify(meta.embed_config || {}) !== JSON.stringify(savedMeta.embed_config || {})
        || JSON.stringify(meta.webinar_config?.recurrence || {}) !== JSON.stringify(savedMeta.webinar_config?.recurrence || {})
        || meta.visibility !== savedMeta.visibility
        || Boolean(meta.listed) !== Boolean(savedMeta.listed)
        || Boolean(meta.live_demo_config?.show_in_catalogue !== false) !== Boolean(savedMeta.live_demo_config?.show_in_catalogue !== false)
        || meta.schedule_mode !== savedMeta.schedule_mode
        || meta.starts_at !== savedMeta.starts_at
        || meta.max_seats !== savedMeta.max_seats
        || meta.timezone !== savedMeta.timezone
    ));

    const mcpDirty = Boolean(
        JSON.stringify(mcpPolicy || { funnel_actions: [], live_tools: [] })
        !== JSON.stringify(savedMcpPolicy || { funnel_actions: [], live_tools: [] }),
    );

    const anyDirty = embedDirty || mcpDirty;

    const copyText = (text, msg = __('Copied to clipboard.')) => {
        navigator.clipboard?.writeText(text)
            .then(() => toast.success(msg))
            .catch(() => {});
    };

    const copyDevInstructions = () => {
        const lines = [
            'Bonjour,',
            '',
            `Peux-tu installer le bouton de démo interactive "${webinar.title}" sur notre site ?`,
            '',
            '1. Colle cette ligne juste avant la balise fermante </body> du site :',
            embedScriptTag,
            ...(isFloating ? [] : [
                '',
                '2. Ajoute cet attribut sur notre bouton "Demander une démo" existant :',
                triggerButtonSnippet,
            ]),
            '',
            `Lien direct de test : ${webinar.public_url}`,
            'Merci !',
        ];
        copyText(lines.join('\n'), __('Ready-to-send developer instructions copied.'));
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

    const guides = CMS_GUIDES();
    const activeGuide = guides.find((g) => g.id === cmsGuide) || guides[0];

    return (
        <div className="grid gap-5" data-testid="demo-step-embed">
            {/* ONBOARDING INTERNAL E-LEARNING DISTRIBUTION CARD */}
            {isOnboarding && (
                <Card className="grid gap-4 p-5 sm:p-6" data-testid="onboarding-elearning-card">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h2 className="flex items-center gap-2 text-base font-semibold text-[var(--ds-text-primary)]">
                                <GraduationCap className="size-4 text-[var(--ds-brand)]" />{__('Internal E-learning access (employees)')}
                            </h2>
                            <p className="mt-0.5 text-xs text-[var(--ds-text-secondary)]">
                                {__('Employees launch this guided session with 1 click using their workspace account — no sign-up form needed.')}
                            </p>
                        </div>
                        <Button variant="outline" size="sm" asChild>
                            <Link to="/app/courses">
                                <BookOpen className="size-3.5" />{__('Attach to a course')}
                            </Link>
                        </Button>
                    </div>

                    <div className="flex items-start justify-between gap-4 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-3.5">
                        <div className="grid gap-0.5">
                            <p className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Show directly in the employee Catalogue')}</p>
                            <p className="text-xs text-[var(--ds-text-secondary)]">
                                {__('Displays this onboarding agent in the Learn › Catalogue section so any team member can start it directly, even outside a course.')}
                            </p>
                        </div>
                        <Switch
                            checked={showInCatalogue}
                            onCheckedChange={(checked) => setMeta((m) => ({
                                ...m,
                                live_demo_config: { ...(m.live_demo_config || {}), show_in_catalogue: checked },
                            }))}
                            aria-label={__('Show directly in the employee Catalogue')}
                            data-testid="onboarding-show-catalogue-switch"
                        />
                    </div>

                    <div className="flex items-start justify-between gap-4 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-3.5">
                        <div className="grid gap-0.5">
                            <p className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Also enable external link & SaaS website embed')}</p>
                            <p className="text-xs text-[var(--ds-text-secondary)]">
                                {__('For SaaS teams: generate a public link and single-line embed script to place this onboarding agent inside your own web product.')}
                            </p>
                        </div>
                        <Switch
                            checked={externalEnabled}
                            onCheckedChange={(checked) => setMeta((m) => ({
                                ...m,
                                visibility: checked ? 'both' : 'workspace',
                            }))}
                            aria-label={__('Also enable external link & SaaS website embed')}
                            data-testid="onboarding-external-toggle"
                        />
                    </div>
                </Card>
            )}

            {/* WEBINAR SCHEDULING CARD (PROMINENT IN WEBINAR MODE) */}
            {isWebinar && (
                <Card className="grid gap-4 p-5 sm:p-6" data-testid="webinar-schedule-card">
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h2 className="flex items-center gap-2 text-base font-semibold text-[var(--ds-text-primary)]">
                                <Calendar className="size-4 text-[var(--ds-brand)]" />
                                {__('Webinar schedule & reminders')}
                            </h2>
                            <p className="mt-0.5 text-xs text-[var(--ds-text-secondary)]">
                                {__('Schedule a single date, weekly recurring sessions or make the webinar available on demand.')}
                            </p>
                        </div>
                        <div className="inline-flex rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/60 p-1" role="radiogroup" aria-label={__('Schedule cadence')}>
                            {[
                                ['single', __('Single date')],
                                ['weekly', __('Weekly recurring')],
                                ['evergreen', __('On demand')],
                            ].map(([id, label]) => (
                                <button
                                    key={id}
                                    type="button"
                                    role="radio"
                                    aria-checked={webinarScheduleKind === id}
                                    data-testid={`webinar-cadence-${id}`}
                                    onClick={() => setWebinarScheduleKind(id)}
                                    className={cn(
                                        'rounded-lg px-2.5 py-1 text-xs font-medium transition-all',
                                        webinarScheduleKind === id
                                            ? 'bg-[var(--ds-surface-2)] text-[var(--ds-text-primary)]'
                                            : 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                                    )}
                                >
                                    {label}
                                </button>
                            ))}
                        </div>
                    </div>

                    {webinarScheduleKind === 'single' && (
                        <div className="grid gap-3 sm:grid-cols-3">
                            <div className="grid gap-1.5">
                                <Label htmlFor="wb-start">{__('Start date & time')}</Label>
                                <DateTimePicker id="wb-start" value={meta.starts_at} onChange={(starts_at) => setMeta((m) => ({ ...m, starts_at }))} />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="wb-tz">{__('Time zone')}</Label>
                                <Select id="wb-tz" value={meta.timezone} onValueChange={(timezone) => setMeta((m) => ({ ...m, timezone }))} options={timezoneOptions({ current: meta.timezone })} />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="wb-seats">{__('Max seats')}</Label>
                                <NumberInput
                                    id="wb-seats"
                                    min={1}
                                    max={100000}
                                    value={meta.max_seats}
                                    onChange={(e) => setMeta((m) => ({ ...m, max_seats: e.target.value }))}
                                    placeholder={__('Unlimited')}
                                />
                            </div>
                        </div>
                    )}

                    {webinarScheduleKind === 'weekly' && (
                        <div className="grid gap-4">
                            <div className="grid gap-2">
                                <Label>{__('Days of the week')}</Label>
                                <div className="flex flex-wrap items-center gap-1.5" data-testid="webinar-weekly-days">
                                    {[
                                        [1, __('Mon')],
                                        [2, __('Tue')],
                                        [3, __('Wed')],
                                        [4, __('Thu')],
                                        [5, __('Fri')],
                                        [6, __('Sat')],
                                        [7, __('Sun')],
                                    ].map(([isoDay, dayLabel]) => {
                                        const selected = (recurrence.days || []).includes(isoDay);
                                        return (
                                            <button
                                                key={isoDay}
                                                type="button"
                                                aria-pressed={selected}
                                                data-testid={`webinar-day-${isoDay}`}
                                                onClick={() => toggleWeekDay(isoDay)}
                                                className={cn(
                                                    'inline-flex hit h-8 min-w-[2.75rem] items-center justify-center rounded-lg border px-2.5 text-xs font-medium transition-colors',
                                                    selected
                                                        ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)] text-[var(--ds-on-brand)]'
                                                        : 'border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                                )}
                                            >
                                                {dayLabel}
                                            </button>
                                        );
                                    })}
                                </div>
                            </div>
                            <div className="grid gap-3 sm:grid-cols-3">
                                <div className="grid gap-1.5">
                                    <Label htmlFor="wb-rec-time">{__('Session time')}</Label>
                                    <TimeInput id="wb-rec-time" aria-label={__('Session time')} value={recurrence.time || '17:00'} onChange={(time) => setRecurrence({ time })} />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="wb-rec-tz">{__('Time zone')}</Label>
                                    <Select id="wb-rec-tz" value={meta.timezone} onValueChange={(timezone) => setMeta((m) => ({ ...m, timezone }))} options={timezoneOptions({ current: meta.timezone })} />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="wb-rec-seats">{__('Max seats')}</Label>
                                    <NumberInput
                                        id="wb-rec-seats"
                                        min={1}
                                        max={100000}
                                        value={meta.max_seats}
                                        onChange={(e) => setMeta((m) => ({ ...m, max_seats: e.target.value }))}
                                        placeholder={__('Unlimited')}
                                    />
                                </div>
                            </div>
                            <div className="flex items-center justify-between gap-3 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 px-3.5 py-2.5">
                                <div>
                                    <p className="text-xs font-medium text-[var(--ds-text-primary)]">{__('Skip public holidays')}</p>
                                    <p className="text-[12px] text-[var(--ds-text-secondary)]">{__('Automatically skips French statutory public holidays when computing upcoming dates.')}</p>
                                </div>
                                <Switch
                                    checked={Boolean(recurrence.skip_holidays)}
                                    onCheckedChange={(skip_holidays) => setRecurrence({ skip_holidays })}
                                    aria-label={__('Skip public holidays')}
                                />
                            </div>
                        </div>
                    )}

                    {upcomingOccurrences.length > 0 && webinarScheduleKind !== 'evergreen' && (
                        <div className="flex flex-wrap items-center gap-1.5 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/35 px-3.5 py-2.5 text-xs">
                            <span className="font-medium text-[var(--ds-text-secondary)]">{__('Upcoming sessions:')}</span>
                            {upcomingOccurrences.slice(0, 3).map((occ) => (
                                <Badge key={occ.starts_at} variant="outline">{occ.local_label}</Badge>
                            ))}
                        </div>
                    )}

                    <div className="flex flex-wrap items-center gap-2 border-t border-[var(--ds-border-divider)] pt-3 text-[12px] text-[var(--ds-text-secondary)]">
                        <span className="inline-flex items-center gap-1 font-medium text-[var(--ds-text-primary)]">
                            <Bell className="size-3.5 text-[var(--ds-brand)]" />{__('Automated emails:')}
                        </span>
                        <Badge variant="outline">{__('Confirmation + .ics')}</Badge>
                        {webinarScheduleKind !== 'evergreen' && (
                            <>
                                <Badge variant="outline">{__('24h before')}</Badge>
                                <Badge variant="outline">{__('1h before')}</Badge>
                                <Badge variant="outline">{__('10 min before')}</Badge>
                                <Badge variant="outline">{__('At start')}</Badge>
                            </>
                        )}
                        <Badge variant="outline">{__('Replay & Q&A')}</Badge>
                    </div>

                    {/* the public list of the site is the platform's: only the super-admin sees this switch */}
                    {user?.role === 'admin' && (
                        <div className="flex items-start justify-between gap-4 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40 p-3.5">
                            <div className="grid gap-0.5">
                                <p className="text-sm font-medium text-[var(--ds-text-primary)]">{__('Show in the webinar list of the site')}</p>
                                <p className="text-xs text-[var(--ds-text-secondary)]">
                                    {__('Shown on /webinaires while it is public and scheduled or live. Otherwise it can only be reached by its link.')}
                                </p>
                            </div>
                            <Switch
                                checked={Boolean(meta.listed)}
                                onCheckedChange={(listed) => setMeta((m) => ({ ...m, listed }))}
                                aria-label={__('Show in the webinar list of the site')}
                                data-testid="webinar-listed-switch"
                            />
                        </div>
                    )}
                </Card>
            )}

            {/* CARD 1: SHARE OR EMBED (TABBED — ZERO VISUAL CLUTTER) */}
            {(!isOnboarding || externalEnabled) && (
            <Card className="grid gap-4 p-5 sm:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <h2 className="flex items-center gap-2 text-base font-semibold text-[var(--ds-text-primary)]">
                        <Globe className="size-4 text-[var(--ds-brand)]" />
                        {isOnboarding
                            ? __('External SaaS link & embed')
                            : isWebinar
                                ? __('Share your webinar')
                                : __('Share your demo')}
                    </h2>

                    <div
                        className="inline-flex rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/60 p-1"
                        role="tablist"
                        aria-label={__('Share your demo')}
                        data-testid="publish-mode-switch"
                    >
                        <button
                            type="button"
                            role="tab"
                            aria-selected={publishTab === 'link'}
                            onClick={() => setPublishTab('link')}
                            data-testid="publish-tab-link"
                            className={cn(
                                'rounded-lg px-3 py-1.5 text-xs font-medium transition-all',
                                publishTab === 'link'
                                    ? 'bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]'
                                    : 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                            )}
                        >
                            {__('Direct link')}
                        </button>
                        <button
                            type="button"
                            role="tab"
                            aria-selected={publishTab === 'embed'}
                            onClick={() => setPublishTab('embed')}
                            data-testid="publish-tab-embed"
                            className={cn(
                                'rounded-lg px-3 py-1.5 text-xs font-medium transition-all',
                                publishTab === 'embed'
                                    ? 'bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]'
                                    : 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                            )}
                        >
                            {__('Embed on website')}
                        </button>
                    </div>
                </div>

                {publishTab === 'link' ? (
                    <div className="grid gap-2.5" data-testid="publish-panel-link">
                        <div className="flex flex-wrap items-center gap-2">
                            <Input value={webinar.public_url} readOnly className="min-w-0 flex-1 font-mono text-xs" />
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
                        <p className="text-xs text-[var(--ds-text-secondary)]">
                            {isActive
                                ? __('Share this link by email, on LinkedIn or behind any button on your site — no code needed.')
                                : __('Activate your agent above so prospects can open this page.')}
                        </p>
                    </div>
                ) : (
                    <div className="grid gap-4" data-testid="publish-panel-embed">
                        {/* Appearance */}
                        <div className="grid gap-3">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <Label className="text-xs font-medium text-[var(--ds-text-secondary)]">{__('Appearance')}</Label>
                                <div className="inline-flex rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/50 p-0.5 text-xs" role="radiogroup" aria-label={__('Floating launcher')}>
                                    <button
                                        type="button"
                                        role="radio"
                                        aria-checked={isFloating}
                                        onClick={() => setMeta((m) => ({ ...m, embed_config: { ...m.embed_config, floating: true } }))}
                                        data-testid="embed-mode-floating"
                                        className={cn(
                                            'rounded-md px-2.5 py-1 font-medium transition-colors',
                                            isFloating ? 'bg-[var(--ds-surface-2)] text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                                        )}
                                    >
                                        {__('Floating button')}
                                    </button>
                                    <button
                                        type="button"
                                        role="radio"
                                        aria-checked={!isFloating}
                                        onClick={() => setMeta((m) => ({ ...m, embed_config: { ...m.embed_config, floating: false } }))}
                                        data-testid="embed-mode-existing"
                                        className={cn(
                                            'rounded-md px-2.5 py-1 font-medium transition-colors',
                                            !isFloating ? 'bg-[var(--ds-surface-2)] text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]',
                                        )}
                                    >
                                        {__('My existing buttons')}
                                    </button>
                                </div>
                            </div>

                            {isFloating && (
                                <div className="grid gap-3 sm:grid-cols-[1fr_180px_auto] sm:items-end">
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
                                        <span className="text-[12px] text-[var(--ds-text-muted)]">{__('Live preview')}</span>
                                        <span className="inline-flex h-9 items-center gap-1.5 rounded-full bg-[var(--ds-brand)] px-3.5 text-xs font-medium text-[var(--ds-on-brand)]">
                                            <Radio className="size-3.5" aria-hidden />
                                            {meta.embed_config?.button_label?.trim() || __('Book a live demo')}
                                        </span>
                                    </div>
                                </div>
                            )}
                        </div>

                        {/* One-line install code */}
                        <div className="grid gap-2 border-t border-[var(--ds-border-divider)] pt-4">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <Label className="text-xs font-medium text-[var(--ds-text-secondary)]">{__('Install code (1 line)')}</Label>
                                <div className="flex flex-wrap items-center gap-1.5">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() => copyText(embedScriptTag, __('Embed script copied.'))}
                                        data-testid="copy-embed-script-btn"
                                    >
                                        <Copy className="size-3.5" />{__('Copy code')}
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        onClick={copyDevInstructions}
                                        data-testid="copy-dev-brief-btn"
                                    >
                                        <Send className="size-3.5" />{__('Send to developer')}
                                    </Button>
                                </div>
                            </div>
                            <pre className="overflow-x-auto rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/60 p-3 font-mono text-xs text-[var(--ds-text-primary)]">
                                <code>{embedScriptTag}</code>
                            </pre>
                        </div>

                        {/* Button attribute snippet only when binding existing buttons */}
                        {!isFloating && (
                            <div className="grid gap-2" data-testid="embed-step-bind-button">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <Label className="text-xs font-medium text-[var(--ds-text-secondary)]">{__('Attribute on your existing button')}</Label>
                                    <Button type="button" variant="outline" size="sm" onClick={() => copyText(triggerButtonSnippet, __('Button attribute copied.'))}>
                                        <Copy className="size-3.5" />{__('Copy snippet')}
                                    </Button>
                                </div>
                                <pre className="overflow-x-auto rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/60 p-3 font-mono text-xs text-[var(--ds-text-primary)]">
                                    <code>{triggerButtonSnippet}</code>
                                </pre>
                            </div>
                        )}

                        {/* Collapsible CMS guide — hidden until needed */}
                        <div>
                            <button
                                type="button"
                                onClick={() => setShowCmsGuide((v) => !v)}
                                aria-expanded={showCmsGuide}
                                data-testid="toggle-cms-guide-btn"
                                className="inline-flex items-center gap-1.5 text-xs font-medium text-[var(--ds-text-secondary)] hover:text-[var(--ds-text-primary)]"
                            >
                                {showCmsGuide ? <ChevronDown className="size-3.5 text-[var(--ds-text-muted)]" /> : <ChevronRight className="size-3.5 text-[var(--ds-text-muted)]" />}
                                {__('How to install? (WordPress, Webflow, Shopify, Wix…)')}
                            </button>
                            {showCmsGuide && (
                                <div className="mt-2.5 grid gap-3 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/35 p-3.5" data-testid="embed-platform-guides">
                                    <div className="flex flex-wrap items-center gap-1.5" role="tablist">
                                        {guides.map((g) => {
                                            const active = activeGuide.id === g.id;
                                            return (
                                                <button
                                                    key={g.id}
                                                    type="button"
                                                    role="tab"
                                                    aria-selected={active}
                                                    onClick={() => setCmsGuide(g.id)}
                                                    data-testid={`cms-guide-${g.id}`}
                                                    className={cn(
                                                        'rounded-full border px-2.5 py-1 text-xs font-medium transition-colors',
                                                        active
                                                            ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)] text-[var(--ds-on-brand)]'
                                                            : 'border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] text-[var(--ds-text-secondary)] hover:border-[var(--ds-border)] hover:text-[var(--ds-text-primary)]',
                                                    )}
                                                >
                                                    {g.label}
                                                </button>
                                            );
                                        })}
                                    </div>
                                    <ol className="grid gap-1.5 text-xs leading-relaxed text-[var(--ds-text-secondary)]" data-testid="cms-guide-steps">
                                        {activeGuide.steps.map((stepText, idx) => (
                                            <li key={idx} className="flex items-start gap-2">
                                                <span className="mt-0.5 grid size-4 shrink-0 place-items-center rounded-full bg-[var(--ds-surface-1)] text-[12px] font-semibold tabular-nums text-[var(--ds-text-secondary)] ring-1 ring-[var(--ds-border-divider)]">
                                                    {idx + 1}
                                                </span>
                                                <span>{stepText}</span>
                                            </li>
                                        ))}
                                    </ol>
                                </div>
                            )}
                        </div>
                    </div>
                )}

                {/* Subtle optional scheduling disclosure (Sales mode only — Webinar has its dedicated card above) */}
                {!isOnboarding && !isWebinar && (
                <div className="border-t border-[var(--ds-border-divider)] pt-3">
                    <button
                        type="button"
                        onClick={() => setShowSchedule((v) => !v)}
                        aria-expanded={showSchedule}
                        className="inline-flex items-center gap-1.5 text-xs text-[var(--ds-text-muted)] transition-colors hover:text-[var(--ds-text-primary)]"
                    >
                        {showSchedule ? <ChevronDown className="size-3.5" /> : <ChevronRight className="size-3.5" />}
                        {__('Scheduling & seats (webinar mode)')}
                    </button>
                    {showSchedule && (
                        <div className="mt-3 grid gap-3 sm:grid-cols-2">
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
                )}
            </Card>
            )}

            {/* CARD 2: CRM & CONNECTED APPS (ZERO REDUNDANT BANNERS OR EMPTY BOXES) */}
            <Card className="grid gap-5 p-5 sm:p-6" data-testid="webinar-mcp-policy">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div className="min-w-0 flex-1">
                        <h2 className="flex items-center gap-2 text-base font-semibold text-[var(--ds-text-primary)]">
                            <Plug className="size-4 text-[var(--ds-brand)]" />
                            {isOnboarding ? __('Notifications & connected apps') : __('CRM & connected apps')}
                        </h2>
                        <p className="mt-0.5 text-xs text-[var(--ds-text-secondary)]">
                            {isOnboarding
                                ? __('Notify your team on Slack/Teams or log completed onboarding sessions automatically.')
                                : __('Sync qualified leads automatically and allow actions during live calls.')}
                        </p>
                    </div>
                    <Button variant="outline" size="sm" className="shrink-0" asChild>
                        <Link to="/app/integrations">
                            <Plug className="size-3.5" />{__('Connect my apps')}
                        </Link>
                    </Button>
                </div>

                {activeConnected.length > 0 && (
                    <div className="flex flex-wrap items-center gap-1.5">
                        <span className="text-xs text-[var(--ds-text-muted)]">{__('Connected apps:')}</span>
                        {activeConnected.map((ct) => (
                            <Badge key={ct.toolkit} variant="success">
                                {ct.name || ct.toolkit}
                            </Badge>
                        ))}
                    </div>
                )}

                {/* After the demo: CRM & team alerts */}
                <div className="grid gap-2.5 border-t border-[var(--ds-border-divider)] pt-4">
                    <div className="flex items-center justify-between gap-2">
                        <h3 className="text-sm font-medium text-[var(--ds-text-primary)]">{__('After the demo (CRM & alerts)')}</h3>
                        <Button
                            type="button"
                            variant="ghost"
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
                            <Plus className="size-3.5" />{__('Other')}
                        </Button>
                    </div>

                    <div className="flex flex-wrap items-center gap-1.5" data-testid="crm-starter-recipes">
                        {(isOnboarding ? ONBOARDING_RECIPES() : CRM_RECIPES()).map((recipe) => (
                            <button
                                key={recipe.id}
                                type="button"
                                onClick={() => addRecipe(recipe)}
                                data-testid={`crm-recipe-${recipe.id}`}
                                className="rounded-full border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-2.5 py-1 text-xs text-[var(--ds-text-secondary)] transition-colors hover:border-[var(--ds-brand)]/30 hover:bg-[var(--ds-brand)]/5 hover:text-[var(--ds-text-primary)]"
                            >
                                + {recipe.label}
                            </button>
                        ))}
                    </div>

                    {(mcpPolicy.funnel_actions || []).length > 0 && (
                        <div className="mt-1 grid gap-2.5" data-testid="crm-funnel-actions-list">
                            {(mcpPolicy.funnel_actions || []).map((act, i) => {
                                const discovered = toolsByToolkit[act.toolkit] || [];
                                const selectedToolObj = discovered.find((t) => t.name === act.tool);
                                const paramEntries = Object.entries(act.params || {});
                                const paramsOpen = Boolean(expandedParams[i]);
                                return (
                                    <div key={`fa-${i}`} className="grid gap-3 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-3.5">
                                        <div className="grid gap-2 sm:grid-cols-[220px_155px_1fr_auto] sm:items-center">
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
                                                    <div className="flex items-center justify-between gap-2 rounded-md border border-[var(--ds-danger)]/40 bg-[var(--ds-danger)]/5 px-3 py-1.5 text-xs text-[var(--ds-danger)]">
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
                                                className="text-[var(--ds-danger)]"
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
                                            <p className="text-xs text-[var(--ds-text-secondary)]">{selectedToolObj.description}</p>
                                        )}

                                        <div className="flex flex-wrap items-center justify-between gap-2 border-t border-[var(--ds-border-divider)]/70 pt-2.5">
                                            <div className="flex flex-wrap items-center gap-2">
                                                {act.trigger === 'funnel_end' && (
                                                    <button
                                                        type="button"
                                                        onClick={() => updateFunnelAction(i, { only_hot: !act.only_hot })}
                                                        data-testid={`funnel-only-hot-${i}`}
                                                        className={cn(
                                                            'inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-medium transition-colors',
                                                            act.only_hot
                                                                ? 'border-[var(--ds-brand)]/35 bg-[var(--ds-brand)]/10 text-[var(--ds-brand)] hover:bg-[var(--ds-brand)]/15'
                                                                : 'border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/50 text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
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
                                                className="inline-flex items-center gap-1.5 text-xs font-medium text-[var(--ds-text-muted)] transition-colors hover:text-[var(--ds-text-primary)]"
                                            >
                                                <SlidersHorizontal className="size-3.5" />
                                                {paramsOpen
                                                    ? __('Hide sent fields')
                                                    : __('Customize sent fields (:count)', { count: paramEntries.length })}
                                            </button>
                                        </div>

                                        {paramsOpen && (
                                            <div className="grid gap-2 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/35 p-3">
                                                <div className="flex flex-wrap items-center justify-between gap-2">
                                                    <span className="text-[12px] text-[var(--ds-text-muted)]">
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
                                                            className="bg-[var(--ds-surface-1)] font-mono text-xs"
                                                        />
                                                        <Input
                                                            value={String(pVal ?? '')}
                                                            onChange={(e) => updateFunnelParam(i, pKey, pKey, e.target.value)}
                                                            placeholder="{email}"
                                                            className="bg-[var(--ds-surface-1)] text-xs"
                                                        />
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="icon"
                                                            className="text-[var(--ds-danger)]"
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

                {/* During the demo: whitelisted live tools */}
                <div className="grid gap-2.5 border-t border-[var(--ds-border-divider)] pt-4">
                    <div className="flex items-center justify-between gap-2">
                        <div className="flex flex-wrap items-baseline gap-2">
                            <h3 className="text-sm font-medium text-[var(--ds-text-primary)]">{__('During the demo (live tools)')}</h3>
                            <span className="text-xs text-[var(--ds-text-muted)]">{__('Only tools listed here can be used live.')}</span>
                        </div>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            className="shrink-0"
                            data-testid="add-live-tool-btn"
                            onClick={() => addLiveTool(defaultLiveToolkit)}
                        >
                            <Plus className="size-3.5" />{__('Other')}
                        </Button>
                    </div>

                    <div className="flex flex-wrap items-center gap-1.5" data-testid="live-tool-quick-chips">
                        {LIVE_TOOL_CHIPS().map((chip) => (
                            <button
                                key={chip.id}
                                type="button"
                                onClick={() => addLiveTool(chip.toolkit)}
                                className="rounded-full border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-2.5 py-1 text-xs text-[var(--ds-text-secondary)] transition-colors hover:border-[var(--ds-brand)]/30 hover:bg-[var(--ds-brand)]/5 hover:text-[var(--ds-text-primary)]"
                            >
                                + {chip.label}
                            </button>
                        ))}
                    </div>

                    {(mcpPolicy.live_tools || []).length > 0 && (
                        <div className="mt-1 grid gap-2" data-testid="crm-live-tools-list">
                            {(mcpPolicy.live_tools || []).map((lt, i) => {
                                const discovered = toolsByToolkit[lt.toolkit] || [];
                                return (
                                    <div key={`lt-${i}`} className="grid gap-2 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-3 sm:grid-cols-[190px_1fr_auto] sm:items-center">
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
                                            className="text-[var(--ds-danger)]"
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
            </Card>

            {/* SINGLE UNIFIED SAVE BAR FOR STEP 4 */}
            <div
                className={cn(
                    'flex flex-wrap items-center justify-between gap-3 px-4 py-3 transition-shadow',
                    anyDirty
                        ? 'sticky bottom-3 z-20 rounded-[var(--ds-radius-menu)] bg-[var(--ds-surface-popover)] shadow-[var(--ds-shadow-composer)]'
                        : 'rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/40',
                )}
                data-testid="step4-save-bar"
            >
                <div className="flex items-center gap-2 text-xs text-[var(--ds-text-secondary)]">
                    {anyDirty ? (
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
                <Button
                    type="button"
                    variant={anyDirty ? 'default' : 'outline'}
                    busy={savingMeta}
                    onClick={onSaveAll}
                    data-testid="save-step4-btn"
                >
                    <Save className="size-4" aria-hidden />{__('Save changes')}
                </Button>
            </div>
        </div>
    );
}
