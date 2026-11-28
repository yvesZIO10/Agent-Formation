import { useEffect, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import {
    ArrowDown, ArrowLeft, ArrowUp, BookOpenText, Check, ChevronDown, ChevronRight, Code2, Copy, Download, ExternalLink, FileText, FileVideo, Film, Flame, Globe, Link2, ListChecks, MessageSquarePlus, Pause, Pencil, Play, Plus, Radio, RefreshCw, Save, Search, Sparkles, Target, Trash2, TrendingUp, Users,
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
import { duration } from './library';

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

const folded = (text) => String(text ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

function formatSec(sec) {
    const s = Math.max(0, Math.round(Number(sec) || 0));
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}

function emptySlide(kind = 'slide') {
    if (kind === 'poll') {
        return {
            kind,
            title: '',
            duration_sec: 90,
            speaker_notes: '',
            media_asset_id: null,
            content: { question: '', options: [] },
        };
    }
    if (kind === 'cta') {
        return {
            kind,
            title: '',
            duration_sec: 120,
            speaker_notes: '',
            media_asset_id: null,
            content: { heading: '', body: '', button_label: '', button_url: '' },
        };
    }
    return {
        kind,
        title: '',
        duration_sec: kind === 'tutorial_video' ? 120 : 90,
        speaker_notes: '',
        media_asset_id: null,
        content: { heading: '', bullets: [], highlight: '' },
    };
}

function sampleDeck(demoTitle) {
    return [
        {
            kind: 'slide',
            title: __('Product overview'),
            duration_sec: 90,
            speaker_notes: __('Greet the prospect warmly, check their context and present the core value proposition.'),
            media_asset_id: null,
            content: {
                heading: demoTitle || __('Product overview'),
                bullets: [
                    __('Live interactive product walkthrough'),
                    __('Instant answers from our product knowledge base'),
                    __('Tailored to your use case and team size'),
                ],
            },
        },
        {
            kind: 'poll',
            title: __('Quick context check'),
            duration_sec: 60,
            speaker_notes: __('Invite the prospect to pick what matters most so you can adapt the rest of the demo.'),
            media_asset_id: null,
            content: {
                question: __('What is your top priority today?'),
                options: [
                    __('Save time on daily operations'),
                    __('Centralize team workflows'),
                    __('Compare pricing & integrations'),
                ],
            },
        },
        {
            kind: 'cta',
            title: __('Next step'),
            duration_sec: 90,
            speaker_notes: __('Summarize what resonated and suggest the clearest next step.'),
            media_asset_id: null,
            content: {
                heading: __('Ready to try it with your team?'),
                body: '',
                button_label: __('Book a call with the founder'),
                button_url: '',
            },
        },
    ];
}

/** Visual searchable picker for ready videos in the workspace library (reuses Course TutorialPicker ergonomics). */
function LibraryVideoPicker({ tutorials, selectedId, onSelect }) {
    const [query, setQuery] = useState('');

    if (tutorials.length === 0) {
        return (
            <div className="rounded-lg border border-dashed border-stroke bg-fill-1/40 p-4 text-sm text-muted-foreground" data-testid="demo-video-picker-empty">
                <p className="font-medium text-label-1">{__('No ready video in your library yet.')}</p>
                <p className="mt-1 text-xs">
                    {__('Ask the assistant to film a tutorial or generate a video capsule, then attach it here.')}{' '}
                    <Link to="/app/chat" className="font-medium text-primary hover:underline">{__('Create a video with the assistant')}</Link>
                </p>
            </div>
        );
    }

    const words = folded(query).split(/\s+/).filter(Boolean);
    const found = tutorials.filter((one) => {
        const hay = folded(`${one.title} ${one.software?.name ?? ''} ${one.description ?? ''}`);
        return words.every((w) => hay.includes(w));
    });

    return (
        <div className="grid gap-2" data-testid="demo-video-picker">
            <div className="relative">
                <Search className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-label-3" aria-hidden />
                <input
                    type="search"
                    value={query}
                    onChange={(e) => setQuery(e.target.value)}
                    placeholder={__('Search a library video by title or software')}
                    aria-label={__('Search a library video')}
                    className="h-9 w-full rounded-md border border-separator bg-surface pl-9 pr-3 text-sm focus:outline-none focus-visible:border-label-3"
                />
            </div>
            <p className="text-xs text-label-2" aria-live="polite">
                {found.length === tutorials.length
                    ? (tutorials.length === 1 ? __('1 video available') : __(':count videos available', { count: tutorials.length }))
                    : __(':found of :count videos', { found: found.length, count: tutorials.length })}
            </p>
            {found.length === 0 ? (
                <p className="py-5 text-center text-sm text-muted-foreground">{__('No video matches this search.')}</p>
            ) : (
                <ul className="subtle-scroll grid max-h-60 gap-1 overflow-y-auto rounded-lg border border-hairline p-1" role="listbox" aria-label={__('Library videos')}>
                    {found.slice(0, 100).map((one) => {
                        const selected = one.video_id === selectedId;
                        return (
                            <li key={one.video_id}>
                                <button
                                    type="button"
                                    role="option"
                                    aria-selected={selected}
                                    onClick={() => onSelect(one)}
                                    className={cn(
                                        'flex w-full items-center gap-3 rounded-md p-1.5 text-left text-sm transition-colors duration-150',
                                        selected ? 'bg-primary/12 ring-1 ring-primary/40' : 'hover:bg-fill-1',
                                    )}
                                >
                                    <span className="relative aspect-video w-24 shrink-0 overflow-hidden rounded bg-fill-2">
                                        {one.poster_url
                                            ? <img src={one.poster_url} alt="" loading="lazy" className="size-full object-cover" />
                                            : <FileVideo className="absolute inset-0 m-auto size-5 text-label-3" aria-hidden />}
                                    </span>
                                    <span className="min-w-0 flex-1">
                                        <span className="line-clamp-2 font-medium text-label-1">{one.title}</span>
                                        <span className="text-xs text-label-2">
                                            {duration(one.duration_ms)}{one.software ? ` · ${one.software.name}` : ''}
                                        </span>
                                    </span>
                                    {selected && <Check className="mr-1 size-4 shrink-0 text-primary" aria-hidden />}
                                </button>
                            </li>
                        );
                    })}
                </ul>
            )}
        </div>
    );
}

/** Focused modal to add or edit one on-screen step (matching Course LessonDialog ergonomics). */
function SceneDialog({ slide, isNew, tutorials, busy, onSave, onClose }) {
    const [draft, setDraft] = useState(() => ({
        ...emptySlide(slide?.kind || 'slide'),
        ...slide,
        content: { ...(emptySlide(slide?.kind || 'slide').content), ...(slide?.content || {}) },
    }));

    const set = (patch) => setDraft((d) => ({ ...d, ...patch }));
    const setContent = (patch) => setDraft((d) => ({ ...d, content: { ...(d.content || {}), ...patch } }));

    const handleKindChange = (nextKind) => {
        const fresh = emptySlide(nextKind);
        setDraft((d) => ({
            ...fresh,
            id: d.id,
            title: d.title,
            speaker_notes: d.speaker_notes,
        }));
    };

    const handlePickVideo = (video) => {
        setDraft((d) => {
            const autoTitle = !d.title.trim() || tutorials.some((t) => t.title === d.title);
            const autoDur = video.duration_ms ? Math.max(15, Math.min(3600, Math.round(video.duration_ms / 1000))) : d.duration_sec;
            return {
                ...d,
                media_asset_id: video.video_id,
                title: autoTitle ? video.title.slice(0, 160) : d.title,
                duration_sec: autoDur,
            };
        });
    };

    const canSubmit = (() => {
        if (draft.kind === 'tutorial_video') {
            return Boolean(draft.media_asset_id) && Boolean(draft.title.trim());
        }
        if (draft.kind === 'poll') {
            return Boolean((draft.content?.question || '').trim());
        }
        if (draft.kind === 'cta') {
            return Boolean((draft.content?.heading || draft.title || '').trim());
        }
        return Boolean((draft.title || draft.content?.heading || '').trim());
    })();

    const submit = async (e) => {
        e.preventDefault();
        if (!canSubmit) {
            return;
        }
        const cleaned = {
            ...draft,
            duration_sec: Math.max(15, Math.min(3600, Number(draft.duration_sec) || 90)),
        };
        if (cleaned.kind === 'slide') {
            const headline = (cleaned.title || cleaned.content?.heading || '').trim();
            cleaned.title = headline;
            cleaned.content = {
                ...cleaned.content,
                heading: headline,
                bullets: (cleaned.content?.bullets || []).map((b) => String(b).trim()).filter(Boolean),
            };
        } else if (cleaned.kind === 'poll') {
            const question = (cleaned.content?.question || '').trim();
            cleaned.title = (cleaned.title || question).trim().slice(0, 160);
            cleaned.content = {
                ...cleaned.content,
                question,
                options: (cleaned.content?.options || []).map((o) => String(o).trim()).filter(Boolean).slice(0, 6),
            };
        } else if (cleaned.kind === 'cta') {
            const heading = (cleaned.content?.heading || cleaned.title || '').trim();
            cleaned.title = (cleaned.title || heading).trim().slice(0, 160);
            cleaned.content = {
                ...cleaned.content,
                heading,
                button_label: (cleaned.content?.button_label || '').trim(),
                button_url: (cleaned.content?.button_url || '').trim(),
            };
        } else if (cleaned.kind === 'tutorial_video') {
            cleaned.title = cleaned.title.trim().slice(0, 160);
        }
        await onSave(cleaned);
    };

    const kindLabel = SLIDE_KIND_OPTIONS().find((o) => o.value === draft.kind)?.label ?? __('Step');

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent
                flush
                title={isNew ? __('Add: :kind', { kind: kindLabel }) : __('Edit step')}
                className="flex max-w-2xl flex-col"
                headerClassName="shrink-0 border-b border-hairline px-6 py-4 pr-12"
                closeClassName="right-4 top-4"
            >
                <form className="flex min-h-0 flex-1 flex-col" onSubmit={submit} data-testid="demo-scene-dialog">
                    <div className="subtle-scroll grid min-h-0 flex-1 gap-4 overflow-y-auto px-6 py-4">
                        <div className="grid gap-3 sm:grid-cols-[1fr_160px]">
                            <div className="grid gap-2">
                                <Label>{__('Step type')}</Label>
                                <Select value={draft.kind} onValueChange={handleKindChange} options={SLIDE_KIND_OPTIONS()} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="scene-duration">{__('Duration (sec)')}</Label>
                                <NumberInput
                                    id="scene-duration"
                                    min={15}
                                    max={3600}
                                    step={15}
                                    value={String(draft.duration_sec ?? 90)}
                                    onChange={(e) => set({ duration_sec: e.target.value === '' ? 90 : Number(e.target.value) })}
                                />
                            </div>
                        </div>

                        {draft.kind === 'tutorial_video' && (
                            <>
                                <div className="grid gap-2">
                                    <Label>{__('Choose a video from your library')}</Label>
                                    <LibraryVideoPicker
                                        tutorials={tutorials}
                                        selectedId={draft.media_asset_id}
                                        onSelect={handlePickVideo}
                                    />
                                    {!draft.media_asset_id && tutorials.length > 0 && (
                                        <p className="text-xs text-label-3">{__('Select one video above to play on stage during this step.')}</p>
                                    )}
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="scene-title">{__('Step title')}</Label>
                                    <Input
                                        id="scene-title"
                                        value={draft.title}
                                        onChange={(e) => set({ title: e.target.value })}
                                        placeholder={__('e.g. Live walkthrough of team scheduling')}
                                        maxLength={160}
                                        required
                                    />
                                </div>
                            </>
                        )}

                        {draft.kind === 'slide' && (
                            <>
                                <div className="grid gap-2">
                                    <Label htmlFor="scene-headline">{__('Slide title')}</Label>
                                    <Input
                                        id="scene-headline"
                                        value={draft.title || draft.content?.heading || ''}
                                        onChange={(e) => setDraft((d) => ({ ...d, title: e.target.value, content: { ...(d.content || {}), heading: e.target.value } }))}
                                        placeholder={__('Main title shown on screen')}
                                        maxLength={160}
                                        required
                                        autoFocus
                                    />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="scene-bullets">{__('Key bullet points')}</Label>
                                    <Textarea
                                        id="scene-bullets"
                                        rows={4}
                                        value={(draft.content?.bullets || []).join('\n')}
                                        onChange={(e) => setContent({ bullets: e.target.value.split('\n') })}
                                        placeholder={__('One key bullet point per line')}
                                    />
                                </div>
                            </>
                        )}

                        {draft.kind === 'poll' && (
                            <>
                                <div className="grid gap-2">
                                    <Label htmlFor="scene-poll-q">{__('Poll question')}</Label>
                                    <Input
                                        id="scene-poll-q"
                                        value={draft.content?.question || ''}
                                        onChange={(e) => setDraft((d) => ({ ...d, title: e.target.value, content: { ...(d.content || {}), question: e.target.value } }))}
                                        placeholder={__('Live poll question')}
                                        maxLength={200}
                                        required
                                        autoFocus
                                    />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="scene-poll-opts">{__('Poll choices')}</Label>
                                    <Textarea
                                        id="scene-poll-opts"
                                        rows={4}
                                        value={(draft.content?.options || []).join('\n')}
                                        onChange={(e) => setContent({ options: e.target.value.split('\n') })}
                                        placeholder={__('One poll option per line (up to 6)')}
                                    />
                                </div>
                            </>
                        )}

                        {draft.kind === 'cta' && (
                            <>
                                <div className="grid gap-2">
                                    <Label htmlFor="scene-cta-head">{__('Offer headline')}</Label>
                                    <Input
                                        id="scene-cta-head"
                                        value={draft.content?.heading || draft.title || ''}
                                        onChange={(e) => setDraft((d) => ({ ...d, title: e.target.value, content: { ...(d.content || {}), heading: e.target.value } }))}
                                        placeholder={__('e.g. Start your free 14-day trial')}
                                        maxLength={160}
                                        required
                                        autoFocus
                                    />
                                </div>
                                <div className="grid gap-3 sm:grid-cols-2">
                                    <div className="grid gap-2">
                                        <Label htmlFor="scene-cta-btn">{__('Button label')}</Label>
                                        <Input
                                            id="scene-cta-btn"
                                            value={draft.content?.button_label || ''}
                                            onChange={(e) => setContent({ button_label: e.target.value })}
                                            placeholder={__('Button label (e.g. Book a demo)')}
                                        />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="scene-cta-url">{__('Destination link')}</Label>
                                        <Input
                                            id="scene-cta-url"
                                            value={draft.content?.button_url || ''}
                                            onChange={(e) => setContent({ button_url: e.target.value })}
                                            placeholder="https://..."
                                        />
                                    </div>
                                </div>
                            </>
                        )}

                        <div className="grid gap-2">
                            <Label htmlFor="scene-notes">
                                {__('AI presenter notes')} <span className="font-normal text-label-3">({__('optional')})</span>
                            </Label>
                            <Textarea
                                id="scene-notes"
                                rows={2}
                                value={draft.speaker_notes || ''}
                                onChange={(e) => set({ speaker_notes: e.target.value })}
                                placeholder={__('Key talking points, examples, or what the AI should highlight on this scene')}
                            />
                        </div>
                    </div>

                    <div className="flex shrink-0 items-center justify-end gap-2 border-t border-hairline bg-surface px-6 py-3">
                        <Button type="button" variant="ghost" onClick={onClose}>{__('Cancel')}</Button>
                        <Button type="submit" busy={busy} disabled={!canSubmit}>
                            {isNew ? __('Add step') : __('Save')}
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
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
                subtitle: '',
                schedule_mode: 'evergreen',
                duration_min: Number(durationMin) || 15,
                voice,
                agent_name: cleanAgent,
                language,
                product_url: productUrl.trim() || null,
                demo_plan: '',
                slides: [],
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
    // `/api/workspaces/{id}/library` returns ready library items directly with `video_id`, `poster_url` and `duration_ms`.
    const tutorials = (libraryRes?.data ?? []).filter((t) => Boolean(t.video_id) && !t.archived);
    const tutorialByVideoId = new Map(tutorials.map((t) => [t.video_id, t]));

    const [slides, setSlides] = useState([]);
    const [savingSlides, setSavingSlides] = useState(false);
    const [editingScene, setEditingScene] = useState(null);
    const [showDirectives, setShowDirectives] = useState(false);

    const [meta, setMeta] = useState(null);
    const [savedMeta, setSavedMeta] = useState(null);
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
        setMcpPolicy(webinar.mcp_policy ?? { funnel_actions: [], live_tools: [] });
        const nextMeta = {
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
        };
        setMeta(nextMeta);
        setSavedMeta(nextMeta);
        setShowDirectives((prev) => prev || Boolean(nextMeta.demo_plan.trim() || nextMeta.presenter_instructions.trim()));
    }, [webinar?.updated_at, webinar?.id]);

    if (!canSeeTeams(role)) {
        return <><PageHeader title={__('Demo agent studio')} /><Forbidden /></>;
    }

    const persistSlides = async (nextSlides, successMsg = __('On-screen steps saved.')) => {
        setSavingSlides(true);
        try {
            const res = await api('PUT', `/api/workspaces/${workspace.id}/webinars/${id}/slides`, { slides: nextSlides });
            const persisted = res?.data?.slides ?? nextSlides;
            setSlides(persisted);
            await reload();
            toast.success(successMsg);
            return true;
        } catch (err) {
            toast.error(humanError(err));
            return false;
        } finally {
            setSavingSlides(false);
        }
    };

    const moveSlide = async (index, delta) => {
        const target = index + delta;
        if (target < 0 || target >= slides.length) {
            return;
        }
        const next = [...slides];
        [next[index], next[target]] = [next[target], next[index]];
        setSlides(next);
        await persistSlides(next, __('Order updated.'));
    };

    const deleteSlide = async (index) => {
        const next = slides.filter((_, i) => i !== index);
        await persistSlides(next, __('Step deleted.'));
    };

    const saveSceneFromDialog = async (cleaned) => {
        if (!editingScene) return;
        const next = editingScene.index === null
            ? [...slides, cleaned]
            : slides.map((s, i) => (i === editingScene.index ? cleaned : s));
        const ok = await persistSlides(next, editingScene.index === null ? __('Step added.') : __('Step updated.'));
        if (ok) {
            setEditingScene(null);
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
    const totalDurationMin = Math.max(1, Math.round(slides.reduce((sum, s) => sum + (Number(s.duration_sec) || 0), 0) / 60));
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
        || JSON.stringify(meta.smart_links) !== JSON.stringify(savedMeta.smart_links)
    ));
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

                    {/* STEP 1: AGENT IDENTITY, ON-SCREEN WALKTHROUGH & SHARED LINKS */}
                    {tab === 'agent' && (
                        <div className="grid gap-5" data-testid="demo-step-agent">
                            {/* 1. Identity & Voice */}
                            <Card className="grid gap-4 p-5 sm:p-6">
                                <div>
                                    <h2 className="text-base font-semibold">{__('Agent identity & voice')}</h2>
                                    <p className="mt-0.5 text-xs text-muted-foreground">
                                        {__('How your AI presenter introduces itself on the lobby and during the live call.')}
                                    </p>
                                </div>

                                <div className="grid gap-3 sm:grid-cols-2">
                                    <div className="grid gap-2">
                                        <Label htmlFor="da-title">{__('Demo title')}</Label>
                                        <Input id="da-title" value={meta.title} onChange={(e) => setMeta((m) => ({ ...m, title: e.target.value }))} required maxLength={160} />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="da-sub">
                                            {__('Subtitle on the lobby')} <span className="font-normal text-label-3">({__('optional')})</span>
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
                                    <Label htmlFor="da-product-url">
                                        {__('Product URL')} <span className="font-normal text-label-3">({__('optional')})</span>
                                    </Label>
                                    <Input
                                        id="da-product-url"
                                        value={meta.product_url}
                                        onChange={(e) => setMeta((m) => ({ ...m, product_url: e.target.value }))}
                                        placeholder="https://app.monproduit.com"
                                        maxLength={500}
                                    />
                                    <p className="text-xs text-label-3">{__('Displayed in the live room header as product context.')}</p>
                                </div>

                                {/* Collapsible AI spoken directives (keeps default view clean & prevents confusion with on-screen steps) */}
                                <div className="border-t border-hairline pt-3">
                                    <button
                                        type="button"
                                        onClick={() => setShowDirectives((v) => !v)}
                                        aria-expanded={showDirectives}
                                        className="flex w-full items-center justify-between gap-2 rounded-md py-1 text-left text-sm font-medium text-label-1 hover:text-primary"
                                        data-testid="toggle-ai-directives"
                                    >
                                        <span className="flex items-center gap-2">
                                            {showDirectives ? <ChevronDown className="size-4 text-label-3" /> : <ChevronRight className="size-4 text-label-3" />}
                                            {__('AI spoken guidelines')}
                                            <span className="text-xs font-normal text-label-3">({__('optional')})</span>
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
                                                <p className="text-xs text-label-3">{__('High-level order the agent follows orally during the call, even without on-screen slides.')}</p>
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

                            {/* 2. On-Screen Walkthrough (Compact ordered list + modal editor, identical to Courses Programme) */}
                            <Card className="overflow-hidden" data-testid="webinar-deck-editor">
                                <header className="flex flex-wrap items-center justify-between gap-3 border-b border-hairline px-5 py-4">
                                    <div className="grid gap-0.5">
                                        <h2 className="text-base font-semibold text-label-1">{__('On-screen walkthrough')}</h2>
                                        <p className="text-xs text-muted-foreground">
                                            {__('What the prospect sees on stage while the agent speaks: slides, videos from your library, polls or a call to action.')}
                                        </p>
                                    </div>
                                    {slides.length > 0 && (
                                        <span className="text-xs tabular-nums text-label-2">
                                            {slides.length === 1 ? __('1 step') : __(':n steps', { n: slides.length })} · ~{totalDurationMin} min
                                        </span>
                                    )}
                                </header>

                                {slides.length === 0 ? (
                                    <div className="grid justify-items-center gap-3 px-6 py-8 text-center" data-testid="demo-deck-empty">
                                        <p className="text-sm font-medium text-label-1">{__('No on-screen step yet')}</p>
                                        <p className="max-w-md text-xs text-muted-foreground">
                                            {__('Add a slide, a ready video from your library, a poll or a CTA below — or start from a 3-step example.')}
                                        </p>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            busy={savingSlides}
                                            onClick={() => persistSlides(sampleDeck(meta.title), __('3-step example added.'))}
                                        >
                                            <Sparkles className="size-3.5" />{__('Insert 3-step example')}
                                        </Button>
                                    </div>
                                ) : (
                                    <ul className="divide-y divide-hairline">
                                        {slides.map((slide, idx) => {
                                            const linkedVideo = slide.kind === 'tutorial_video' && slide.media_asset_id
                                                ? tutorialByVideoId.get(slide.media_asset_id)
                                                : null;
                                            const kindMeta = {
                                                slide: { icon: FileText, label: __('Editorial slide') },
                                                tutorial_video: { icon: Film, label: __('Library video') },
                                                poll: { icon: MessageSquarePlus, label: __('Interactive poll') },
                                                cta: { icon: Sparkles, label: __('Call to action (CTA)') },
                                            }[slide.kind] ?? { icon: FileText, label: slide.kind };
                                            const KindIcon = kindMeta.icon;
                                            const detail = (() => {
                                                if (slide.kind === 'tutorial_video') {
                                                    if (linkedVideo) {
                                                        return `${linkedVideo.title}${linkedVideo.duration_ms ? ` · ${duration(linkedVideo.duration_ms)}` : ''}`;
                                                    }
                                                    return slide.media_asset_id ? __('Linked library video') : null;
                                                }
                                                if (slide.kind === 'slide') {
                                                    const n = (slide.content?.bullets || []).filter((b) => String(b).trim()).length;
                                                    return n > 0 ? (n === 1 ? __('1 bullet point') : __(':n bullet points', { n })) : null;
                                                }
                                                if (slide.kind === 'poll') {
                                                    const n = (slide.content?.options || []).filter((o) => String(o).trim()).length;
                                                    return n > 0 ? __(':n choices', { n }) : null;
                                                }
                                                if (slide.kind === 'cta') {
                                                    return slide.content?.button_label || slide.content?.button_url || null;
                                                }
                                                return null;
                                            })();

                                            return (
                                                <li
                                                    key={slide.id || `scene-${idx}`}
                                                    className="flex items-center gap-3 px-4 py-2.5 text-sm transition-colors hover:bg-fill-1/40"
                                                    data-testid="demo-scene-row"
                                                >
                                                    <span className="w-5 shrink-0 text-right text-xs font-medium tabular-nums text-label-3">
                                                        {idx + 1}
                                                    </span>
                                                    {slide.kind === 'tutorial_video' && linkedVideo?.poster_url ? (
                                                        <span className="relative aspect-video w-16 shrink-0 overflow-hidden rounded border border-hairline bg-fill-2">
                                                            <img src={linkedVideo.poster_url} alt="" loading="lazy" className="size-full object-cover" />
                                                        </span>
                                                    ) : (
                                                        <span className="grid size-8 shrink-0 place-items-center rounded-md bg-fill-1 text-label-2" aria-hidden>
                                                            <KindIcon className="size-4" />
                                                        </span>
                                                    )}
                                                    <div className="min-w-0 flex-1">
                                                        <p className="truncate font-medium text-label-1">{slide.title || kindMeta.label}</p>
                                                        <p className="truncate text-xs text-label-3">
                                                            {kindMeta.label}{detail ? ` · ${detail}` : ''}
                                                        </p>
                                                    </div>
                                                    {slide.kind === 'tutorial_video' && !slide.media_asset_id && (
                                                        <Badge variant="warning" className="shrink-0">{__('No video selected')}</Badge>
                                                    )}
                                                    <span className="hidden shrink-0 text-xs tabular-nums text-label-3 sm:inline">
                                                        {formatSec(slide.duration_sec)}
                                                    </span>
                                                    <div className="flex shrink-0 items-center gap-0.5">
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="icon"
                                                            className="size-8"
                                                            aria-label={__('Move up')}
                                                            disabled={idx === 0 || savingSlides}
                                                            onClick={() => moveSlide(idx, -1)}
                                                        >
                                                            <ArrowUp className="size-3.5" />
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="icon"
                                                            className="size-8"
                                                            aria-label={__('Move down')}
                                                            disabled={idx === slides.length - 1 || savingSlides}
                                                            onClick={() => moveSlide(idx, 1)}
                                                        >
                                                            <ArrowDown className="size-3.5" />
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="icon"
                                                            className="size-8"
                                                            aria-label={__('Edit step')}
                                                            disabled={savingSlides}
                                                            onClick={() => setEditingScene({ index: idx, slide })}
                                                        >
                                                            <Pencil className="size-3.5" />
                                                        </Button>
                                                        <ConfirmDialog
                                                            trigger={(
                                                                <Button
                                                                    type="button"
                                                                    variant="ghost"
                                                                    size="icon"
                                                                    className="size-8 text-destructive"
                                                                    aria-label={__('Delete')}
                                                                    disabled={savingSlides}
                                                                >
                                                                    <Trash2 className="size-3.5" />
                                                                </Button>
                                                            )}
                                                            title={__('Delete this step?')}
                                                            description={slide.title || kindMeta.label}
                                                            confirm={__('Delete')}
                                                            onConfirm={() => deleteSlide(idx)}
                                                        />
                                                    </div>
                                                </li>
                                            );
                                        })}
                                    </ul>
                                )}

                                <footer className="flex flex-wrap items-center gap-2 border-t border-hairline bg-fill-1/30 px-4 py-3">
                                    <span className="mr-1 text-xs font-medium text-label-2">{__('Add:')}</span>
                                    <Button type="button" variant="outline" size="sm" onClick={() => setEditingScene({ index: null, slide: emptySlide('slide') })}>
                                        <FileText className="size-3.5" />{__('Slide')}
                                    </Button>
                                    <Button type="button" variant="outline" size="sm" onClick={() => setEditingScene({ index: null, slide: emptySlide('tutorial_video') })} data-testid="add-library-video-step">
                                        <Film className="size-3.5" />{__('Library video')}
                                        {tutorials.length > 0 && <span className="text-label-3">({tutorials.length})</span>}
                                    </Button>
                                    <Button type="button" variant="outline" size="sm" onClick={() => setEditingScene({ index: null, slide: emptySlide('poll') })}>
                                        <MessageSquarePlus className="size-3.5" />{__('Poll')}
                                    </Button>
                                    <Button type="button" variant="outline" size="sm" onClick={() => setEditingScene({ index: null, slide: emptySlide('cta') })}>
                                        <Sparkles className="size-3.5" />{__('CTA')}
                                    </Button>
                                </footer>
                            </Card>

                            {/* 3. Unified Links & End-of-Demo CTA */}
                            <Card className="grid gap-4 p-5 sm:p-6">
                                <div className="flex flex-wrap items-start justify-between gap-2">
                                    <div>
                                        <h2 className="flex items-center gap-2 text-base font-semibold">
                                            <Link2 className="size-4 text-primary" />{__('Shared links & next step')}
                                        </h2>
                                        <p className="mt-0.5 text-xs text-muted-foreground">
                                            {__('Main button offered at the end of the demo and extra links the agent can push during the conversation (booking, free trial, pricing) with click tracking.')}
                                        </p>
                                    </div>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={() => setMeta((m) => ({
                                            ...m,
                                            smart_links: [...(m.smart_links || []), { id: `link_${Date.now()}`, label: '', url: '', description: '' }],
                                        }))}
                                    >
                                        <Plus className="size-3.5" />{__('Add smart link')}
                                    </Button>
                                </div>

                                <div className="grid gap-3 rounded-lg border border-hairline bg-fill-1/30 p-3.5 sm:grid-cols-2">
                                    <div className="grid gap-2">
                                        <Label htmlFor="da-cta-lbl">{__('Primary next-step CTA label')}</Label>
                                        <Input id="da-cta-lbl" value={meta.cta_label} onChange={(e) => setMeta((m) => ({ ...m, cta_label: e.target.value }))} placeholder={__('Book a call with the founder')} />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="da-cta-url">{__('Primary CTA URL')}</Label>
                                        <Input id="da-cta-url" value={meta.cta_url} onChange={(e) => setMeta((m) => ({ ...m, cta_url: e.target.value }))} placeholder="https://cal.com/..." />
                                    </div>
                                </div>

                                {(meta.smart_links || []).length > 0 && (
                                    <div className="grid gap-2.5">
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
                                                        aria-label={__('Delete')}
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
                            </Card>

                            {/* Single unified save bar: rests quietly at bottom when clean, floats sticky only when dirty */}
                            <div
                                className={cn(
                                    'flex flex-wrap items-center justify-between gap-3 rounded-lg border px-4 py-3 transition-shadow',
                                    agentFieldsDirty
                                        ? 'sticky bottom-3 z-20 border-stroke bg-surface/95 shadow-float backdrop-blur-sm'
                                        : 'border-hairline bg-fill-1/40',
                                )}
                                data-testid="demo-agent-savebar"
                            >
                                <div className="flex items-center gap-2 text-xs text-label-2">
                                    {agentFieldsDirty ? (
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
                                    >
                                        <Save className="size-4" aria-hidden />{__('Save changes')}
                                    </Button>
                                </div>
                            </div>

                            {editingScene && (
                                <SceneDialog
                                    key={editingScene.index === null ? `new-${editingScene.slide.kind}` : `edit-${editingScene.index}`}
                                    slide={editingScene.slide}
                                    isNew={editingScene.index === null}
                                    tutorials={tutorials}
                                    busy={savingSlides}
                                    onSave={saveSceneFromDialog}
                                    onClose={() => setEditingScene(null)}
                                />
                            )}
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
