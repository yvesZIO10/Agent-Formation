import { useEffect, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import {
    ArrowDown, ArrowLeft, ArrowUp, Calendar, Check, Copy, Download, ExternalLink, Film, ListOrdered, MessageSquarePlus, Plus, Radio, RefreshCw, Save, Sparkles, Trash2, Users,
} from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, EmptyState, Forbidden, LoadError, Loading, PageHeader } from '../common';
import { api, canSeeTeams, dateTimeOf, humanError, useResource } from '../lib';
import { useSession } from '../shell';
import { Button } from '../ui/button';
import { DateTimePicker } from '../ui/date-picker';
import { Dialog, DialogContent, DialogTrigger } from '../ui/dialog';
import { Input, Label, NumberInput, Textarea } from '../ui/input';
import { Badge, Card } from '../ui/misc';
import { timezoneOptions, webinarDurationOptions } from '../ui/schedule-options';
import { Select } from '../ui/select';

const STATUS_META = () => ({
    draft: { label: __('Draft'), variant: 'default' },
    scheduled: { label: __('Scheduled'), variant: 'warning' },
    live: { label: __('Live'), variant: 'success' },
    ended: { label: __('Ended'), variant: 'outline' },
    archived: { label: __('Archived webinar'), variant: 'default' },
});

const SCHEDULE_OPTIONS = () => [
    { value: 'fixed', label: __('Fixed date and time') },
    { value: 'evergreen', label: __('Evergreen (on demand)') },
    { value: 'both', label: __('Fixed date + on demand') },
];

const VOICE_OPTIONS = () => [
    { value: 'brise', label: 'Brise' },
    { value: 'sillage', label: 'Sillage' },
    { value: 'marin', label: 'Marin' },
    { value: 'cedar', label: 'Cedar' },
];

const SLIDE_KIND_OPTIONS = () => [
    { value: 'slide', label: __('Editorial slide') },
    { value: 'tutorial_video', label: __('Library tutorial / video') },
    { value: 'poll', label: __('Interactive poll') },
    { value: 'cta', label: __('Call to action (CTA)') },
];

function formatDateTimeInput(ts) {
    if (!ts) {
        return '';
    }
    const d = new Date(ts * 1000);
    const pad = (n) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

function emptySlide(kind = 'slide') {
    if (kind === 'poll') {
        return {
            kind,
            title: __('Interactive poll'),
            duration_sec: 90,
            speaker_notes: '',
            media_asset_id: null,
            content: { question: '', options: [] },
        };
    }
    if (kind === 'cta') {
        return {
            kind,
            title: __('Next step'),
            duration_sec: 120,
            speaker_notes: '',
            media_asset_id: null,
            content: { heading: '', body: '', button_label: '', button_url: '' },
        };
    }
    return {
        kind,
        title: kind === 'tutorial_video' ? __('Product demo') : __('New slide'),
        duration_sec: kind === 'tutorial_video' ? 180 : 120,
        speaker_notes: '',
        media_asset_id: null,
        content: { heading: '', bullets: [''], highlight: '' },
    };
}

/** Create webinar modal from the list screen. */
function CreateWebinarDialog({ workspace, onCreated }) {
    const [open, setOpen] = useState(false);
    const [title, setTitle] = useState('');
    const [subtitle, setSubtitle] = useState('');
    const [scheduleMode, setScheduleMode] = useState('fixed');
    const [durationMin, setDurationMin] = useState('30');
    const [busy, setBusy] = useState(false);

    const submit = async (e) => {
        e.preventDefault();
        if (!title.trim()) {
            return;
        }
        setBusy(true);
        try {
            const res = await api('POST', `/api/workspaces/${workspace.id}/webinars`, {
                title: title.trim(),
                subtitle: subtitle.trim() || null,
                schedule_mode: scheduleMode,
                duration_min: Number(durationMin) || 30,
                slides: [
                    {
                        kind: 'slide',
                        title: __('Welcome & agenda'),
                        duration_sec: 120,
                        speaker_notes: __('Welcome participants and introduce the webinar agenda.'),
                        content: { heading: title.trim(), bullets: [subtitle.trim() || __('Live presentation and Q&A')] },
                    },
                ],
            });
            setOpen(false);
            setTitle('');
            setSubtitle('');
            toast.success(__('Webinar created.'));
            onCreated?.(res.data);
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setBusy(false);
        }
    };

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button data-testid="new-webinar-btn"><Plus className="size-4" />{__('New webinar')}</Button>
            </DialogTrigger>
            <DialogContent title={__('New live webinar')} description={__('Prepare a presentation hosted live by your AI presenter with its registration funnel.')}>
                <form className="grid gap-4 py-2" onSubmit={submit}>
                    <div className="grid gap-1.5">
                        <Label htmlFor="wb-new-title">{__('Title')}</Label>
                        <Input
                            id="wb-new-title"
                            value={title}
                            onChange={(e) => setTitle(e.target.value)}
                            placeholder={__('e.g. Live product demo: automated invoicing')}
                            maxLength={160}
                            required
                            autoFocus
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="wb-new-sub">{__('Promise')} <span className="font-normal text-label-3">({__('optional')})</span></Label>
                        <Input
                            id="wb-new-sub"
                            value={subtitle}
                            onChange={(e) => setSubtitle(e.target.value)}
                            placeholder={__('One sentence displayed on the registration page')}
                            maxLength={260}
                        />
                    </div>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="grid gap-1.5">
                            <Label>{__('Schedule mode')}</Label>
                            <Select value={scheduleMode} onValueChange={setScheduleMode} options={SCHEDULE_OPTIONS()} />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="wb-new-dur">{__('Duration (min)')}</Label>
                            <Select
                                id="wb-new-dur"
                                value={durationMin}
                                onValueChange={setDurationMin}
                                options={webinarDurationOptions({ current: durationMin })}
                            />
                        </div>
                    </div>
                    <div className="flex justify-end gap-2 pt-2">
                        <Button type="button" variant="outline" onClick={() => setOpen(false)}>{__('Cancel')}</Button>
                        <Button type="submit" busy={busy}>{__('Create')}</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** List of company webinars (/app/webinars). */
export function Webinars() {
    const { role, workspace } = useSession();
    const navigate = useNavigate();
    const { data, error, loading, reload } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/webinars`),
        `webinars-${workspace.id}`,
    );

    if (!canSeeTeams(role)) {
        return <><PageHeader title={__('Webinars')} /><Forbidden /></>;
    }

    const list = data?.data ?? [];
    const statuses = STATUS_META();

    const duplicate = async (wid) => {
        try {
            const res = await api('POST', `/api/workspaces/${workspace.id}/webinars/${wid}/duplicate`);
            toast.success(__('Webinar duplicated.'));
            navigate(`/app/webinars/${res.data.id}`);
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    return (
        <>
            <PageHeader
                title={__('Webinars')}
                description={__('Interactive live webinars hosted by your AI presenter, with registration pages, automated integrations and replays.')}
            >
                <Button
                    variant="outline"
                    onClick={() => navigate('/app/chat', { state: { creationMode: 'webinar', draft: __('Prepare a live webinar about: ') } })}
                >
                    <Sparkles className="size-4" />{__('Draft with the agent')}
                </Button>
                <CreateWebinarDialog workspace={workspace} onCreated={(w) => navigate(`/app/webinars/${w.id}`)} />
            </PageHeader>

            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}

            {data && list.length === 0 && (
                <EmptyState
                    icon={Radio}
                    title={__('No webinar yet')}
                    action={<CreateWebinarDialog workspace={workspace} onCreated={(w) => navigate(`/app/webinars/${w.id}`)} />}
                >
                    {__('Ask the agent to prepare a live demo or training webinar, or build your Run-of-Show here.')}
                </EmptyState>
            )}

            {data && list.length > 0 && (
                <div className="grid gap-3 md:grid-cols-2" data-testid="webinars-list">
                    {list.map((w) => {
                        const st = statuses[w.status] ?? { label: w.status, variant: 'default' };
                        return (
                            <Card key={w.id} className="flex flex-col justify-between gap-4 p-5">
                                <div className="grid gap-2">
                                    <div className="flex items-start justify-between gap-2">
                                        <Link to={`/app/webinars/${w.id}`} className="min-w-0 flex-1 line-clamp-2 text-base font-semibold text-label-1 hover:underline">
                                            {w.title}
                                        </Link>
                                        <Badge className="shrink-0" variant={st.variant}>{st.label}</Badge>
                                    </div>
                                    {w.subtitle && <p className="line-clamp-2 text-sm text-muted-foreground">{w.subtitle}</p>}
                                    <div className="flex flex-wrap items-center gap-x-4 gap-y-1 pt-1 text-xs text-label-2">
                                        <span className="inline-flex items-center gap-1">
                                            <ListOrdered className="size-3.5" />
                                            {__(':n slide(s)', { n: w.slides_count })}
                                        </span>
                                        <span className="inline-flex items-center gap-1">
                                            <Calendar className="size-3.5" />
                                            {w.starts_at ? dateTimeOf(w.starts_at) : (w.schedule_mode === 'evergreen' ? __('On demand') : __('Date to set'))}
                                        </span>
                                        <span className="inline-flex items-center gap-1">
                                            <Users className="size-3.5" />
                                            {__(':n registered', { n: w.registrations_count })}
                                        </span>
                                    </div>
                                </div>
                                <div className="flex items-center justify-between gap-2 border-t border-hairline pt-3">
                                    <span className="min-w-0 flex-1 truncate font-mono text-xs text-label-3">{w.public_path}</span>
                                    <div className="flex shrink-0 items-center gap-1.5">
                                        <Button variant="ghost" size="sm" onClick={() => duplicate(w.id)}>
                                            <Copy className="size-3.5" />{__('Duplicate')}
                                        </Button>
                                        <Button variant="outline" size="sm" asChild>
                                            <Link to={`/app/webinars/${w.id}`}>{__('Open studio')}</Link>
                                        </Button>
                                    </div>
                                </div>
                            </Card>
                        );
                    })}
                </div>
            )}
        </>
    );
}

/** Funnel analytics, chaptered replay publisher & CSV registrant export panel (Lot 10, PR 4). */
function WebinarAudiencePanel({ workspace, webinar, onUpdated }) {
    const [publishingReplay, setPublishingReplay] = useState(false);
    const [exportingCsv, setExportingCsv] = useState(false);
    const { data, error, loading, reload } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/webinars/${webinar.id}/analytics`),
        `webinar-analytics-${workspace.id}-${webinar.id}-${webinar.updated_at}`,
    );

    const report = data?.data ?? null;
    const metrics = report?.metrics ?? {
        registrations: webinar.registrations_count ?? 0,
        attendees: webinar.attendees_count ?? 0,
        show_up_rate: 0,
        cta_clicks: webinar.cta_clicks_count ?? 0,
        cta_rate: 0,
        avg_duration_min: 0,
        questions_count: 0,
    };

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
            });
            if (!response.ok) {
                throw new Error(__('CSV export failed.'));
            }
            const blob = await response.blob();
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `${webinar.slug || 'webinaire'}-inscrits.csv`;
            document.body.appendChild(a);
            a.click();
            a.remove();
            URL.revokeObjectURL(url);
            toast.success(__('Registrants CSV downloaded.'));
        } catch (err) {
            toast.error(err.message || __('CSV export failed.'));
        } finally {
            setExportingCsv(false);
        }
    };

    return (
        <div className="grid gap-4" data-testid="webinar-analytics">
            <Card className="grid gap-4 p-5 sm:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 className="text-base font-semibold">{__('Funnel performance & replay')}</h2>
                        <p className="text-xs text-muted-foreground">
                            {__('Public registration page: :path', { path: webinar.public_path })}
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

                {loading && !report && <Loading />}
                {error && <LoadError error={error} retry={reload} />}

                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                    <div className="rounded-lg border border-hairline p-3">
                        <p className="text-xs text-label-2">{__('Registered')}</p>
                        <p className="mt-1 text-2xl font-semibold tabular-nums">{metrics.registrations}</p>
                    </div>
                    <div className="rounded-lg border border-hairline p-3">
                        <p className="text-xs text-label-2">{__('Attended')}</p>
                        <p className="mt-1 text-2xl font-semibold tabular-nums">
                            {metrics.attendees}
                            <span className="ml-1.5 text-xs font-normal text-label-3">({metrics.show_up_rate}%)</span>
                        </p>
                    </div>
                    <div className="rounded-lg border border-hairline p-3">
                        <p className="text-xs text-label-2">{__('Avg. watch time')}</p>
                        <p className="mt-1 text-2xl font-semibold tabular-nums">{metrics.avg_duration_min} min</p>
                    </div>
                    <div className="rounded-lg border border-hairline p-3">
                        <p className="text-xs text-label-2">{__('Live questions')}</p>
                        <p className="mt-1 text-2xl font-semibold tabular-nums">{metrics.questions_count}</p>
                    </div>
                    <div className="rounded-lg border border-hairline p-3">
                        <p className="text-xs text-label-2">{__('CTA clicks')}</p>
                        <p className="mt-1 text-2xl font-semibold tabular-nums">
                            {metrics.cta_clicks}
                            <span className="ml-1.5 text-xs font-normal text-label-3">({metrics.cta_rate}%)</span>
                        </p>
                    </div>
                </div>

                {webinar.has_replay && webinar.replay && (
                    <div className="flex flex-wrap items-center gap-2 rounded-lg border border-primary/25 bg-primary/5 px-3.5 py-2.5 text-xs text-label-2">
                        <Badge variant="success">{__('Replay ready')}</Badge>
                        <span>{__(':chapters chapter(s) · :qa Q&A pair(s) indexed for courses & assistant.', { chapters: webinar.replay.chapters?.length ?? 0, qa: webinar.replay.qa?.length ?? 0 })}</span>
                    </div>
                )}
            </Card>

            {report?.polls?.length > 0 && (
                <Card className="grid gap-3 p-5">
                    <h3 className="text-sm font-semibold">{__('Poll results')}</h3>
                    <div className="grid gap-3 sm:grid-cols-2">
                        {report.polls.map((poll) => (
                            <div key={poll.slide_id} className="grid gap-2 rounded-lg border border-hairline p-3 text-sm">
                                <p className="font-medium">{poll.question}</p>
                                {(poll.options || []).map((opt) => {
                                    const pct = poll.total_votes > 0 ? Math.round((opt.votes / poll.total_votes) * 100) : 0;
                                    return (
                                        <div key={opt.index} className="grid gap-0.5 text-xs">
                                            <div className="flex justify-between text-label-2">
                                                <span>{opt.label}</span>
                                                <span className="tabular-nums">{opt.votes} ({pct}%)</span>
                                            </div>
                                            <div className="h-1.5 overflow-hidden rounded-full bg-fill-2">
                                                <div className="h-full rounded-full bg-primary" style={{ width: `${pct}%` }} />
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        ))}
                    </div>
                </Card>
            )}

            {report && (
                <Card className="grid gap-3 p-5">
                    <h3 className="text-sm font-semibold">{__('Registrants')} ({report.registrants.length})</h3>
                    {report.registrants.length === 0 ? (
                        <p className="text-sm text-muted-foreground">{__('No registrant yet. Share the public registration link or add this webinar to a course.')}</p>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-sm">
                                <thead className="border-b border-hairline text-xs text-label-3">
                                    <tr>
                                        <th className="py-2 pr-3 font-medium">{__('Participant')}</th>
                                        <th className="py-2 pr-3 font-medium">{__('Source')}</th>
                                        <th className="py-2 pr-3 font-medium">{__('Registered')}</th>
                                        <th className="py-2 pr-3 font-medium">{__('Attendance')}</th>
                                        <th className="py-2 font-medium">{__('CTA')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-hairline">
                                    {report.registrants.map((r) => (
                                        <tr key={r.id}>
                                            <td className="py-2.5 pr-3">
                                                <p className="font-medium text-label-1">{[r.first_name, r.last_name].filter(Boolean).join(' ') || r.email}</p>
                                                <p className="text-xs text-label-3">{r.email}{r.company_name ? ` · ${r.company_name}` : ''}</p>
                                            </td>
                                            <td className="py-2.5 pr-3">
                                                <Badge variant="outline">{r.source === 'lms' ? __('LMS') : __('Public')}</Badge>
                                            </td>
                                            <td className="py-2.5 pr-3 text-xs text-label-2">{r.registered_at ? dateTimeOf(r.registered_at) : '—'}</td>
                                            <td className="py-2.5 pr-3 text-xs">
                                                {r.attended_at
                                                    ? <Badge variant="success">{r.duration_sec > 0 ? `${Math.max(1, Math.round(r.duration_sec / 60))} min` : __('Attended')}</Badge>
                                                    : <span className="text-label-3">—</span>}
                                            </td>
                                            <td className="py-2.5 text-xs">
                                                {r.cta_clicked_at ? <Badge variant="success">{__('Clicked')}</Badge> : <span className="text-label-3">—</span>}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </Card>
            )}
        </div>
    );
}

/** Dynamic Composio MCP actions & live whitelist editor for a webinar. */
function WebinarMcpPolicyPanel({ workspace, webinar, mcpPolicy, setMcpPolicy, savingMcp, setSavingMcp, reload }) {
    const [toolsByToolkit, setToolsByToolkit] = useState({});
    const [loadingToolkit, setLoadingToolkit] = useState({});
    const [toolErrors, setToolErrors] = useState({});

    const fallbackToolkits = [
        { value: 'hubspot', label: 'HubSpot' },
        { value: 'googlecalendar', label: 'Google Calendar' },
        { value: 'calendly', label: 'Calendly' },
        { value: 'slack', label: 'Slack' },
        { value: 'notion', label: 'Notion' },
        { value: 'gmail', label: 'Gmail' },
        { value: 'brevo', label: 'Brevo' },
        { value: 'googlesheets', label: 'Google Sheets' },
    ];
    const optionMap = new Map();
    (webinar.connected_toolkits || []).forEach((ct) => {
        if (ct?.toolkit) {
            const suffix = ct.status === 'active' ? ` (${__('connected')})` : '';
            optionMap.set(ct.toolkit, { value: ct.toolkit, label: `${ct.name || ct.toolkit}${suffix}` });
        }
    });
    fallbackToolkits.forEach((opt) => {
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
    const defaultFunnelToolkit = (webinar.connected_toolkits || []).find((c) => c.status === 'active')?.toolkit || 'hubspot';
    const defaultLiveToolkit = (webinar.connected_toolkits || []).find((c) => c.status === 'active')?.toolkit || 'googlecalendar';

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
        if (lower.includes('webinar') || lower.includes('title') || lower.includes('subject')) return '{webinar_title}';
        if (lower.includes('url') || lower.includes('link')) return '{public_url}';
        return '';
    };

    const buildToolOptions = (tk, currentTool) => {
        const discovered = toolsByToolkit[tk] || [];
        const opts = [
            { value: '__none__', label: loadingToolkit[tk] ? __('Loading actions…') : __('Choose an action…') },
            ...discovered.map((t) => ({
                value: t.name,
                label: t.label || t.name,
            })),
        ];
        if (currentTool && !discovered.some((t) => t.name === currentTool)) {
            opts.push({ value: currentTool, label: currentTool });
        }
        return opts;
    };

    const updateFunnelParam = (actionIdx, oldKey, newKey, newVal) => {
        setMcpPolicy((p) => ({
            ...p,
            funnel_actions: p.funnel_actions.map((x, idx) => {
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

    return (
        <Card className="grid gap-5 p-5 sm:p-6" data-testid="webinar-mcp-policy">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h2 className="text-base font-semibold">{__('Connected integrations')}</h2>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {__('Automate your CRM, calendar or notifications on registration, CTA click or webinar end, and pick which tools the AI presenter may call live.')}
                    </p>
                </div>
                <Button variant="outline" size="sm" asChild>
                    <Link to="/app/company?tab=integrations">{__('Manage Composio accounts')}</Link>
                </Button>
            </div>

            <div className="grid gap-3 border-t border-hairline pt-4">
                <div className="flex items-center justify-between gap-2">
                    <h3 className="text-sm font-medium">{__('Automated funnel actions')}</h3>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() => {
                            loadTools(defaultFunnelToolkit);
                            setMcpPolicy((p) => ({
                                ...p,
                                funnel_actions: [...(p.funnel_actions || []), { trigger: 'funnel_register', toolkit: defaultFunnelToolkit, tool: '', params: { email: '{email}', first_name: '{first_name}', webinar: '{webinar_title}' } }],
                            }));
                        }}
                    >
                        <Plus className="size-3.5" />{__('Add funnel action')}
                    </Button>
                </div>
                {(mcpPolicy.funnel_actions || []).map((act, i) => {
                    const discovered = toolsByToolkit[act.toolkit] || [];
                    const selectedToolObj = discovered.find((t) => t.name === act.tool);
                    const paramEntries = Object.entries(act.params || {});
                    return (
                        <div key={`fa-${i}`} className="grid gap-3 rounded-lg border border-hairline p-3.5">
                            <div className="grid gap-2 sm:grid-cols-[170px_185px_1fr_auto]">
                                <Select
                                    value={act.trigger}
                                    onValueChange={(trigger) => setMcpPolicy((p) => ({
                                        ...p,
                                        funnel_actions: p.funnel_actions.map((x, idx) => (idx === i ? { ...x, trigger } : x)),
                                    }))}
                                    options={[
                                        { value: 'funnel_register', label: __('On registration') },
                                        { value: 'funnel_cta', label: __('On CTA click') },
                                        { value: 'funnel_end', label: __('On webinar end') },
                                    ]}
                                />
                                <Select
                                    value={act.toolkit}
                                    onValueChange={(toolkit) => {
                                        loadTools(toolkit);
                                        setMcpPolicy((p) => ({
                                            ...p,
                                            funnel_actions: p.funnel_actions.map((x, idx) => (idx === i ? { ...x, toolkit, tool: '' } : x)),
                                        }));
                                    }}
                                    options={toolkitOptions}
                                />
                                <div className="grid gap-1.5">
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
                                                setMcpPolicy((p) => ({
                                                    ...p,
                                                    funnel_actions: p.funnel_actions.map((x, idx) => {
                                                        if (idx !== i) return x;
                                                        const nextParams = { ...(x.params || {}) };
                                                        (metaTool?.required_params || []).forEach((reqKey) => {
                                                            if (!(reqKey in nextParams)) {
                                                                nextParams[reqKey] = defaultValueForParam(reqKey);
                                                            }
                                                        });
                                                        return { ...x, tool, params: nextParams };
                                                    }),
                                                }));
                                            }}
                                            options={buildToolOptions(act.toolkit, act.tool)}
                                        />
                                    ) : (
                                        <Input
                                            value={act.tool}
                                            onChange={(e) => setMcpPolicy((p) => ({
                                                ...p,
                                                funnel_actions: p.funnel_actions.map((x, idx) => (idx === i ? { ...x, tool: e.target.value } : x)),
                                            }))}
                                            placeholder={__('Choose an action…')}
                                        />
                                    )}
                                </div>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    className="self-start text-destructive"
                                    onClick={() => setMcpPolicy((p) => ({ ...p, funnel_actions: p.funnel_actions.filter((_, idx) => idx !== i) }))}
                                >
                                    <Trash2 className="size-3.5" />
                                </Button>
                            </div>
                            {selectedToolObj?.description && (
                                <p className="text-xs text-muted-foreground">{selectedToolObj.description}</p>
                            )}
                            <div className="grid gap-2 border-t border-hairline/70 pt-2.5">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <span className="text-xs font-medium text-label-2">
                                        {__('Action parameters')}
                                        <span className="ml-1.5 font-normal text-label-3">
                                            ({__('Variables:')} {'{email}'}, {'{first_name}'}, {'{last_name}'}, {'{company}'}, {'{webinar_title}'}, {'{public_url}'})
                                        </span>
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
                                    <div key={`p-${i}-${pIdx}`} className="grid gap-2 sm:grid-cols-[180px_1fr_auto]">
                                        <Input
                                            value={pKey}
                                            onChange={(e) => updateFunnelParam(i, pKey, e.target.value, String(pVal ?? ''))}
                                            placeholder={__('Parameter name')}
                                            className="font-mono text-xs"
                                        />
                                        <Input
                                            value={String(pVal ?? '')}
                                            onChange={(e) => updateFunnelParam(i, pKey, pKey, e.target.value)}
                                            placeholder="{email}"
                                            className="text-xs"
                                        />
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            className="text-destructive"
                                            onClick={() => updateFunnelParam(i, pKey, null, '')}
                                        >
                                            <Trash2 className="size-3" />
                                        </Button>
                                    </div>
                                ))}
                            </div>
                        </div>
                    );
                })}
            </div>

            <div className="grid gap-3 border-t border-hairline pt-4">
                <div className="flex items-center justify-between gap-2">
                    <div>
                        <h3 className="text-sm font-medium">{__('Whitelisted live AI tools')}</h3>
                        <p className="text-xs text-muted-foreground">{__('Only tools listed here can be invoked by the AI presenter during a live session (prompt-injection protection).')}</p>
                    </div>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() => {
                            loadTools(defaultLiveToolkit);
                            setMcpPolicy((p) => ({
                                ...p,
                                live_tools: [...(p.live_tools || []), { toolkit: defaultLiveToolkit, tool: '' }],
                            }));
                        }}
                    >
                        <Plus className="size-3.5" />{__('Allow live tool')}
                    </Button>
                </div>
                {(mcpPolicy.live_tools || []).map((lt, i) => {
                    const discovered = toolsByToolkit[lt.toolkit] || [];
                    return (
                        <div key={`lt-${i}`} className="grid gap-2 rounded-lg border border-hairline p-3 sm:grid-cols-[190px_1fr_auto]">
                            <Select
                                value={lt.toolkit}
                                onValueChange={(toolkit) => {
                                    loadTools(toolkit);
                                    setMcpPolicy((p) => ({
                                        ...p,
                                        live_tools: p.live_tools.map((x, idx) => (idx === i ? { ...x, toolkit, tool: '' } : x)),
                                    }));
                                }}
                                options={toolkitOptions}
                            />
                            <div className="grid gap-1.5">
                                {(toolErrors[lt.toolkit] && discovered.length === 0 && !loadingToolkit[lt.toolkit]) ? (
                                    <div className="flex items-center justify-between gap-2 rounded-md border border-destructive/40 bg-destructive/5 px-3 py-1.5 text-xs text-destructive">
                                        <span className="truncate">{toolErrors[lt.toolkit]}</span>
                                        <Button type="button" variant="outline" size="sm" onClick={() => loadTools(lt.toolkit, true)}>
                                            <RefreshCw className="size-3" />{__('Try again')}
                                        </Button>
                                    </div>
                                ) : (discovered.length > 0 || loadingToolkit[lt.toolkit] || !Array.isArray(toolsByToolkit[lt.toolkit])) ? (
                                    <Select
                                        value={lt.tool || '__none__'}
                                        onValueChange={(tool) => {
                                            if (tool === '__none__') return;
                                            setMcpPolicy((p) => ({
                                                ...p,
                                                live_tools: p.live_tools.map((x, idx) => (idx === i ? { ...x, tool } : x)),
                                            }));
                                        }}
                                        options={buildToolOptions(lt.toolkit, lt.tool)}
                                    />
                                ) : (
                                    <Input
                                        value={lt.tool}
                                        onChange={(e) => setMcpPolicy((p) => ({
                                            ...p,
                                            live_tools: p.live_tools.map((x, idx) => (idx === i ? { ...x, tool: e.target.value } : x)),
                                        }))}
                                        placeholder={__('Choose an action…')}
                                    />
                                )}
                            </div>
                            <Button
                                type="button"
                                variant="ghost"
                                size="sm"
                                className="self-start text-destructive"
                                onClick={() => setMcpPolicy((p) => ({ ...p, live_tools: p.live_tools.filter((_, idx) => idx !== i) }))}
                            >
                                <Trash2 className="size-3.5" />
                            </Button>
                        </div>
                    );
                })}
            </div>

            <div className="flex items-center justify-end gap-2 border-t border-hairline pt-4">
                <Button
                    type="button"
                    busy={savingMcp}
                    onClick={async () => {
                        setSavingMcp(true);
                        try {
                            await api('PATCH', `/api/workspaces/${workspace.id}/webinars/${webinar.id}`, { mcp_policy: mcpPolicy });
                            await reload();
                            toast.success(__('MCP policy saved.'));
                        } catch (err) {
                            toast.error(humanError(err));
                        } finally {
                            setSavingMcp(false);
                        }
                    }}
                >
                    <Save className="size-4" aria-hidden />
                    {__('Save MCP policy')}
                </Button>
            </div>
        </Card>
    );
}

/** Studio detail screen (/app/webinars/:id). */
export function WebinarStudio() {
    const { id } = useParams();
    const { role, workspace } = useSession();
    const navigate = useNavigate();
    const [tab, setTab] = useState('deck');

    const { data, error, loading, reload } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/webinars/${id}`),
        `webinar-${workspace.id}-${id}`,
    );
    const { data: libraryRes } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/library`),
        `webinar-library-${workspace.id}`,
    );

    const webinar = data?.data ?? null;
    const tutorials = (libraryRes?.data ?? []).filter((t) => t.video?.id && t.video?.status === 'ready');

    const [slides, setSlides] = useState([]);
    const [savedSlides, setSavedSlides] = useState([]);
    const [savingSlides, setSavingSlides] = useState(false);

    const [meta, setMeta] = useState(null);
    const [savingMeta, setSavingMeta] = useState(false);
    const [mcpPolicy, setMcpPolicy] = useState({ funnel_actions: [], live_tools: [] });
    const [savingMcp, setSavingMcp] = useState(false);

    useEffect(() => {
        if (!webinar) {
            return;
        }
        const initialSlides = webinar.slides ?? [];
        setSlides(initialSlides);
        setSavedSlides(initialSlides);
        setMcpPolicy(webinar.mcp_policy ?? { funnel_actions: [], live_tools: [] });
        setMeta({
            title: webinar.title || '',
            subtitle: webinar.subtitle || '',
            description: webinar.description || '',
            status: webinar.status || 'draft',
            schedule_mode: webinar.schedule_mode || 'fixed',
            starts_at: formatDateTimeInput(webinar.starts_at),
            duration_min: String(webinar.duration_min || 30),
            timezone: webinar.timezone || 'Europe/Paris',
            max_seats: webinar.max_seats ? String(webinar.max_seats) : '',
            voice: webinar.voice || 'brise',
            presenter_instructions: webinar.presenter_instructions || '',
            cta_label: webinar.cta?.label || '',
            cta_url: webinar.cta?.url || '',
            cta_description: webinar.cta?.description || '',
        });
    }, [webinar?.updated_at, webinar?.id]);

    if (!canSeeTeams(role)) {
        return <><PageHeader title={__('Webinar studio')} /><Forbidden /></>;
    }

    const updateSlide = (index, patch) => {
        setSlides((cur) => cur.map((s, i) => (i === index ? { ...s, ...patch } : s)));
    };

    const moveSlide = (index, delta) => {
        setSlides((cur) => {
            const next = [...cur];
            const target = index + delta;
            if (target < 0 || target >= next.length) {
                return cur;
            }
            [next[index], next[target]] = [next[target], next[index]];
            return next;
        });
    };

    const saveDeck = async () => {
        setSavingSlides(true);
        try {
            const res = await api('PUT', `/api/workspaces/${workspace.id}/webinars/${id}/slides`, { slides });
            const persisted = res?.data?.slides ?? slides;
            setSlides(persisted);
            setSavedSlides(persisted);
            await reload();
            toast.success(__('Run-of-show saved.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSavingSlides(false);
        }
    };

    const saveMeta = async (e) => {
        e.preventDefault();
        if (!meta) {
            return;
        }
        setSavingMeta(true);
        try {
            const body = {
                title: meta.title,
                subtitle: meta.subtitle,
                description: meta.description,
                status: meta.status,
                schedule_mode: meta.schedule_mode,
                starts_at: meta.starts_at ? new Date(meta.starts_at).toISOString() : null,
                duration_min: Number(meta.duration_min) || 30,
                timezone: meta.timezone,
                max_seats: meta.max_seats ? Number(meta.max_seats) : null,
                voice: meta.voice,
                presenter_instructions: meta.presenter_instructions,
                cta: (meta.cta_label.trim() || meta.cta_url.trim())
                    ? { label: meta.cta_label.trim(), url: meta.cta_url.trim(), description: meta.cta_description.trim() }
                    : null,
            };
            await api('PATCH', `/api/workspaces/${workspace.id}/webinars/${id}`, body);
            await reload();
            toast.success(__('Webinar settings saved.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSavingMeta(false);
        }
    };

    const removeWebinar = async () => {
        try {
            await api('DELETE', `/api/workspaces/${workspace.id}/webinars/${id}`);
            toast.success(__('Webinar deleted.'));
            navigate('/app/webinars');
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    const statuses = STATUS_META();
    const deckDirty = JSON.stringify(slides) !== JSON.stringify(savedSlides);
    const totalDurationMin = Math.max(1, Math.round(slides.reduce((sum, s) => sum + (Number(s.duration_sec) || 0), 0) / 60));
    const videoOptions = [
        { value: '__none__', label: __('No video selected') },
        ...tutorials.map((t) => ({ value: t.video.id, label: t.title })),
    ];

    return (
        <>
            <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                <div className="flex flex-wrap items-center gap-2.5">
                    <Link to="/app/webinars" className="inline-flex items-center gap-1.5 text-sm text-label-2 transition-colors hover:text-label-1">
                        <ArrowLeft className="size-4" />{__('All webinars')}
                    </Link>
                    {webinar && (
                        <>
                            <span className="text-label-4" aria-hidden>·</span>
                            <Badge variant={(statuses[webinar.status] ?? { variant: 'default' }).variant}>
                                {(statuses[webinar.status] ?? { label: webinar.status }).label}
                            </Badge>
                        </>
                    )}
                </div>
                {webinar && (
                    <ConfirmDialog
                        trigger={<Button variant="ghost" size="sm" className="text-destructive"><Trash2 className="size-3.5" />{__('Delete')}</Button>}
                        title={__('Delete this webinar?')}
                        description={__('Its slides, registrations and history will be permanently deleted.')}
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
                        <div className="grid gap-1.5">
                            <h1 className="max-w-4xl text-2xl font-semibold tracking-tight text-label-1 sm:text-3xl">{webinar.title}</h1>
                            <p className="max-w-3xl text-sm leading-relaxed text-muted-foreground">
                                {webinar.subtitle || __('Configure your live AI presentation, registration page and integrations.')}
                            </p>
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                            <Button variant="default" size="sm" asChild>
                                <Link to={`/app/webinars/${webinar.id}/rehearsal`}>
                                    <Radio className="size-3.5" />{__('Rehearse with AI')}
                                </Link>
                            </Button>
                            {webinar.status !== 'draft' && webinar.status !== 'archived' && (
                                <Button variant="outline" size="sm" asChild>
                                    <a href={webinar.public_path} target="_blank" rel="noopener noreferrer">
                                        <ExternalLink className="size-3.5" />{__('View public page')}
                                    </a>
                                </Button>
                            )}
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => {
                                    navigator.clipboard?.writeText(webinar.public_url)
                                        .then(() => {
                                            if (webinar.status === 'draft') {
                                                toast.warning(__('Link copied — switch status to Scheduled or Live before sharing it (drafts return 404).'));
                                            } else {
                                                toast.success(__('Link copied.'));
                                            }
                                        })
                                        .catch(() => {});
                                }}
                            >
                                <Copy className="size-3.5" />{__('Copy registration link')}
                            </Button>
                        </div>
                    </header>

                    <div className="no-scrollbar mb-5 flex items-center gap-1.5 overflow-x-auto border-b border-hairline pb-3" role="tablist">
                        {[
                            ['deck', __('Run-of-Show & Slides')],
                            ['funnel', __('Registration & Funnel')],
                            ['mcp', __('Integrations')],
                            ['audience', __('Registrations & Stats')],
                        ].map(([key, label]) => (
                            <button
                                key={key}
                                type="button"
                                role="tab"
                                aria-selected={tab === key}
                                onClick={() => setTab(key)}
                                className={`inline-flex h-9 shrink-0 items-center whitespace-nowrap rounded-full px-3.5 text-sm font-medium transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring ${tab === key ? 'bg-primary text-primary-foreground' : 'text-label-2 hover:bg-fill-1 hover:text-label-1'}`}
                            >
                                {label}
                            </button>
                        ))}
                    </div>

                    {tab === 'deck' && (
                        <div className="grid gap-4" data-testid="webinar-deck-editor">
                            <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-hairline bg-fill-1/60 px-3.5 py-2.5">
                                <div className="flex items-center gap-2 text-xs font-medium text-label-2">
                                    <span>{slides.length === 1 ? __('1 scene') : __(':n scenes', { n: slides.length })}</span>
                                    {slides.length > 0 && (
                                        <>
                                            <span aria-hidden>·</span>
                                            <span className="tabular-nums">~{totalDurationMin} min</span>
                                        </>
                                    )}
                                </div>
                                <div className="flex flex-wrap items-center gap-1.5">
                                    <span className="mr-1 text-xs text-label-3">{__('Add:')}</span>
                                    <Button type="button" variant="outline" size="sm" onClick={() => setSlides((s) => [...s, emptySlide('slide')])}>
                                        <Plus className="size-3.5" />{__('Slide')}
                                    </Button>
                                    <Button type="button" variant="outline" size="sm" onClick={() => setSlides((s) => [...s, emptySlide('tutorial_video')])}>
                                        <Film className="size-3.5" />{__('Demo video')}
                                    </Button>
                                    <Button type="button" variant="outline" size="sm" onClick={() => setSlides((s) => [...s, emptySlide('poll')])}>
                                        <MessageSquarePlus className="size-3.5" />{__('Poll')}
                                    </Button>
                                    <Button type="button" variant="outline" size="sm" onClick={() => setSlides((s) => [...s, emptySlide('cta')])}>
                                        <Sparkles className="size-3.5" />{__('CTA')}
                                    </Button>
                                </div>
                            </div>

                            {slides.length === 0 ? (
                                <Card className="p-6 text-center text-sm text-muted-foreground">
                                    {__('No slide yet. Add your first scene above or ask the agent to draft the full webinar.')}
                                </Card>
                            ) : (
                                <div className="grid gap-3">
                                    {slides.map((slide, idx) => (
                                        <Card key={slide.id || `new-${idx}`} className="grid gap-3 p-4">
                                            <div className="flex flex-wrap items-center justify-between gap-2">
                                                <div className="flex items-center gap-2">
                                                    <Badge variant="outline">#{idx + 1}</Badge>
                                                    <Select
                                                        className="w-52"
                                                        value={slide.kind}
                                                        onValueChange={(kind) => updateSlide(idx, { ...emptySlide(kind), title: slide.title, speaker_notes: slide.speaker_notes })}
                                                        options={SLIDE_KIND_OPTIONS()}
                                                    />
                                                </div>
                                                <div className="flex items-center gap-1">
                                                    <Button type="button" variant="ghost" size="sm" disabled={idx === 0} onClick={() => moveSlide(idx, -1)}>
                                                        <ArrowUp className="size-3.5" />
                                                    </Button>
                                                    <Button type="button" variant="ghost" size="sm" disabled={idx === slides.length - 1} onClick={() => moveSlide(idx, 1)}>
                                                        <ArrowDown className="size-3.5" />
                                                    </Button>
                                                    <Button type="button" variant="ghost" size="sm" className="text-destructive" onClick={() => setSlides((s) => s.filter((_, i) => i !== idx))}>
                                                        <Trash2 className="size-3.5" />
                                                    </Button>
                                                </div>
                                            </div>

                                            <div className="grid gap-3 sm:grid-cols-[1fr_140px]">
                                                <div className="grid gap-2">
                                                    <Label>{__('Scene title')}</Label>
                                                    <Input value={slide.title} onChange={(e) => updateSlide(idx, { title: e.target.value })} maxLength={160} />
                                                </div>
                                                <div className="grid gap-2">
                                                    <Label>{__('Duration (sec)')}</Label>
                                                    <Input
                                                        type="number"
                                                        min={15}
                                                        max={3600}
                                                        value={slide.duration_sec}
                                                        onChange={(e) => updateSlide(idx, { duration_sec: Number(e.target.value) || 120 })}
                                                    />
                                                </div>
                                            </div>

                                            {slide.kind === 'tutorial_video' && (
                                                <div className="grid gap-2">
                                                    <Label>{__('Library video to play on stage')}</Label>
                                                    <Select
                                                        value={slide.media_asset_id || '__none__'}
                                                        onValueChange={(v) => updateSlide(idx, { media_asset_id: v === '__none__' ? null : v })}
                                                        options={videoOptions}
                                                    />
                                                    {tutorials.length === 0 && (
                                                        <p className="text-xs text-muted-foreground">
                                                            {__('No ready video in your library yet.')}{' '}
                                                            <Link to="/app/library" className="font-medium text-primary hover:underline">
                                                                {__('Open the Library')}
                                                            </Link>
                                                        </p>
                                                    )}
                                                </div>
                                            )}

                                            {slide.kind === 'slide' && (
                                                <div className="grid gap-3.5">
                                                    <div className="grid gap-2">
                                                        <Label>{__('On-screen headline')}</Label>
                                                        <Input
                                                            value={slide.content?.heading || ''}
                                                            onChange={(e) => updateSlide(idx, { content: { ...slide.content, heading: e.target.value } })}
                                                            placeholder={__('Main on-screen headline')}
                                                        />
                                                    </div>
                                                    <div className="grid gap-2">
                                                        <Label>{__('Key bullet points')}</Label>
                                                        <Textarea
                                                            rows={3}
                                                            value={(slide.content?.bullets || []).join('\n')}
                                                            onChange={(e) => updateSlide(idx, { content: { ...slide.content, bullets: e.target.value.split('\n') } })}
                                                            placeholder={__('One key bullet point per line')}
                                                        />
                                                    </div>
                                                </div>
                                            )}

                                            {slide.kind === 'poll' && (
                                                <div className="grid gap-3.5">
                                                    <div className="grid gap-2">
                                                        <Label>{__('Poll question')}</Label>
                                                        <Input
                                                            value={slide.content?.question || ''}
                                                            onChange={(e) => updateSlide(idx, { content: { ...slide.content, question: e.target.value } })}
                                                            placeholder={__('Live poll question')}
                                                        />
                                                    </div>
                                                    <div className="grid gap-2">
                                                        <Label>{__('Poll choices')}</Label>
                                                        <Textarea
                                                            rows={3}
                                                            value={(slide.content?.options || []).join('\n')}
                                                            onChange={(e) => updateSlide(idx, { content: { ...slide.content, options: e.target.value.split('\n') } })}
                                                            placeholder={__('One poll option per line (up to 6)')}
                                                        />
                                                    </div>
                                                </div>
                                            )}

                                            {slide.kind === 'cta' && (
                                                <div className="grid gap-3.5">
                                                    <div className="grid gap-2">
                                                        <Label>{__('Offer headline')}</Label>
                                                        <Input
                                                            value={slide.content?.heading || ''}
                                                            onChange={(e) => updateSlide(idx, { content: { ...slide.content, heading: e.target.value } })}
                                                            placeholder={__('e.g. Start your free 14-day trial')}
                                                        />
                                                    </div>
                                                    <div className="grid gap-3 sm:grid-cols-2">
                                                        <div className="grid gap-2">
                                                            <Label>{__('Button label')}</Label>
                                                            <Input
                                                                value={slide.content?.button_label || ''}
                                                                onChange={(e) => updateSlide(idx, { content: { ...slide.content, button_label: e.target.value } })}
                                                                placeholder={__('Button label (e.g. Book a demo)')}
                                                            />
                                                        </div>
                                                        <div className="grid gap-2">
                                                            <Label>{__('Destination link')}</Label>
                                                            <Input
                                                                value={slide.content?.button_url || ''}
                                                                onChange={(e) => updateSlide(idx, { content: { ...slide.content, button_url: e.target.value } })}
                                                                placeholder="https://..."
                                                            />
                                                        </div>
                                                    </div>
                                                </div>
                                            )}

                                            <div className="grid gap-2">
                                                <Label>{__('AI presenter notes')}</Label>
                                                <Textarea
                                                    rows={2}
                                                    value={slide.speaker_notes || ''}
                                                    onChange={(e) => updateSlide(idx, { speaker_notes: e.target.value })}
                                                    placeholder={__('Key talking points, examples, or what the AI should highlight on this scene')}
                                                />
                                            </div>
                                        </Card>
                                    ))}
                                </div>
                            )}

                            <div
                                className="sticky bottom-3 z-20 mt-1 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-stroke bg-surface/95 px-4 py-3 shadow-float backdrop-blur-sm"
                                data-testid="webinar-deck-savebar"
                            >
                                <div className="flex items-center gap-2 text-xs text-label-2">
                                    {deckDirty ? (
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
                                <div className="ml-auto flex items-center gap-2">
                                    {deckDirty && (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            disabled={savingSlides}
                                            onClick={() => setSlides(savedSlides)}
                                        >
                                            {__('Discard')}
                                        </Button>
                                    )}
                                    <Button type="button" busy={savingSlides} onClick={saveDeck}>
                                        <Save className="size-4" aria-hidden />
                                        {__('Save run-of-show')}
                                    </Button>
                                </div>
                            </div>
                        </div>
                    )}

                    {tab === 'funnel' && (
                        <Card className="p-5 sm:p-6">
                            <form className="grid gap-4 sm:max-w-2xl" onSubmit={saveMeta}>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="wb-title">{__('Title')}</Label>
                                    <Input id="wb-title" value={meta.title} onChange={(e) => setMeta((m) => ({ ...m, title: e.target.value }))} required maxLength={160} />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="wb-sub">{__('Promise')}</Label>
                                    <Input id="wb-sub" value={meta.subtitle} onChange={(e) => setMeta((m) => ({ ...m, subtitle: e.target.value }))} maxLength={260} />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="wb-desc">{__('Description')}</Label>
                                    <Textarea id="wb-desc" rows={4} value={meta.description} onChange={(e) => setMeta((m) => ({ ...m, description: e.target.value }))} />
                                </div>
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <div className="grid gap-1.5">
                                        <Label>{__('Status')}</Label>
                                        <Select
                                            value={meta.status}
                                            onValueChange={(status) => setMeta((m) => ({ ...m, status }))}
                                            options={[
                                                { value: 'draft', label: __('Draft') },
                                                { value: 'scheduled', label: __('Scheduled') },
                                                { value: 'live', label: __('Live') },
                                                { value: 'ended', label: __('Ended') },
                                                { value: 'archived', label: __('Archived webinar') },
                                            ]}
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label>{__('Schedule mode')}</Label>
                                        <Select
                                            value={meta.schedule_mode}
                                            onValueChange={(schedule_mode) => setMeta((m) => ({ ...m, schedule_mode }))}
                                            options={SCHEDULE_OPTIONS()}
                                        />
                                    </div>
                                </div>
                                <div className="grid gap-3 sm:grid-cols-[minmax(0,1.45fr)_minmax(0,1fr)_minmax(0,1fr)]">
                                    <div className="grid min-w-0 gap-1.5">
                                        <Label htmlFor="wb-start">{__('Start date & time')}</Label>
                                        <DateTimePicker
                                            id="wb-start"
                                            value={meta.starts_at}
                                            onChange={(starts_at) => setMeta((m) => ({ ...m, starts_at }))}
                                        />
                                    </div>
                                    <div className="grid min-w-0 gap-1.5">
                                        <Label htmlFor="wb-dur">{__('Duration (min)')}</Label>
                                        <Select
                                            id="wb-dur"
                                            value={meta.duration_min}
                                            onValueChange={(duration_min) => setMeta((m) => ({ ...m, duration_min }))}
                                            options={webinarDurationOptions({ current: meta.duration_min })}
                                        />
                                    </div>
                                    <div className="grid min-w-0 gap-1.5">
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
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <div className="grid gap-1.5">
                                        <Label>{__('AI presenter voice')}</Label>
                                        <Select value={meta.voice} onValueChange={(voice) => setMeta((m) => ({ ...m, voice }))} options={VOICE_OPTIONS()} />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="wb-tz">{__('Time zone')}</Label>
                                        <Select
                                            id="wb-tz"
                                            value={meta.timezone}
                                            onValueChange={(timezone) => setMeta((m) => ({ ...m, timezone }))}
                                            options={timezoneOptions({ current: meta.timezone })}
                                        />
                                    </div>
                                </div>
                                <div className="grid gap-1.5">
                                    <Label htmlFor="wb-inst">{__('AI presenter instructions')}</Label>
                                    <Textarea
                                        id="wb-inst"
                                        rows={3}
                                        value={meta.presenter_instructions}
                                        onChange={(e) => setMeta((m) => ({ ...m, presenter_instructions: e.target.value }))}
                                        placeholder={__('Tone, target audience, boundaries and how to handle live interruptions')}
                                    />
                                </div>
                                <div className="grid gap-3 border-t border-hairline pt-4 sm:grid-cols-2">
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="wb-cta-lbl">{__('Final CTA label')}</Label>
                                        <Input id="wb-cta-lbl" value={meta.cta_label} onChange={(e) => setMeta((m) => ({ ...m, cta_label: e.target.value }))} placeholder={__('Book a discovery call')} />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="wb-cta-url">{__('Final CTA link')}</Label>
                                        <Input id="wb-cta-url" value={meta.cta_url} onChange={(e) => setMeta((m) => ({ ...m, cta_url: e.target.value }))} placeholder="https://..." />
                                    </div>
                                </div>
                                <div className="flex items-center justify-end gap-2 border-t border-hairline pt-4">
                                    <Button type="submit" busy={savingMeta}>
                                        <Save className="size-4" aria-hidden />
                                        {__('Save')}
                                    </Button>
                                </div>
                            </form>
                        </Card>
                    )}

                    {tab === 'mcp' && (
                        <WebinarMcpPolicyPanel
                            workspace={workspace}
                            webinar={webinar}
                            mcpPolicy={mcpPolicy}
                            setMcpPolicy={setMcpPolicy}
                            savingMcp={savingMcp}
                            setSavingMcp={setSavingMcp}
                            reload={reload}
                        />
                    )}

                    {tab === 'audience' && (
                        <WebinarAudiencePanel workspace={workspace} webinar={webinar} onUpdated={reload} />
                    )}
                </>
            )}
        </>
    );
}
