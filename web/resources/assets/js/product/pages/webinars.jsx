import { useEffect, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import {
    ArrowDown, ArrowLeft, ArrowUp, BookOpenText, Check, Code2, Copy, Download, ExternalLink, Film, Flame, Globe, Link2, ListChecks, MessageSquarePlus, Pause, Play, Plus, Radio, RefreshCw, Save, Sparkles, Target, Trash2, TrendingUp, Users,
} from 'lucide-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { ConfirmDialog, EmptyState, Forbidden, LoadError, Loading, PageHeader } from '../common';
import { api, canSeeTeams, cn, dateTimeOf, humanError, useResource } from '../lib';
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
    scheduled: { label: __('Active'), variant: 'success' },
    live: { label: __('Active'), variant: 'success' },
    ended: { label: __('Ended'), variant: 'outline' },
    archived: { label: __('Archived webinar'), variant: 'default' },
});

const SCHEDULE_OPTIONS = () => [
    { value: 'evergreen', label: __('Evergreen (on demand)') },
    { value: 'fixed', label: __('Fixed date and time') },
    { value: 'both', label: __('Fixed date + on demand') },
];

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

const SLIDE_KIND_OPTIONS = () => [
    { value: 'slide', label: __('Editorial slide') },
    { value: 'tutorial_video', label: __('Library tutorial / video') },
    { value: 'poll', label: __('Interactive poll') },
    { value: 'cta', label: __('Call to action (CTA)') },
];

const DEFAULT_DEMO_PLAN = () => [
    __('1. Quick intro & check the prospect context'),
    __('2. Main problem solved & who the product is built for'),
    __('3. Walkthrough of the 3 core features'),
    __('4. Pricing overview & key integrations'),
    __('5. Next step (book a founder call or start a trial)'),
].join('\n');

const QUALIFICATION_PRESETS = () => [
    { key: 'industry', label: __('What is your industry or business model?') },
    { key: 'current_tool', label: __('What tool or process do you currently use?') },
    { key: 'decision_maker', label: __('Who else is involved in the buying decision?') },
    { key: 'monthly_volume', label: __('What is your expected monthly volume or number of seats?') },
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

function tierBadge(tier, score) {
    if (score === null || score === undefined) {
        return <Badge variant="outline">{__('Not scored')}</Badge>;
    }
    if (tier === 'hot') {
        return <Badge variant="success">{__('Hot')} · {score}/100</Badge>;
    }
    if (tier === 'warm') {
        return <Badge variant="warning">{__('Warm lead')} · {score}/100</Badge>;
    }
    return <Badge variant="default">{__('Cold')} · {score}/100</Badge>;
}

/** Create demo agent modal from the list screen. */
function CreateDemoAgentDialog({ workspace, onCreated }) {
    const [open, setOpen] = useState(false);
    const [title, setTitle] = useState('');
    const [agentName, setAgentName] = useState('Aria');
    const [language, setLanguage] = useState('fr');
    const [productUrl, setProductUrl] = useState('');
    const [voice, setVoice] = useState('brise');
    const [durationMin, setDurationMin] = useState('15');
    const [busy, setBusy] = useState(false);

    const submit = async (e) => {
        e.preventDefault();
        if (!title.trim()) {
            return;
        }
        setBusy(true);
        try {
            const cleanTitle = title.trim();
            const cleanAgent = agentName.trim() || 'Aria';
            const res = await api('POST', `/api/workspaces/${workspace.id}/webinars`, {
                title: cleanTitle,
                subtitle: __(':agent walks you through the product live and answers all your questions.', { agent: cleanAgent }),
                schedule_mode: 'evergreen',
                duration_min: Number(durationMin) || 15,
                voice,
                agent_name: cleanAgent,
                language,
                product_url: productUrl.trim() || null,
                demo_plan: DEFAULT_DEMO_PLAN(),
                slides: [
                    {
                        kind: 'slide',
                        title: __('Product overview'),
                        duration_sec: 120,
                        speaker_notes: __('Greet the prospect warmly, check their context and present the core value proposition.'),
                        content: {
                            heading: cleanTitle,
                            bullets: [
                                __('Live interactive product walkthrough'),
                                __('Instant answers from our product knowledge base'),
                                __('Tailored to your use case and team size'),
                            ],
                        },
                    },
                    {
                        kind: 'slide',
                        title: __('Key features & integrations'),
                        duration_sec: 180,
                        speaker_notes: __('Walk through the 3 flagship capabilities and highlight integrations.'),
                        content: {
                            heading: __('Built to save hours every week'),
                            bullets: [
                                __('Fast setup in under 10 minutes'),
                                __('Connects cleanly to your existing workflow'),
                                __('Clear analytics and measurable ROI'),
                            ],
                        },
                    },
                ],
            });
            setOpen(false);
            setTitle('');
            setProductUrl('');
            toast.success(__('Demo agent created.'));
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
                <Button data-testid="new-webinar-btn"><Plus className="size-4" />{__('New demo agent')}</Button>
            </DialogTrigger>
            <DialogContent
                title={__('New AI demo agent')}
                description={__('Launch a live interactive product demo agent that runs 24/7, answers from your knowledge base and qualifies every lead.')}
            >
                <form className="grid gap-4 py-2" onSubmit={submit}>
                    <div className="grid gap-2">
                        <Label htmlFor="da-new-title">{__('Product or demo title')}</Label>
                        <Input
                            id="da-new-title"
                            value={title}
                            onChange={(e) => setTitle(e.target.value)}
                            placeholder={__('e.g. Discover Acme live in under 10 minutes')}
                            maxLength={160}
                            required
                            autoFocus
                        />
                    </div>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <div className="grid gap-2">
                            <Label htmlFor="da-new-agent">{__('Agent first name')}</Label>
                            <Input
                                id="da-new-agent"
                                value={agentName}
                                onChange={(e) => setAgentName(e.target.value)}
                                placeholder="Aria"
                                maxLength={80}
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label>{__('Primary language')}</Label>
                            <Select value={language} onValueChange={setLanguage} options={LANGUAGE_OPTIONS()} />
                        </div>
                    </div>
                    <div className="grid gap-2">
                        <Label htmlFor="da-new-url">{__('Product URL')} <span className="font-normal text-label-3">({__('optional')})</span></Label>
                        <Input
                            id="da-new-url"
                            value={productUrl}
                            onChange={(e) => setProductUrl(e.target.value)}
                            placeholder="https://app.monproduit.com"
                            maxLength={500}
                        />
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
                        <Button type="submit" busy={busy}>{__('Create agent')}</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/** Dashboard of company AI Demo Agents (/app/webinars & /app/demos). */
export function Webinars() {
    const { role, workspace } = useSession();
    const navigate = useNavigate();
    const { data, error, loading, reload } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/webinars`),
        `webinars-${workspace.id}`,
    );

    if (!canSeeTeams(role)) {
        return <><PageHeader title={__('Demo agents')} /><Forbidden /></>;
    }

    const list = data?.data ?? [];
    const statuses = STATUS_META();

    const activeCount = list.filter((w) => w.status === 'live' || w.status === 'scheduled').length;
    const totalDemos = list.reduce((s, w) => s + (Number(w.attendees_count) || 0), 0);
    const totalHot = list.reduce((s, w) => s + (Number(w.hot_leads_count) || 0), 0);
    const scoredAgents = list.filter((w) => w.avg_score !== null && w.avg_score !== undefined);
    const globalAvgScore = scoredAgents.length > 0
        ? Math.round(scoredAgents.reduce((s, w) => s + Number(w.avg_score), 0) / scoredAgents.length)
        : null;

    const duplicate = async (wid) => {
        try {
            const res = await api('POST', `/api/workspaces/${workspace.id}/webinars/${wid}/duplicate`);
            toast.success(__('Demo agent duplicated.'));
            navigate(`/app/webinars/${res.data.id}`);
        } catch (err) {
            toast.error(humanError(err));
        }
    };

    return (
        <>
            <PageHeader
                title={__('Demo agents')}
                description={__('AI agents that run live product demos on your website 24/7, answer from your knowledge base and deliver scored lead summaries.')}
            >
                <Button
                    variant="outline"
                    onClick={() => navigate('/app/chat', { state: { creationMode: 'webinar', draft: __('Prepare an AI live demo agent for: ') } })}
                >
                    <Sparkles className="size-4" />{__('Draft with the agent')}
                </Button>
                <CreateDemoAgentDialog workspace={workspace} onCreated={(w) => navigate(`/app/webinars/${w.id}`)} />
            </PageHeader>

            {loading && !data && <Loading />}
            {error && <LoadError error={error} retry={reload} />}

            {data && list.length > 0 && (
                <div className="mb-5 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                    <Card className="p-4">
                        <p className="text-xs text-label-2">{__('Active agents')}</p>
                        <p className="mt-1 text-2xl font-semibold tabular-nums">{activeCount}</p>
                        <p className="mt-0.5 text-xs text-label-3">{__('Ready for live demos')}</p>
                    </Card>
                    <Card className="p-4">
                        <p className="text-xs text-label-2">{__('Completed demos')}</p>
                        <p className="mt-1 text-2xl font-semibold tabular-nums">{totalDemos}</p>
                        <p className="mt-0.5 text-xs text-label-3">{__('Prospects who joined')}</p>
                    </Card>
                    <Card className="p-4">
                        <p className="text-xs text-label-2">{__('Hot leads')}</p>
                        <p className="mt-1 text-2xl font-semibold tabular-nums">{totalHot}</p>
                        <p className="mt-0.5 text-xs text-label-3">{__('Above qualification threshold')}</p>
                    </Card>
                    <Card className="p-4">
                        <p className="text-xs text-label-2">{__('Average score')}</p>
                        <p className="mt-1 text-2xl font-semibold tabular-nums">{globalAvgScore !== null ? `${globalAvgScore}/100` : '—'}</p>
                        <p className="mt-0.5 text-xs text-label-3">{__('Across scored demos')}</p>
                    </Card>
                </div>
            )}

            {data && list.length === 0 && (
                <EmptyState
                    icon={Radio}
                    title={__('No demo agent yet')}
                    action={<CreateDemoAgentDialog workspace={workspace} onCreated={(w) => navigate(`/app/webinars/${w.id}`)} />}
                >
                    {__('Create your first AI demo agent in 4 quick steps: demo plan, knowledge base, qualification questions and website embed script.')}
                </EmptyState>
            )}

            {data && list.length > 0 && (
                <div className="grid gap-3 md:grid-cols-2" data-testid="webinars-list">
                    {list.map((w) => {
                        const st = statuses[w.status] ?? { label: w.status, variant: 'default' };
                        const host = (() => {
                            if (!w.product_url) return null;
                            try {
                                return new URL(w.product_url).host;
                            } catch {
                                return w.product_url;
                            }
                        })();
                        return (
                            <Card key={w.id} className="flex flex-col justify-between gap-4 p-5">
                                <div className="grid gap-2.5">
                                    <div className="flex items-start justify-between gap-3">
                                        <div className="flex min-w-0 flex-1 items-start gap-3">
                                            <span className="mt-0.5 grid size-9 shrink-0 place-items-center rounded-xl bg-primary/10 text-primary" aria-hidden>
                                                <Radio className="size-4" />
                                            </span>
                                            <div className="min-w-0 flex-1">
                                                <Link to={`/app/webinars/${w.id}`} className="line-clamp-2 text-base font-semibold text-label-1 hover:underline">
                                                    {w.title}
                                                </Link>
                                                <p className="mt-0.5 text-xs text-label-2">
                                                    {w.agent_name || 'Aria'} · {LANGUAGE_LABELS[w.language] || 'Français'} · {__(':min min', { min: w.duration_min })}
                                                </p>
                                            </div>
                                        </div>
                                        <Badge className="shrink-0" variant={st.variant}>{st.label}</Badge>
                                    </div>
                                    {w.subtitle && <p className="line-clamp-2 text-sm text-muted-foreground">{w.subtitle}</p>}
                                    <div className="flex flex-wrap items-center gap-x-4 gap-y-1.5 pt-0.5 text-xs text-label-2">
                                        {host && (
                                            <span className="inline-flex items-center gap-1 font-mono text-label-2">
                                                <Globe className="size-3.5 text-label-3" />{host}
                                            </span>
                                        )}
                                        <span className="inline-flex items-center gap-1">
                                            <Users className="size-3.5 text-label-3" />
                                            {__(':n lead(s)', { n: w.registrations_count })}
                                        </span>
                                        <span className="inline-flex items-center gap-1">
                                            <Flame className="size-3.5 text-label-3" />
                                            {__(':n hot', { n: w.hot_leads_count ?? 0 })}
                                        </span>
                                    </div>
                                </div>
                                <div className="flex flex-wrap items-center justify-between gap-2 border-t border-hairline pt-3">
                                    <span className="min-w-0 flex-1 truncate font-mono text-xs text-label-3">{w.public_path}</span>
                                    <div className="flex shrink-0 items-center gap-1.5">
                                        <Button variant="ghost" size="sm" asChild>
                                            <Link to={`/app/webinars/${w.id}/rehearsal`}>
                                                <Play className="size-3.5" />{__('Test live')}
                                            </Link>
                                        </Button>
                                        <Button variant="ghost" size="sm" onClick={() => duplicate(w.id)}>
                                            <Copy className="size-3.5" />{__('Duplicate')}
                                        </Button>
                                        <Button variant="outline" size="sm" asChild>
                                            <Link to={`/app/webinars/${w.id}`}>{__('Configure')}</Link>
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

/** Detailed Lead Card modal with AI score, structured summary, qualification answers, links & transcript. */
function LeadDetailDialog({ lead, open, onOpenChange, hotThreshold }) {
    if (!lead) return null;
    const summary = lead.ai_summary || null;
    const breakdown = summary?.fit_breakdown || null;
    const answers = Object.entries(lead.qualification_answers || {});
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
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-hairline bg-fill-1/60 p-4">
                        <div className="flex flex-wrap items-center gap-2">
                            {tierBadge(lead.qualification_tier, lead.qualification_score)}
                            {summary?.urgency && (
                                <Badge variant="outline">{__('Urgency')}: {summary.urgency}</Badge>
                            )}
                            {summary?.buying_intent && (
                                <Badge variant="outline">{__('Intent')}: {summary.buying_intent}</Badge>
                            )}
                        </div>
                        <div className="text-xs text-label-2 tabular-nums">
                            {lead.duration_sec > 0
                                ? __(':min min demo', { min: Math.max(1, Math.round(lead.duration_sec / 60)) })
                                : (lead.attended_at ? __('Demo started') : __('Registered only'))}
                            {lead.registered_at ? ` · ${dateTimeOf(lead.registered_at)}` : ''}
                        </div>
                    </div>

                    {/* AI Executive Summary */}
                    <div className="grid gap-3">
                        <h3 className="text-sm font-semibold text-label-1">{__('AI lead summary')}</h3>
                        {summary ? (
                            <div className="grid gap-3 rounded-xl border border-hairline p-4 text-sm">
                                {summary.overview && (
                                    <p className="leading-relaxed text-label-1">{summary.overview}</p>
                                )}
                                {summary.use_case && (
                                    <div className="grid gap-1">
                                        <p className="text-xs font-medium text-label-3">{__('Use case')}</p>
                                        <p className="text-label-2">{summary.use_case}</p>
                                    </div>
                                )}
                                {summary.pain_points?.length > 0 && (
                                    <div className="grid gap-1">
                                        <p className="text-xs font-medium text-label-3">{__('Pain points')}</p>
                                        <ul className="list-disc space-y-1 pl-4 text-label-2">
                                            {summary.pain_points.map((p, i) => <li key={i}>{p}</li>)}
                                        </ul>
                                    </div>
                                )}
                                {summary.objections?.length > 0 && (
                                    <div className="grid gap-1">
                                        <p className="text-xs font-medium text-label-3">{__('Objections expressed')}</p>
                                        <ul className="list-disc space-y-1 pl-4 text-label-2">
                                            {summary.objections.map((o, i) => <li key={i}>{o}</li>)}
                                        </ul>
                                    </div>
                                )}
                                {summary.next_steps?.length > 0 && (
                                    <div className="grid gap-1">
                                        <p className="text-xs font-medium text-label-3">{__('Recommended next steps')}</p>
                                        <ul className="list-disc space-y-1 pl-4 text-label-1">
                                            {summary.next_steps.map((s, i) => <li key={i}>{s}</li>)}
                                        </ul>
                                    </div>
                                )}
                                {breakdown && (
                                    <div className="grid gap-2 border-t border-hairline pt-3 sm:grid-cols-2">
                                        {[
                                            ['product_fit', __('Product fit')],
                                            ['budget', __('Budget')],
                                            ['urgency', __('Urgency')],
                                            ['intent', __('Buying intent')],
                                        ].map(([k, lbl]) => {
                                            const val = Math.min(25, Math.max(0, Number(breakdown[k]) || 0));
                                            return (
                                                <div key={k} className="grid gap-1 text-xs">
                                                    <div className="flex justify-between text-label-2">
                                                        <span>{lbl}</span>
                                                        <span className="tabular-nums font-medium">{val}/25</span>
                                                    </div>
                                                    <div className="h-1.5 overflow-hidden rounded-full bg-fill-2">
                                                        <div className="h-full rounded-full bg-primary" style={{ width: `${(val / 25) * 100}%` }} />
                                                    </div>
                                                </div>
                                            );
                                        })}
                                    </div>
                                )}
                            </div>
                        ) : (
                            <p className="rounded-xl border border-hairline p-4 text-sm text-muted-foreground">
                                {__('The AI score and summary are generated automatically as soon as the prospect concludes their live demo (threshold for hot leads: :n/100).', { n: hotThreshold })}
                            </p>
                        )}
                    </div>

                    {/* Qualification Answers */}
                    {answers.length > 0 && (
                        <div className="grid gap-2">
                            <h3 className="text-sm font-semibold text-label-1">{__('Qualification answers')}</h3>
                            <div className="grid gap-2 sm:grid-cols-2">
                                {answers.map(([k, v]) => (
                                    <div key={k} className="rounded-lg border border-hairline bg-fill-1/40 p-3">
                                        <p className="font-mono text-[11px] text-label-3">{k}</p>
                                        <p className="mt-1 text-sm text-label-1">{String(v)}</p>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}

                    {/* Shared & Opened Smart Links */}
                    {links.length > 0 && (
                        <div className="grid gap-2">
                            <h3 className="text-sm font-semibold text-label-1">{__('Smart links')}</h3>
                            <div className="grid gap-2">
                                {links.map((lk, idx) => (
                                    <div key={idx} className="flex items-center justify-between gap-2 rounded-lg border border-hairline p-3 text-sm">
                                        <div className="min-w-0">
                                            <p className="font-medium text-label-1">{lk.label}</p>
                                            <p className="truncate text-xs text-label-3">{lk.url}</p>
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
                        <h3 className="text-sm font-semibold text-label-1">{__('Conversation transcript')} ({turns.length})</h3>
                        {turns.length === 0 ? (
                            <p className="text-sm text-muted-foreground">{__('No spoken or written exchange recorded for this lead yet.')}</p>
                        ) : (
                            <div className="grid gap-2 rounded-xl border border-hairline bg-fill-1/30 p-3.5">
                                {turns.map((t, idx) => {
                                    const isUser = t.kind === 'participant_q';
                                    return (
                                        <div key={idx} className={cn('flex', isUser ? 'justify-end' : 'justify-start')}>
                                            <div className={cn(
                                                'max-w-[85%] rounded-xl px-3 py-2 text-xs leading-relaxed',
                                                isUser ? 'bg-primary text-primary-foreground' : 'bg-surface border border-hairline text-label-1',
                                            )}>
                                                <p className="mb-0.5 text-[10px] font-semibold opacity-70">{t.author_name || (isUser ? fullName : 'Agent')}</p>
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

    const report = data?.data ?? null;
    const metrics = report?.metrics ?? {
        registrations: webinar.registrations_count ?? 0,
        attendees: webinar.attendees_count ?? 0,
        visit_to_demo_rate: 0,
        hot_leads: 0,
        engaged_demos: 0,
        links_opened: 0,
        avg_duration_min: 0,
        avg_score: null,
    };
    const funnel = report?.funnel ?? {
        page_visits: 0,
        form_started: 0,
        leads_captured: 0,
        demos: 0,
        engaged_demos: 0,
        links_shared: 0,
        links_opened: 0,
    };
    const scoreMix = report?.score_mix ?? {
        hot: 0,
        warm: 0,
        cold: 0,
        unscored: 0,
        scored: 0,
        avg_score: null,
        hot_threshold: webinar.hot_score_threshold ?? 70,
    };

    const funnelSteps = [
        { key: 'page_visits', label: __('Page visits'), hint: __('Demo page or embed opened'), count: funnel.page_visits },
        { key: 'form_started', label: __('Form started'), hint: __('Visitor began entering details'), count: funnel.form_started },
        { key: 'leads_captured', label: __('Leads captured'), hint: __('Form submitted'), count: funnel.leads_captured },
        { key: 'demos', label: __('Demos'), hint: __('Joined the live AI agent'), count: funnel.demos },
        { key: 'engaged_demos', label: __('Engaged demos'), hint: __('2+ minutes or active Q&A'), count: funnel.engaged_demos },
        { key: 'links_shared', label: __('Smart links shared'), hint: __('Sent by the agent during the call'), count: funnel.links_shared },
        { key: 'links_opened', label: __('Smart links opened'), hint: __('Clicked by the prospect'), count: funnel.links_opened },
    ];
    const maxFunnel = Math.max(1, funnelSteps[0].count);

    const registrants = report?.registrants ?? [];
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
                <Card className="p-4">
                    <p className="text-xs text-label-2">{__('Visit → Demo')}</p>
                    <p className="mt-1 text-2xl font-semibold tabular-nums">{metrics.visit_to_demo_rate ?? 0}%</p>
                    <p className="mt-0.5 text-xs text-label-3">{__(':demos demo(s) from :visits visit(s)', { demos: funnel.demos, visits: funnel.page_visits })}</p>
                </Card>
                <Card className="p-4">
                    <p className="text-xs text-label-2">{__('Hot leads')}</p>
                    <p className="mt-1 text-2xl font-semibold tabular-nums">{metrics.hot_leads ?? 0}</p>
                    <p className="mt-0.5 text-xs text-label-3">{__('Score :n/100 or higher', { n: scoreMix.hot_threshold })}</p>
                </Card>
                <Card className="p-4">
                    <p className="text-xs text-label-2">{__('Engaged demos')}</p>
                    <p className="mt-1 text-2xl font-semibold tabular-nums">{metrics.engaged_demos ?? 0}</p>
                    <p className="mt-0.5 text-xs text-label-3">{__('Avg. duration: :min min', { min: metrics.avg_duration_min })}</p>
                </Card>
                <Card className="p-4">
                    <p className="text-xs text-label-2">{__('Smart links opened')}</p>
                    <p className="mt-1 text-2xl font-semibold tabular-nums">{metrics.links_opened ?? 0}</p>
                    <p className="mt-0.5 text-xs text-label-3">{__(':n shared during demos', { n: funnel.links_shared })}</p>
                </Card>
            </div>

            {/* Demo Funnel Card */}
            <Card className="grid gap-4 p-5 sm:p-6">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 className="flex items-center gap-2 text-base font-semibold">
                            <TrendingUp className="size-4 text-primary" />{__('Demo funnel')}
                        </h2>
                        <p className="text-xs text-muted-foreground">
                            {__('From first website visit to smart link opened.')}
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
                                    <p className="truncate text-sm font-medium text-label-1">{step.label}</p>
                                    <p className="truncate text-xs text-label-3">{step.hint}</p>
                                </div>
                                <div className="h-6 overflow-hidden rounded-md bg-fill-1">
                                    {widthPct > 0 && (
                                        <div
                                            className="h-full rounded-md bg-primary/80 transition-[width] duration-300"
                                            style={{ width: `${widthPct}%`, opacity: Math.max(0.45, 1 - idx * 0.07) }}
                                        />
                                    )}
                                </div>
                                <div className="flex items-baseline justify-end gap-2 tabular-nums">
                                    <span className="text-sm font-semibold text-label-1">{step.count}</span>
                                    <span className="w-11 text-right text-xs text-label-3">{conv !== null ? `${conv}%` : '—'}</span>
                                </div>
                            </div>
                        );
                    })}
                </div>

                {/* Score Mix Bar */}
                <div className="grid gap-2 border-t border-hairline pt-4">
                    <div className="flex flex-wrap items-center justify-between gap-2 text-xs">
                        <span className="font-medium text-label-2">{__('Score mix of demos')}</span>
                        <div className="flex flex-wrap items-center gap-3 text-label-2">
                            <span className="inline-flex items-center gap-1.5">
                                <span className="size-2 rounded-full bg-success" />
                                {__('Hot')} ({scoreMix.hot})
                            </span>
                            <span className="inline-flex items-center gap-1.5">
                                <span className="size-2 rounded-full bg-warning" />
                                {__('Warm lead')} ({scoreMix.warm})
                            </span>
                            <span className="inline-flex items-center gap-1.5">
                                <span className="size-2 rounded-full bg-fill-4" />
                                {__('Cold')} ({scoreMix.cold})
                            </span>
                        </div>
                    </div>
                    <div className="flex h-2.5 overflow-hidden rounded-full bg-fill-2">
                        {scoreMix.scored > 0 && (
                            <>
                                {scoreMix.hot > 0 && <div className="bg-success" style={{ width: `${(scoreMix.hot / scoreMix.scored) * 100}%` }} />}
                                {scoreMix.warm > 0 && <div className="bg-warning" style={{ width: `${(scoreMix.warm / scoreMix.scored) * 100}%` }} />}
                                {scoreMix.cold > 0 && <div className="bg-fill-4" style={{ width: `${(scoreMix.cold / scoreMix.scored) * 100}%` }} />}
                            </>
                        )}
                    </div>
                </div>
            </Card>

            {/* Lead List */}
            {report && (
                <Card className="grid gap-4 p-5 sm:p-6">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <h3 className="text-base font-semibold">{__('Captured leads')} ({filteredLeads.length})</h3>
                        <div className="flex flex-wrap items-center gap-1">
                            {[
                                ['all', __('All')],
                                ['hot', __('Hot')],
                                ['warm', __('Warm lead')],
                                ['cold', __('Cold')],
                            ].map(([k, lbl]) => (
                                <button
                                    key={k}
                                    type="button"
                                    onClick={() => setTierFilter(k)}
                                    className={cn(
                                        'rounded-full px-3 py-1 text-xs font-medium transition-colors',
                                        tierFilter === k ? 'bg-primary text-primary-foreground' : 'text-label-2 hover:bg-fill-1',
                                    )}
                                >
                                    {lbl}
                                </button>
                            ))}
                        </div>
                    </div>

                    {filteredLeads.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            {registrants.length === 0
                                ? __('No lead yet. Activate your agent and install the embed script on your website or share the direct demo link.')
                                : __('No lead matches this score filter.')}
                        </p>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full text-left text-sm">
                                <thead className="border-b border-hairline text-xs text-label-3">
                                    <tr>
                                        <th className="py-2 pr-3 font-medium">{__('Prospect')}</th>
                                        <th className="py-2 pr-3 font-medium">{__('Qualification score')}</th>
                                        <th className="py-2 pr-3 font-medium">{__('Demo')}</th>
                                        <th className="py-2 pr-3 font-medium">{__('AI summary')}</th>
                                        <th className="py-2 text-right font-medium">{__('Details')}</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-hairline">
                                    {filteredLeads.map((r) => (
                                        <tr
                                            key={r.id}
                                            className="cursor-pointer transition-colors hover:bg-fill-1/60"
                                            onClick={() => setSelectedLead(r)}
                                        >
                                            <td className="py-3 pr-3">
                                                <p className="font-medium text-label-1">{[r.first_name, r.last_name].filter(Boolean).join(' ') || r.email}</p>
                                                <p className="text-xs text-label-3">{r.email}{r.company_name ? ` · ${r.company_name}` : ''}</p>
                                            </td>
                                            <td className="py-3 pr-3">
                                                {tierBadge(r.qualification_tier, r.qualification_score)}
                                            </td>
                                            <td className="py-3 pr-3 text-xs text-label-2">
                                                {r.attended_at
                                                    ? (r.duration_sec > 0 ? `${Math.max(1, Math.round(r.duration_sec / 60))} min` : __('Attended'))
                                                    : <span className="text-label-3">—</span>}
                                            </td>
                                            <td className="max-w-xs py-3 pr-3 text-xs text-label-2">
                                                <p className="line-clamp-2">{r.ai_summary?.overview || __('Waiting for call completion…')}</p>
                                            </td>
                                            <td className="py-3 text-right">
                                                <Button type="button" variant="outline" size="sm" onClick={(e) => { e.stopPropagation(); setSelectedLead(r); }}>
                                                    {__('Open lead card')}
                                                </Button>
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
            />
        </div>
    );
}

/** Dynamic Composio MCP actions & live whitelist editor (CRM push & team alerts). */
function WebinarMcpPolicyPanel({ workspace, webinar, mcpPolicy, setMcpPolicy, savingMcp, setSavingMcp, reload }) {
    const [toolsByToolkit, setToolsByToolkit] = useState({});
    const [loadingToolkit, setLoadingToolkit] = useState({});
    const [toolErrors, setToolErrors] = useState({});

    const fallbackToolkits = [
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
        if (lower.includes('score')) return '{qualification_score}';
        if (lower.includes('summary') || lower.includes('note') || lower.includes('text')) return '{summary}';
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
                    <h2 className="text-base font-semibold">{__('CRM & team alerts')}</h2>
                    <p className="mt-1 text-sm text-muted-foreground">
                        {__('Push every qualified lead, score and AI summary into your CRM (HubSpot, Salesforce, Pipedrive, Google Sheets…) or alert your team in Slack & Teams.')}
                    </p>
                </div>
                <Button variant="outline" size="sm" asChild>
                    <Link to="/app/company?tab=integrations">{__('Manage Composio accounts')}</Link>
                </Button>
            </div>

            <div className="grid gap-3 border-t border-hairline pt-4">
                <div className="flex items-center justify-between gap-2">
                    <h3 className="text-sm font-medium">{__('Automated post-demo actions')}</h3>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() => {
                            loadTools(defaultFunnelToolkit);
                            setMcpPolicy((p) => ({
                                ...p,
                                funnel_actions: [...(p.funnel_actions || []), {
                                    trigger: 'funnel_end',
                                    toolkit: defaultFunnelToolkit,
                                    tool: '',
                                    params: { email: '{email}', first_name: '{first_name}', score: '{qualification_score}', summary: '{summary}' },
                                }],
                            }));
                        }}
                    >
                        <Plus className="size-3.5" />{__('Add CRM or alert action')}
                    </Button>
                </div>
                {(mcpPolicy.funnel_actions || []).map((act, i) => {
                    const discovered = toolsByToolkit[act.toolkit] || [];
                    const selectedToolObj = discovered.find((t) => t.name === act.tool);
                    const paramEntries = Object.entries(act.params || {});
                    return (
                        <div key={`fa-${i}`} className="grid gap-3 rounded-lg border border-hairline p-3.5">
                            <div className="grid gap-2 sm:grid-cols-[175px_185px_1fr_auto]">
                                <Select
                                    value={act.trigger}
                                    onValueChange={(trigger) => setMcpPolicy((p) => ({
                                        ...p,
                                        funnel_actions: p.funnel_actions.map((x, idx) => (idx === i ? { ...x, trigger } : x)),
                                    }))}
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
                                            ({__('Variables:')} {'{email}'}, {'{first_name}'}, {'{company}'}, {'{qualification_score}'}, {'{qualification_tier}'}, {'{summary}'})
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
                        <p className="text-xs text-muted-foreground">{__('Only tools listed here can be invoked by the AI agent during a live call.')}</p>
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
                                {(discovered.length > 0 || loadingToolkit[lt.toolkit] || !Array.isArray(toolsByToolkit[lt.toolkit])) ? (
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
                            toast.success(__('Integrations saved.'));
                        } catch (err) {
                            toast.error(humanError(err));
                        } finally {
                            setSavingMcp(false);
                        }
                    }}
                >
                    <Save className="size-4" aria-hidden />
                    {__('Save integrations')}
                </Button>
            </div>
        </Card>
    );
}

/** Step 2: Enterprise Knowledge Base linkage for the AI Demo Agent. */
function DemoKnowledgePanel({ workspace, webinar, meta, setMeta, onSave, saving }) {
    const { data, loading, error, reload } = useResource(
        () => api('GET', `/api/workspaces/${workspace.id}/knowledge?kind=knowledge`),
        `demo-kb-${workspace.id}`,
    );

    const kb = data?.data ?? null;
    const folders = kb?.folders ?? [];
    const allItems = (kb?.items ?? []).filter((it) => it.active);
    const selectedFolder = meta.kb_folder_id || '__all__';
    const matchingItems = selectedFolder === '__all__'
        ? allItems
        : allItems.filter((it) => it.folder_id === selectedFolder);

    const folderOptions = [
        { value: '__all__', label: __('Entire active Knowledge Base (:n items)', { n: allItems.length }) },
        ...folders.map((f) => ({ value: f.id, label: `${f.name} (${f.items_count ?? 0})` })),
    ];

    return (
        <div className="grid gap-4" data-testid="demo-knowledge-panel">
            <Card className="grid gap-5 p-5 sm:p-6">
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <h2 className="flex items-center gap-2 text-base font-semibold">
                            <BookOpenText className="size-4 text-primary" />{__('Product knowledge base')}
                        </h2>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {__('Add your website pages, product documentation, pricing and integrations. Your agent answers strictly from these sources so you stay in control.')}
                        </p>
                    </div>
                    <Button variant="outline" size="sm" asChild>
                        <Link to="/app/knowledge">
                            <ExternalLink className="size-3.5" />{__('Manage Knowledge Base')}
                        </Link>
                    </Button>
                </div>

                <div className="grid gap-3 sm:max-w-lg">
                    <div className="grid gap-2">
                        <Label>{__('Knowledge scope for this agent')}</Label>
                        <Select
                            value={selectedFolder}
                            onValueChange={(v) => setMeta((m) => ({ ...m, kb_folder_id: v === '__all__' ? null : v }))}
                            options={folderOptions}
                        />
                    </div>
                </div>

                {loading && !kb && <Loading />}
                {error && <LoadError error={error} retry={reload} />}

                {kb && (
                    <div className="grid gap-3">
                        <div className="grid gap-3 sm:grid-cols-3">
                            <div className="rounded-lg border border-hairline p-3">
                                <p className="text-xs text-label-2">{__('Active sources')}</p>
                                <p className="mt-1 text-xl font-semibold tabular-nums">{matchingItems.length}</p>
                            </div>
                            <div className="rounded-lg border border-hairline p-3">
                                <p className="text-xs text-label-2">{__('Indexed chunks')}</p>
                                <p className="mt-1 text-xl font-semibold tabular-nums">{kb.stats?.indexed_chunks ?? 0}</p>
                            </div>
                            <div className="rounded-lg border border-hairline p-3">
                                <p className="text-xs text-label-2">{__('Web pages & docs')}</p>
                                <p className="mt-1 text-xl font-semibold tabular-nums">{kb.stats?.urls_count ?? 0}</p>
                            </div>
                        </div>

                        {matchingItems.length === 0 ? (
                            <div className="rounded-xl border border-dashed border-stroke p-6 text-center">
                                <p className="text-sm font-medium text-label-1">{__('No active document in this scope yet')}</p>
                                <p className="mt-1 text-xs text-muted-foreground">
                                    {__('Import website URLs, product docs, pricing sheets or free text notes in your Knowledge Base so :agent can answer prospect questions accurately.', { agent: webinar.agent_name || 'Aria' })}
                                </p>
                                <Button variant="outline" size="sm" className="mt-3" asChild>
                                    <Link to="/app/knowledge">{__('Add product knowledge')}</Link>
                                </Button>
                            </div>
                        ) : (
                            <div className="grid gap-2">
                                <p className="text-xs font-medium text-label-2">{__('Ready sources accessible during live demos')}</p>
                                <div className="subtle-scroll grid max-h-72 gap-2 overflow-y-auto overscroll-contain pr-1">
                                    {matchingItems.slice(0, 20).map((it) => (
                                        <div key={it.id} className="flex items-center justify-between gap-3 rounded-lg border border-hairline px-3.5 py-2.5 text-sm">
                                            <div className="min-w-0">
                                                <p className="truncate font-medium text-label-1">{it.title}</p>
                                                <p className="truncate text-xs text-label-3">{it.source_url || it.original_name || it.kind}</p>
                                            </div>
                                            <Badge variant={it.rag_status === 'indexed' || it.rag_status === 'ready' ? 'success' : 'outline'}>
                                                {it.rag_status === 'indexed' || it.rag_status === 'ready' ? __('Indexed') : it.rag_status}
                                            </Badge>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        )}
                    </div>
                )}

                <div className="flex items-center justify-end gap-2 border-t border-hairline pt-4">
                    <Button type="button" busy={saving} onClick={onSave}>
                        <Save className="size-4" aria-hidden />{__('Save knowledge scope')}
                    </Button>
                </div>
            </Card>
        </div>
    );
}

/** 4-Step Guided AI Demo Agent Studio (/app/webinars/:id & /app/demos/:id). */
export function WebinarStudio() {
    const { id } = useParams();
    const { role, workspace } = useSession();
    const navigate = useNavigate();
    const [tab, setTab] = useState('agent');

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
    const [togglingLive, setTogglingLive] = useState(false);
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
            schedule_mode: webinar.schedule_mode || 'evergreen',
            starts_at: formatDateTimeInput(webinar.starts_at),
            duration_min: String(webinar.duration_min || 15),
            timezone: webinar.timezone || 'Europe/Paris',
            max_seats: webinar.max_seats ? String(webinar.max_seats) : '',
            voice: webinar.voice || 'brise',
            agent_name: webinar.agent_name || 'Aria',
            language: webinar.language || 'fr',
            product_url: webinar.product_url || '',
            demo_plan: webinar.demo_plan || '',
            qualification_questions: Array.isArray(webinar.qualification_questions) ? webinar.qualification_questions : [],
            smart_links: Array.isArray(webinar.smart_links) ? webinar.smart_links : [],
            hot_score_threshold: Number(webinar.hot_score_threshold ?? 70),
            kb_folder_id: webinar.kb_folder_id || null,
            embed_config: {
                button_label: webinar.embed_config?.button_label || __('Book a live demo'),
                floating: webinar.embed_config?.floating !== false,
                position: webinar.embed_config?.position || 'bottom-right',
            },
            presenter_instructions: webinar.presenter_instructions || '',
            cta_label: webinar.cta?.label || '',
            cta_url: webinar.cta?.url || '',
            cta_description: webinar.cta?.description || '',
        });
    }, [webinar?.updated_at, webinar?.id]);

    if (!canSeeTeams(role)) {
        return <><PageHeader title={__('Demo agent studio')} /><Forbidden /></>;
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
            toast.success(__('Visual scenes saved.'));
        } catch (err) {
            toast.error(humanError(err));
        } finally {
            setSavingSlides(false);
        }
    };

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
                schedule_mode: m.schedule_mode,
                starts_at: m.starts_at ? new Date(m.starts_at).toISOString() : null,
                duration_min: Number(m.duration_min) || 15,
                timezone: m.timezone,
                max_seats: m.max_seats ? Number(m.max_seats) : null,
                voice: m.voice,
                agent_name: m.agent_name,
                language: m.language,
                product_url: m.product_url,
                demo_plan: m.demo_plan,
                qualification_questions: m.qualification_questions,
                smart_links: m.smart_links.filter((l) => l.label?.trim() && l.url?.trim()),
                hot_score_threshold: Number(m.hot_score_threshold) || 70,
                kb_folder_id: m.kb_folder_id || null,
                embed_config: m.embed_config,
                presenter_instructions: m.presenter_instructions,
                cta: (m.cta_label?.trim() || m.cta_url?.trim())
                    ? { label: m.cta_label.trim(), url: m.cta_url.trim(), description: (m.cta_description || '').trim() }
                    : null,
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
            const nextStatus = isActive ? 'draft' : 'live';
            await api('PATCH', `/api/workspaces/${workspace.id}/webinars/${id}`, {
                status: nextStatus,
                ...(nextStatus === 'live' && meta.schedule_mode === 'fixed' && !meta.starts_at ? { schedule_mode: 'evergreen' } : {}),
            });
            await reload();
            toast.success(nextStatus === 'live' ? __('Demo agent is now live and ready for visitors.') : __('Demo agent paused (draft).'));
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

    const copyText = (text, msg = __('Copied to clipboard.')) => {
        navigator.clipboard?.writeText(text)
            .then(() => toast.success(msg))
            .catch(() => {});
    };

    const statuses = STATUS_META();
    const deckDirty = JSON.stringify(slides) !== JSON.stringify(savedSlides);
    const totalDurationMin = Math.max(1, Math.round(slides.reduce((sum, s) => sum + (Number(s.duration_sec) || 0), 0) / 60));
    const videoOptions = [
        { value: '__none__', label: __('No video selected') },
        ...tutorials.map((t) => ({ value: t.video.id, label: t.title })),
    ];
    const isActive = webinar && (webinar.status === 'live' || webinar.status === 'scheduled');

    const embedScriptTag = webinar && meta
        ? `<script src="${webinar.embed_script_url || `${window.location.origin}/embed/demo.js`}" data-demo="${webinar.slug}" data-label="${(meta.embed_config?.button_label || 'Demander une démo').replace(/"/g, '&quot;')}"${meta.embed_config?.floating === false ? ' data-floating="false"' : ''}${meta.embed_config?.position === 'bottom-left' ? ' data-position="bottom-left"' : ''} async></script>`
        : '';
    const triggerButtonSnippet = webinar
        ? `<button data-demo-trigger="${webinar.slug}">${meta?.embed_config?.button_label || 'Demander une démo'}</button>`
        : '';

    return (
        <>
            <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                <div className="flex flex-wrap items-center gap-2.5">
                    <Link to="/app/webinars" className="inline-flex items-center gap-1.5 text-sm text-label-2 transition-colors hover:text-label-1">
                        <ArrowLeft className="size-4" />{__('All demo agents')}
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
                        title={__('Delete this demo agent?')}
                        description={__('Its demo plan, leads, transcripts and analytics will be permanently deleted.')}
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
                            <span className="mt-1 grid size-10 shrink-0 place-items-center rounded-xl bg-primary/10 text-primary" aria-hidden>
                                <Radio className="size-5" />
                            </span>
                            <div className="grid min-w-0 flex-1 gap-1">
                                <h1 className="max-w-4xl text-2xl font-semibold tracking-tight text-label-1 sm:text-3xl">{webinar.title}</h1>
                                <p className="max-w-3xl text-sm leading-relaxed text-muted-foreground">
                                    {webinar.agent_name || 'Aria'} · {LANGUAGE_LABELS[webinar.language] || 'Français'} ({__('25+ languages auto')})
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
                            {isActive && (
                                <Button variant="outline" size="sm" asChild>
                                    <a href={webinar.public_path} target="_blank" rel="noopener noreferrer">
                                        <ExternalLink className="size-3.5" />{__('Open demo page')}
                                    </a>
                                </Button>
                            )}
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => {
                                    if (!isActive) {
                                        toast.warning(__('Link copied — activate this agent before sharing it with prospects.'));
                                    } else {
                                        toast.success(__('Demo link copied.'));
                                    }
                                    navigator.clipboard?.writeText(webinar.public_url).catch(() => {});
                                }}
                            >
                                <Copy className="size-3.5" />{__('Copy demo link')}
                            </Button>
                        </div>
                    </header>

                    {/* 4-Step Builder + Leads & Insights Tabs */}
                    <div className="no-scrollbar mb-5 flex items-center gap-1.5 overflow-x-auto border-b border-hairline pb-3" role="tablist">
                        {[
                            ['agent', __('1. Agent & Plan')],
                            ['knowledge', __('2. Knowledge')],
                            ['qualification', __('3. Qualification & Scoring')],
                            ['embed', __('4. Embed & CRM')],
                            ['insights', webinar.registrations_count > 0 ? `${__('Leads & Insights')} (${webinar.registrations_count})` : __('Leads & Insights')],
                        ].map(([key, label]) => (
                            <button
                                key={key}
                                type="button"
                                role="tab"
                                aria-selected={tab === key}
                                onClick={() => setTab(key)}
                                className={cn(
                                    'inline-flex h-9 shrink-0 items-center whitespace-nowrap rounded-full px-3.5 text-sm font-medium transition-colors duration-150 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring',
                                    tab === key ? 'bg-primary text-primary-foreground' : 'text-label-2 hover:bg-fill-1 hover:text-label-1',
                                )}
                            >
                                {label}
                            </button>
                        ))}
                    </div>

                    {/* STEP 1: AGENT PERSONA, DEMO PLAN, SMART LINKS & VISUAL SCENES */}
                    {tab === 'agent' && (
                        <div className="grid gap-5" data-testid="demo-step-agent">
                            <Card className="p-5 sm:p-6">
                                <form className="grid gap-4" onSubmit={(e) => { e.preventDefault(); patchAgent(); }}>
                                    <div>
                                        <h2 className="text-base font-semibold">{__('Agent identity & demo plan')}</h2>
                                        <p className="mt-0.5 text-xs text-muted-foreground">
                                            {__('Configure your AI presenter persona, voice, product URL and the live walkthrough flow.')}
                                        </p>
                                    </div>

                                    <div className="grid gap-3 sm:grid-cols-2">
                                        <div className="grid gap-2">
                                            <Label htmlFor="da-title">{__('Demo title')}</Label>
                                            <Input id="da-title" value={meta.title} onChange={(e) => setMeta((m) => ({ ...m, title: e.target.value }))} required maxLength={160} />
                                        </div>
                                        <div className="grid gap-2">
                                            <Label htmlFor="da-sub">{__('Subtitle on the lobby')}</Label>
                                            <Input id="da-sub" value={meta.subtitle} onChange={(e) => setMeta((m) => ({ ...m, subtitle: e.target.value }))} maxLength={260} />
                                        </div>
                                    </div>

                                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                        <div className="grid gap-2">
                                            <Label htmlFor="da-agent">{__('Agent name')}</Label>
                                            <Input id="da-agent" value={meta.agent_name} onChange={(e) => setMeta((m) => ({ ...m, agent_name: e.target.value }))} maxLength={80} />
                                        </div>
                                        <div className="grid gap-2">
                                            <Label>{__('Primary language')}</Label>
                                            <Select value={meta.language} onValueChange={(language) => setMeta((m) => ({ ...m, language }))} options={LANGUAGE_OPTIONS()} />
                                        </div>
                                        <div className="grid gap-2">
                                            <Label>{__('Voice')}</Label>
                                            <Select value={meta.voice} onValueChange={(voice) => setMeta((m) => ({ ...m, voice }))} options={VOICE_OPTIONS()} />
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

                                    <div className="grid gap-2">
                                        <Label htmlFor="da-product-url">{__('Product URL')}</Label>
                                        <Input
                                            id="da-product-url"
                                            value={meta.product_url}
                                            onChange={(e) => setMeta((m) => ({ ...m, product_url: e.target.value }))}
                                            placeholder="https://app.monproduit.com"
                                            maxLength={500}
                                        />
                                        <p className="text-xs text-label-3">{__('Displayed in the live call browser frame and used as context during the product demo.')}</p>
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="da-plan">{__('Demo plan')}</Label>
                                        <Textarea
                                            id="da-plan"
                                            rows={5}
                                            value={meta.demo_plan}
                                            onChange={(e) => setMeta((m) => ({ ...m, demo_plan: e.target.value }))}
                                            placeholder={DEFAULT_DEMO_PLAN()}
                                        />
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="da-inst">{__('Additional instructions & boundaries')}</Label>
                                        <Textarea
                                            id="da-inst"
                                            rows={3}
                                            value={meta.presenter_instructions}
                                            onChange={(e) => setMeta((m) => ({ ...m, presenter_instructions: e.target.value }))}
                                            placeholder={__('Tone of voice, ICP positioning, pricing guidelines or topics to avoid')}
                                        />
                                    </div>

                                    <div className="grid gap-3 border-t border-hairline pt-4 sm:grid-cols-2">
                                        <div className="grid gap-2">
                                            <Label htmlFor="da-cta-lbl">{__('Primary next-step CTA label')}</Label>
                                            <Input id="da-cta-lbl" value={meta.cta_label} onChange={(e) => setMeta((m) => ({ ...m, cta_label: e.target.value }))} placeholder={__('Book a call with the founder')} />
                                        </div>
                                        <div className="grid gap-2">
                                            <Label htmlFor="da-cta-url">{__('Primary CTA URL')}</Label>
                                            <Input id="da-cta-url" value={meta.cta_url} onChange={(e) => setMeta((m) => ({ ...m, cta_url: e.target.value }))} placeholder="https://cal.com/..." />
                                        </div>
                                    </div>

                                    <div className="flex justify-end border-t border-hairline pt-4">
                                        <Button type="submit" busy={savingMeta}>
                                            <Save className="size-4" aria-hidden />{__('Save agent & plan')}
                                        </Button>
                                    </div>
                                </form>
                            </Card>

                            {/* Smart Links Card */}
                            <Card className="grid gap-4 p-5 sm:p-6">
                                <div className="flex flex-wrap items-start justify-between gap-2">
                                    <div>
                                        <h2 className="flex items-center gap-2 text-base font-semibold">
                                            <Link2 className="size-4 text-primary" />{__('Smart links shared during demos')}
                                        </h2>
                                        <p className="mt-0.5 text-xs text-muted-foreground">
                                            {__('Your agent can push these links live into the prospect Links panel (booking, free trial, pricing page) with automatic click tracking.')}
                                        </p>
                                    </div>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() => setMeta((m) => ({
                                            ...m,
                                            smart_links: [...(m.smart_links || []), { id: `link_${(m.smart_links || []).length + 1}`, label: '', url: '', description: '' }],
                                        }))}
                                    >
                                        <Plus className="size-3.5" />{__('Add smart link')}
                                    </Button>
                                </div>

                                {(meta.smart_links || []).length === 0 ? (
                                    <p className="text-sm text-muted-foreground">{__('No smart link configured yet. Add your booking calendar, free trial or pricing page.')}</p>
                                ) : (
                                    <div className="grid gap-3">
                                        {(meta.smart_links || []).map((lk, idx) => (
                                            <div key={lk.id || idx} className="grid gap-2 rounded-lg border border-hairline p-3 sm:grid-cols-[1fr_1.3fr_auto]">
                                                <div className="grid gap-2">
                                                    <Label>{__('Link label')}</Label>
                                                    <Input
                                                        value={lk.label || ''}
                                                        onChange={(e) => setMeta((m) => ({
                                                            ...m,
                                                            smart_links: m.smart_links.map((x, i) => (i === idx ? { ...x, label: e.target.value } : x)),
                                                        }))}
                                                        placeholder={__('e.g. Book a 15-min founder call')}
                                                    />
                                                </div>
                                                <div className="grid gap-2">
                                                    <Label>{__('Destination URL')}</Label>
                                                    <Input
                                                        value={lk.url || ''}
                                                        onChange={(e) => setMeta((m) => ({
                                                            ...m,
                                                            smart_links: m.smart_links.map((x, i) => (i === idx ? { ...x, url: e.target.value } : x)),
                                                        }))}
                                                        placeholder="https://..."
                                                    />
                                                </div>
                                                <div className="flex items-end">
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="sm"
                                                        className="text-destructive"
                                                        onClick={() => setMeta((m) => ({
                                                            ...m,
                                                            smart_links: m.smart_links.filter((_, i) => i !== idx),
                                                        }))}
                                                    >
                                                        <Trash2 className="size-3.5" />
                                                    </Button>
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                )}

                                <div className="flex justify-end border-t border-hairline pt-4">
                                    <Button type="button" variant="outline" busy={savingMeta} onClick={() => patchAgent({}, __('Smart links saved.'))}>
                                        <Save className="size-4" aria-hidden />{__('Save smart links')}
                                    </Button>
                                </div>
                            </Card>

                            {/* Visual Scenes & Product Demo Videos */}
                            <div className="grid gap-4" data-testid="webinar-deck-editor">
                                <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-hairline bg-fill-1/60 px-4 py-3">
                                    <div className="grid gap-0.5">
                                        <h2 className="text-sm font-semibold text-label-1">{__('On-screen visual scenes & product videos')}</h2>
                                        <p className="text-xs text-label-2">
                                            {slides.length === 1 ? __('1 scene') : __(':n scenes', { n: slides.length })}
                                            {slides.length > 0 ? ` · ~${totalDurationMin} min` : ''}
                                        </p>
                                    </div>
                                    <div className="flex flex-wrap items-center gap-1.5">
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

                                {slides.length > 0 && (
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
                                    className="sticky bottom-3 z-20 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-stroke bg-surface/95 px-4 py-3 shadow-float backdrop-blur-sm"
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
                                            <Button type="button" variant="ghost" size="sm" disabled={savingSlides} onClick={() => setSlides(savedSlides)}>
                                                {__('Discard')}
                                            </Button>
                                        )}
                                        <Button type="button" busy={savingSlides} onClick={saveDeck}>
                                            <Save className="size-4" aria-hidden />{__('Save scenes')}
                                        </Button>
                                    </div>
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
                            setMeta={setMeta}
                            saving={savingMeta}
                            onSave={() => patchAgent({}, __('Knowledge scope saved.'))}
                        />
                    )}

                    {/* STEP 3: QUALIFICATION & SCORING */}
                    {tab === 'qualification' && (
                        <div className="grid gap-5" data-testid="demo-step-qualification">
                            <Card className="grid gap-4 p-5 sm:p-6">
                                <div className="flex flex-wrap items-start justify-between gap-2">
                                    <div>
                                        <h2 className="flex items-center gap-2 text-base font-semibold">
                                            <ListChecks className="size-4 text-primary" />{__('Qualification questions')}
                                        </h2>
                                        <p className="mt-0.5 text-xs text-muted-foreground">
                                            {__('Your agent weaves these questions naturally into the live demo and captures answers automatically for scoring and CRM sync.')}
                                        </p>
                                    </div>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() => setMeta((m) => ({
                                            ...m,
                                            qualification_questions: [
                                                ...(m.qualification_questions || []),
                                                { id: `q_${(m.qualification_questions || []).length + 1}`, key: `question_${(m.qualification_questions || []).length + 1}`, label: '', required: true },
                                            ],
                                        }))}
                                    >
                                        <Plus className="size-3.5" />{__('Add question')}
                                    </Button>
                                </div>

                                <div className="grid gap-3">
                                    {(meta.qualification_questions || []).map((q, idx) => (
                                        <div key={q.id || idx} className="grid gap-2.5 rounded-lg border border-hairline p-3.5 sm:grid-cols-[1fr_160px_auto]">
                                            <div className="grid gap-2">
                                                <Label>{__('Question asked by the agent')}</Label>
                                                <Input
                                                    value={q.label || ''}
                                                    onChange={(e) => setMeta((m) => ({
                                                        ...m,
                                                        qualification_questions: m.qualification_questions.map((x, i) => (i === idx ? { ...x, label: e.target.value } : x)),
                                                    }))}
                                                    placeholder={__('e.g. What is the size of your team?')}
                                                />
                                            </div>
                                            <div className="grid gap-2">
                                                <Label>{__('CRM key')}</Label>
                                                <Input
                                                    value={q.key || ''}
                                                    onChange={(e) => setMeta((m) => ({
                                                        ...m,
                                                        qualification_questions: m.qualification_questions.map((x, i) => (i === idx ? { ...x, key: e.target.value } : x)),
                                                    }))}
                                                    className="font-mono text-xs"
                                                    placeholder="team_size"
                                                />
                                            </div>
                                            <div className="flex items-end gap-2">
                                                <Button
                                                    type="button"
                                                    variant={q.required ? 'secondary' : 'ghost'}
                                                    size="sm"
                                                    onClick={() => setMeta((m) => ({
                                                        ...m,
                                                        qualification_questions: m.qualification_questions.map((x, i) => (i === idx ? { ...x, required: !x.required } : x)),
                                                    }))}
                                                >
                                                    {q.required ? __('Priority') : __('Optional')}
                                                </Button>
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="sm"
                                                    className="text-destructive"
                                                    onClick={() => setMeta((m) => ({
                                                        ...m,
                                                        qualification_questions: m.qualification_questions.filter((_, i) => i !== idx),
                                                    }))}
                                                >
                                                    <Trash2 className="size-3.5" />
                                                </Button>
                                            </div>
                                        </div>
                                    ))}
                                </div>

                                <div className="flex flex-wrap items-center gap-1.5 pt-1">
                                    <span className="text-xs text-label-3">{__('Quick presets:')}</span>
                                    {QUALIFICATION_PRESETS().map((preset) => (
                                        <button
                                            key={preset.key}
                                            type="button"
                                            onClick={() => setMeta((m) => ({
                                                ...m,
                                                qualification_questions: [...(m.qualification_questions || []), { id: preset.key, key: preset.key, label: preset.label, required: false }],
                                            }))}
                                            className="rounded-full border border-hairline px-2.5 py-1 text-xs text-label-2 transition-colors hover:bg-fill-1 hover:text-label-1"
                                        >
                                            + {preset.label}
                                        </button>
                                    ))}
                                </div>
                            </Card>

                            <Card className="grid gap-4 p-5 sm:p-6">
                                <div>
                                    <h2 className="flex items-center gap-2 text-base font-semibold">
                                        <Target className="size-4 text-primary" />{__('Automatic lead scoring (/100)')}
                                    </h2>
                                    <p className="mt-0.5 text-xs text-muted-foreground">
                                        {__('After every call, the AI evaluates the conversation across 4 criteria and flags hot leads above your threshold.')}
                                    </p>
                                </div>

                                <div className="grid gap-3 rounded-xl border border-hairline bg-fill-1/40 p-4">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <Label htmlFor="da-threshold">{__('Hot lead threshold')}</Label>
                                        <span className="text-lg font-semibold tabular-nums text-primary">{meta.hot_score_threshold} / 100</span>
                                    </div>
                                    <input
                                        id="da-threshold"
                                        type="range"
                                        min={20}
                                        max={95}
                                        step={5}
                                        value={meta.hot_score_threshold}
                                        onChange={(e) => setMeta((m) => ({ ...m, hot_score_threshold: Number(e.target.value) }))}
                                        className="w-full accent-primary"
                                    />
                                    <div className="flex flex-wrap items-center gap-2 text-xs">
                                        <Badge variant="success">{__('Hot')}: ≥ {meta.hot_score_threshold}</Badge>
                                        <Badge variant="warning">{__('Warm lead')}: 50–{Math.max(50, meta.hot_score_threshold - 1)}</Badge>
                                        <Badge variant="default">{__('Cold')}: &lt; 50</Badge>
                                    </div>
                                </div>

                                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                    {[
                                        [__('Product fit'), __('25 pts'), __('Match between prospect use case and your product')],
                                        [__('Budget'), __('25 pts'), __('Available budget or current paid tool to replace')],
                                        [__('Urgency'), __('25 pts'), __('Project timeline and priority level')],
                                        [__('Buying intent'), __('25 pts'), __('Questions asked, engagement and requested next steps')],
                                    ].map(([title, pts, desc]) => (
                                        <div key={title} className="rounded-lg border border-hairline p-3">
                                            <div className="flex items-center justify-between gap-2">
                                                <p className="text-xs font-semibold text-label-1">{title}</p>
                                                <span className="text-[11px] font-medium text-primary">{pts}</span>
                                            </div>
                                            <p className="mt-1 text-xs text-label-3">{desc}</p>
                                        </div>
                                    ))}
                                </div>

                                <div className="flex justify-end border-t border-hairline pt-4">
                                    <Button type="button" busy={savingMeta} onClick={() => patchAgent({}, __('Qualification & scoring saved.'))}>
                                        <Save className="size-4" aria-hidden />{__('Save qualification & scoring')}
                                    </Button>
                                </div>
                            </Card>
                        </div>
                    )}

                    {/* STEP 4: WEBSITE EMBED SCRIPT & CRM */}
                    {tab === 'embed' && (
                        <div className="grid gap-5" data-testid="demo-step-embed">
                            <Card className="grid gap-5 p-5 sm:p-6">
                                <div>
                                    <h2 className="flex items-center gap-2 text-base font-semibold">
                                        <Code2 className="size-4 text-primary" />{__('Connect to your website')}
                                    </h2>
                                    <p className="mt-1 text-sm text-muted-foreground">
                                        {__('Paste this one-line script before </body> on your website. Every click on your "Request a demo" button opens a live video call right in the visitor’s browser.')}
                                    </p>
                                </div>

                                <div className="grid gap-3 sm:grid-cols-3">
                                    <div className="grid gap-2">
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
                                    <div className="grid gap-2">
                                        <Label>{__('Floating launcher')}</Label>
                                        <Select
                                            value={meta.embed_config?.floating === false ? 'off' : 'on'}
                                            onValueChange={(v) => setMeta((m) => ({
                                                ...m,
                                                embed_config: { ...m.embed_config, floating: v === 'on' },
                                            }))}
                                            options={[
                                                { value: 'on', label: __('Show floating button') },
                                                { value: 'off', label: __('Use my existing buttons only') },
                                            ]}
                                        />
                                    </div>
                                    <div className="grid gap-2">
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
                                </div>

                                <div className="grid gap-2">
                                    <div className="flex items-center justify-between gap-2">
                                        <Label>{__('1. Install the script on your site')}</Label>
                                        <Button type="button" variant="outline" size="sm" onClick={() => copyText(embedScriptTag, __('Embed script copied.'))}>
                                            <Copy className="size-3.5" />{__('Copy script')}
                                        </Button>
                                    </div>
                                    <pre className="overflow-x-auto rounded-lg border border-hairline bg-fill-1 p-3.5 font-mono text-xs text-label-1">
                                        <code>{embedScriptTag}</code>
                                    </pre>
                                </div>

                                <div className="grid gap-2">
                                    <div className="flex items-center justify-between gap-2">
                                        <Label>{__('2. Optional: bind your existing "Request a demo" button')}</Label>
                                        <Button type="button" variant="outline" size="sm" onClick={() => copyText(triggerButtonSnippet, __('Button attribute copied.'))}>
                                            <Copy className="size-3.5" />{__('Copy snippet')}
                                        </Button>
                                    </div>
                                    <pre className="overflow-x-auto rounded-lg border border-hairline bg-fill-1 p-3.5 font-mono text-xs text-label-1">
                                        <code>{triggerButtonSnippet}</code>
                                    </pre>
                                </div>

                                <div className="grid gap-2 border-t border-hairline pt-4">
                                    <Label>{__('Direct shareable demo page')}</Label>
                                    <div className="flex flex-wrap items-center gap-2">
                                        <Input value={webinar.public_url} readOnly className="flex-1 font-mono text-xs" />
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

                                {/* Optional fixed-date scheduling */}
                                <details className="rounded-lg border border-hairline p-3.5">
                                    <summary className="text-xs font-medium text-label-2">{__('Advanced scheduling & seat limit (optional webinar mode)')}</summary>
                                    <div className="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                                        <div className="grid gap-2">
                                            <Label>{__('Availability mode')}</Label>
                                            <Select value={meta.schedule_mode} onValueChange={(schedule_mode) => setMeta((m) => ({ ...m, schedule_mode }))} options={SCHEDULE_OPTIONS()} />
                                        </div>
                                        <div className="grid gap-2">
                                            <Label htmlFor="da-start">{__('Start date & time')}</Label>
                                            <DateTimePicker id="da-start" value={meta.starts_at} onChange={(starts_at) => setMeta((m) => ({ ...m, starts_at }))} />
                                        </div>
                                        <div className="grid gap-2">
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
                                        <div className="grid gap-2">
                                            <Label htmlFor="da-tz">{__('Time zone')}</Label>
                                            <Select id="da-tz" value={meta.timezone} onValueChange={(timezone) => setMeta((m) => ({ ...m, timezone }))} options={timezoneOptions({ current: meta.timezone })} />
                                        </div>
                                    </div>
                                </details>

                                <div className="flex justify-end border-t border-hairline pt-4">
                                    <Button type="button" busy={savingMeta} onClick={() => patchAgent({}, __('Embed settings saved.'))}>
                                        <Save className="size-4" aria-hidden />{__('Save embed settings')}
                                    </Button>
                                </div>
                            </Card>

                            <WebinarMcpPolicyPanel
                                workspace={workspace}
                                webinar={webinar}
                                mcpPolicy={mcpPolicy}
                                setMcpPolicy={setMcpPolicy}
                                savingMcp={savingMcp}
                                setSavingMcp={setSavingMcp}
                                reload={reload}
                            />
                        </div>
                    )}

                    {/* LEADS & INSIGHTS */}
                    {tab === 'insights' && (
                        <DemoInsightsPanel workspace={workspace} webinar={webinar} onUpdated={reload} />
                    )}
                </>
            )}
        </>
    );
}
