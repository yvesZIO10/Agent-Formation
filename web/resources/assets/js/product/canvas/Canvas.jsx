import { lazy, Suspense, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { IconBook as BookOpen, IconCheck as Check, IconChevronDown as ChevronDown, IconCopy as Copy, IconDownload as Download, IconFileText as FileText, IconMovie as Film, IconSchool as GraduationCap, IconHistory as History, IconLoader2 as Loader2, IconArrowsMaximize as Maximize2, IconArrowsMinimize as Minimize2, IconDots as MoreHorizontal, IconPencil as Pencil, IconPlayerPlay as Play, IconPresentation as Presentation, IconTrash as Trash2, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { announceCreditsExhausted, api, cn, humanError, isCreditsExhaustedCode, requestHeaders, upload } from '../lib';
import { Button } from '../ui/button';
import { Dialog, DialogContent, ImageView } from '../ui/dialog';
import { IconButton } from '../ui/icon-button';
import { SegmentedControl } from '../components/ui/Controls';
import { Tooltip } from '../ui/tooltip';
import { useUnsavedGuard } from '../ui/unsaved-guard';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '../ui/dropdown-menu';
import { stripSlideDeckBlock, withDeckOf } from '../../editor/slide-deck.js';
import { downloadDocx, downloadSlidesPptx } from './slide-export.js';
import { fromMarkdown, sameGestures, ScenarioError, toMarkdown } from './scenario-doc.js';
import { VideoCanvas, VideoTabs, previewsOf } from './VideoCanvas.jsx';
import { DocumentEditor, DocumentView } from '../document-editor.js';

/** The statuses where the creator may change the scenario: the agent is not on it. */
const CORRECTABLE = ['proposed', 'validated'];
const FINISHED = ['completed', 'rejected', 'failed'];
const PREVIEW_LINE = /^!\[Aperçu[^\]]*\]\([^)]*\)\s*$/gm;
const MIN_WIDTH = 360;
const MIN_CHAT = 360; // As the `max-w` of the panel.
const WIDTH_KEY = 'canvas-width';

// The player and hls.js come with the first video, not with the canvas.
const VideoSteps = lazy(() => import('../media/Player.jsx').then((m) => ({ default: m.VideoSteps })));
// The slides and their drawing come with the first presentation.
const SlidesEditor = lazy(() => import('../slides-editor.js').then((m) => ({ default: m.SlidesEditor })));
const SlidesView = lazy(() => import('../slides-editor.js').then((m) => ({ default: m.SlidesView })));
const Presenter = lazy(() => import('../slides-editor.js').then((m) => ({ default: m.Presenter })));

function sourceLabel(source) {
    return {
        agent: __('by the agent'),
        conversation: __('from the conversation'),
        assistant: __('by the assistant'),
        editor: __('edited by hand'),
    }[source] || source;
}

function rehearsalLabel(rehearsal) {
    return { succeeded: __('rehearsed'), failed: __('rehearsal failed'), pending: __('not rehearsed yet') }[rehearsal] || '';
}

/** The dot of a version: rehearsed, failed, waiting; nothing for a plain document. */
const STATE_DOT = { succeeded: 'bg-[var(--ds-green)]', failed: 'bg-[var(--ds-danger)]', pending: 'bg-[var(--ds-text-muted)]' };

/** Compact inline version badge (« ● v2 ⌄ ») that opens the full version history. */
function VersionPicker({ versions, shown, onShow }) {
    const current = versions.find((v) => v.number === shown) || versions[versions.length - 1];
    const tip = [__('Version :n', { n: current.number }), current.stateLabel].filter(Boolean).join(' · ');
    return (
        <DropdownMenu modal={false}>
            <Tooltip label={tip} side="bottom">
                <DropdownMenuTrigger
                    className="inline-flex h-6 shrink-0 items-center gap-1 rounded-md px-1.5 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors duration-150 hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)] data-[state=open]:text-[var(--ds-text-primary)]"
                    data-testid="canvas-version"
                    aria-label={tip}
                >
                    {current.state && <span className={cn('size-1.5 rounded-full', STATE_DOT[current.state])} />}
                    <span className="tabular-nums">v{current.number}</span>
                    <ChevronDown className="size-3 text-[var(--ds-text-muted)]" />
                </DropdownMenuTrigger>
            </Tooltip>
            <DropdownMenuContent align="start" className="w-72">
                <DropdownMenuLabel>{__('Versions')}</DropdownMenuLabel>
                {versions.slice().reverse().map((v) => (
                    <DropdownMenuItem key={v.number} onSelect={() => onShow(v.number)} className="h-auto py-2">
                        <span className={cn('size-2 shrink-0 rounded-full', v.state ? STATE_DOT[v.state] : 'bg-[var(--ds-border-strong)]')} />
                        <span className="min-w-0 flex-1">
                            <span className="flex items-center gap-2 text-[var(--ds-text-primary)]">
                                {__('Version :n', { n: v.number })}
                                {v.current && <span className="rounded-md bg-[var(--ds-fill-nav-active)] px-1.5 py-0.5 text-[12px] font-medium text-[var(--ds-text-secondary)]">{__('Current')}</span>}
                            </span>
                            <span className="block text-xs text-[var(--ds-text-muted)]">{[v.source, v.stateLabel].filter(Boolean).join(' · ')}</span>
                        </span>
                        {v.number === current.number && <Check className="text-[var(--ds-brand)]" />}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** « Ask the AI »: the passage rewritten by Claude, read as it comes. */
function useAssist(workspace, thread) {
    return useCallback(async (body, onText, signal) => {
        const response = await fetch(`/api/workspaces/${workspace.id}/conversations/${thread}/assist`, {
            method: 'POST',
            credentials: 'same-origin',
            signal,
            headers: requestHeaders({ 'Content-Type': 'application/json', Accept: 'text/event-stream' }),
            body: JSON.stringify(body),
        });
        if (!response.ok || !response.body) {
            let message = __('The AI could not answer.');
            try {
                const data = await response.json();
                if (response.status === 402 && isCreditsExhaustedCode(data?.code)) {
                    announceCreditsExhausted(data.code);
                }
                message = data?.code === 'subscription_required'
                    ? __('This company has no active subscription.')
                    : (data?.message || message);
            } catch {
                // An empty or HTML answer: the plain message.
            }
            throw new Error(message);
        }
        const reader = response.body.getReader();
        const decoder = new TextDecoder();
        let buffer = '';
        for (;;) {
            const { done, value } = await reader.read();
            if (done) {
                return;
            }
            buffer += decoder.decode(value, { stream: true });
            let end;
            while ((end = buffer.indexOf('\n\n')) !== -1) {
                const frame = buffer.slice(0, end);
                buffer = buffer.slice(end + 2);
                const event = frame.match(/^event: (.*)$/m)?.[1];
                const data = JSON.parse(frame.match(/^data: (.*)$/m)?.[1] || '{}');
                if (event === 'delta') {
                    onText(data.text || '');
                } else if (event === 'error') {
                    throw new Error(data.message || __('The AI could not answer.'));
                } else if (event === 'done') {
                    return;
                }
            }
        }
    }, [workspace.id, thread]);
}

/**
 * On the right of the thread, as in Avatawork: the document Claude wrote, read
 * first, then « Modify » opens the block editor, « Save » makes a new version.
 * `target` is `{ kind: 'document', id }` or `{ kind: 'scenario' }`, whose page
 * is read from the scenario and whose gestures are read back at the save.
 * Nothing here validates nor films: those stay the cards of the conversation.
 */
export function Canvas({ workspace, thread, target, request, live, onSaved, onSwitchTarget, onVideoReady, onAddToCourse, onQuoteToChat = null, onRetryVideo = null, creditsBack = false, onClose, guardRef = null }) {
    const base = `/api/workspaces/${workspace.id}/conversations/${thread}`;
    const isVideo = target?.kind === 'video';
    const scenario = target?.kind === 'scenario';
    const [data, setData] = useState(null);
    const [videoMeta, setVideoMeta] = useState(null);
    const [shown, setShown] = useState(null);
    const [mode, setMode] = useState('read');
    const [draft, setDraft] = useState(null);
    const [saving, setSaving] = useState(false);
    const [deleteDocOpen, setDeleteDocOpen] = useState(false);
    const [deletingDoc, setDeletingDoc] = useState(false);
    const [zoom, setZoom] = useState(null);
    const [wide, setWide] = useState(false);
    const [width, setWidth] = useState(() => {
        try {
            return Number(localStorage.getItem(WIDTH_KEY)) || Math.min(680, Math.max(480, Math.round(window.innerWidth * 0.44)));
        } catch {
            return 640;
        }
    });
    const assist = useAssist(workspace, thread);
    // The scenario, or the steps of its video, which play in the video of the thread (retours d'essai du 10/11).
    const video = scenario && request?.video?.id && request.video.status === 'ready' ? request.video : null;
    // What the guide exports (retours du 10/11): the A4 guide at once, the rest once rendered.
    const [videoData, setVideoData] = useState(null);
    useEffect(() => {
        setVideoData(null);
        if (!video) return;
        let alive = true;
        let timer;
        let failures = 0;
        const read = async () => {
            try {
                const { data } = await api('GET', `/api/workspaces/${workspace.id}/media/${video.id}`);
                if (!alive) return;
                failures = 0;
                setVideoData(data);
                if (data.presentation?.render === 'pending') timer = setTimeout(read, 3000);
            } catch {
                if (alive && ++failures <= 5) timer = setTimeout(read, 5000);
            }
        };
        read();
        return () => { alive = false; clearTimeout(timer); };
    }, [workspace.id, video?.id, video?.render, target?.stamp]);

    const load = useCallback(async () => {
        if (isVideo) {
            return;
        }
        try {
            if (scenario) {
                const { data: versions } = await api('GET', `${base}/request/versions`);
                setData({ scenario: versions });
            } else if (target?.id) {
                const { data: doc } = await api('GET', `${base}/documents/${target.id}${shown ? `?version=${shown}` : ''}`);
                setData({ document: doc });
            }
        } catch (e) {
            toast.error(humanError(e));
        }
    }, [base, isVideo, scenario, target?.id, shown]);

    useEffect(() => {
        if (mode === 'edit' || saving || live || isVideo) return;
        window.addEventListener('online', load);
        return () => window.removeEventListener('online', load);
    }, [load, mode, saving, live, isVideo]);

    // Another document, a new version (Claude, the agent, another tab), or a new state: read again.
    useEffect(() => {
        setMode('read');
        setDraft(null);
    }, [target?.kind, target?.id]);
    useEffect(() => {
        setShown(null);
    }, [target?.kind, target?.id]);
    useEffect(() => {
        if (mode !== 'edit') {
            load();
        }
    }, [load, request?.version, request?.status, target?.stamp]); // eslint-disable-line react-hooks/exhaustive-deps

    // One shape for both kinds: what the page shows, which version, what can be done.
    const view = useMemo(() => {
        if (scenario) {
            const versions = data?.scenario || [];
            const current = versions.find((v) => v.current) || null;
            const version = versions.find((v) => v.number === shown) || current;
            if (!version) {
                return null;
            }
            const previewUrl = (n) => (version.previews?.includes(n) && request
                ? `/api/workspaces/${workspace.id}/training-requests/${request.id}/previews/${version.number}/${n}`
                : null);
            const latest = version.number === current?.number;
            return {
                title: __('Scenario of the tutorial'),
                number: version.number,
                latest,
                content: toMarkdown(version, previewUrl),
                version,
                versions: versions.map((v) => ({ number: v.number, source: sourceLabel(v.source), state: v.rehearsal, stateLabel: rehearsalLabel(v.rehearsal), current: v.current })),
                editable: latest && Boolean(request && CORRECTABLE.includes(request.status)),
                note: latest && request && !CORRECTABLE.includes(request.status)
                    ? (FINISHED.includes(request.status)
                        ? __('This request is over: its scenario stays to read.')
                        : __('The agent is working on the request: the scenario can be changed again once it is done.'))
                    : null,
            };
        }
        const doc = data?.document;
        if (!doc || doc.id !== target?.id) {
            return null;
        }
        return {
            title: doc.title,
            number: doc.version,
            latest: doc.version === doc.latest,
            content: doc.content,
            layout: doc.layout || 'document',
            versions: doc.versions.map((v) => ({ number: v.number, source: sourceLabel(v.source), state: null, stateLabel: '', current: v.number === doc.latest })),
            editable: doc.version === doc.latest,
            latestNumber: doc.latest,
            note: null,
        };
    }, [scenario, data, shown, request, workspace.id, target?.id]);

    // What Claude is writing, as it comes: the page fills while it writes.
    const writing = useMemo(() => {
        // An unsaved text stays on screen: what Claude writes waits in the thread.
        if (!live?.input || draft !== null) {
            return null;
        }
        if (live.name === 'update_scenario') {
            const input = live.input;
            return {
                title: __('Scenario of the tutorial'),
                content: toMarkdown({
                    introduction: typeof input.introduction === 'string' ? input.introduction : '',
                    conclusion: typeof input.conclusion === 'string' ? input.conclusion : '',
                    // A step is shown once its gesture is named.
                    etapes: (Array.isArray(input.steps) ? input.steps : []).filter((s) => s && typeof s.action === 'string'),
                }),
            };
        }
        return {
            title: typeof live.input.title === 'string' ? live.input.title : '',
            content: typeof live.input.content === 'string' ? live.input.content : '',
            layout: live.input.layout || (live.input.document_id && live.input.document_id === target?.id ? view?.layout : null),
        };
    }, [live, draft === null, view?.layout]); // eslint-disable-line react-hooks/exhaustive-deps

    // For the scenario, the button says when the save also rehearses.
    const gesturesChanged = useMemo(() => {
        if (!scenario || draft === null || !view?.version) {
            return false;
        }
        try {
            return !sameGestures(fromMarkdown(draft).etapes, view.version.etapes);
        } catch {
            return true;
        }
    }, [scenario, draft, view]);

    const save = async (content) => {
        setSaving(true);
        try {
            if (scenario) {
                let parsed;
                try {
                    parsed = fromMarkdown(content);
                } catch (e) {
                    if (e instanceof ScenarioError) {
                        toast.error(e.message);
                        return false;
                    }
                    throw e;
                }
                const current = data.scenario.find((v) => v.current);
                const { data: saved } = await api('PUT', `${base}/request/scenario`, { ...parsed, base: current.number });
                toast.success(saved.rehearsed
                    ? __('Version :n saved: the agent rehearses it.', { n: saved.request.version })
                    : __('Saved.'));
                onSaved?.(saved.request);
            } else {
                const { data: saved } = await api('PUT', `${base}/documents/${target.id}`, { content, base: view.latestNumber });
                toast.success(__('Version :n saved.', { n: saved.version }));
            }
            setShown(null);
            setDraft(null);
            setMode('read');
            await load();
            return true;
        } catch (e) {
            if (e.code === 'scenario_changed' || e.code === 'document_changed') {
                toast.error(mode === 'edit'
                    ? 'Le document a changé entre-temps. Votre texte est gardé : enregistrez de nouveau pour en faire la dernière version.'
                    : __('The document changed meanwhile: here is the latest version.'));
                await load();
            } else {
                toast.error(humanError(e));
            }
            return false;
        } finally {
            setSaving(false);
        }
    };

    const { ask, dialog: unsavedDialog } = useUnsavedGuard({ dirty: draft !== null, save: () => save(draft) });
    // The page asks the same question before it shows something else here.
    useEffect(() => {
        if (!guardRef || draft === null) {
            return undefined;
        }
        guardRef.current = ask;
        return () => { guardRef.current = null; };
    }, [guardRef, ask, draft === null]); // eslint-disable-line react-hooks/exhaustive-deps

    const leave = () => ask(() => {
        setMode('read');
        setDraft(null);
    });

    // Shown as a page or as slides: the same text, no new version.
    const slides = !scenario && !isVideo && view?.layout === 'slides';
    const [presenting, setPresenting] = useState(null);
    const lay = async (layout) => {
        if (view.layout === layout) return;
        try {
            await api('PUT', `${base}/documents/${target.id}`, { layout });
            await load();
        } catch (e) {
            toast.error(humanError(e));
        }
    };
    const exportSlidesPdf = async (deck = view.content) => (await import('../slides-editor.js')).printSlides(deck);
    const uploadSlideImage = async (file) => {
        try {
            const form = new FormData();
            form.append('files[]', file, file.name);
            form.append('title', `${view.title} — ${file.name}`);
            const { data: files } = await upload(`/api/workspaces/${workspace.id}/knowledge/files`, form);
            return files?.[0]?.file_url || '';
        } catch (e) {
            toast.error(humanError(e));
            return '';
        }
    };

    const copy = async () => {
        try {
            await navigator.clipboard.writeText(stripSlideDeckBlock(view?.content || '').replace(PREVIEW_LINE, '').replace(/\n{3,}/g, '\n\n'));
            toast.success(__('Copied'));
        } catch {
            toast.error(__('The text could not be copied.'));
        }
    };
    const download = () => {
        const blob = new Blob([stripSlideDeckBlock(view?.content || '').replace(PREVIEW_LINE, '')], { type: 'text/markdown;charset=utf-8' });
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = `${(view?.title || 'document').replace(/[\\/:*?"<>|]+/g, ' ').trim()}.md`;
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
    };

    // Esc closes the canvas, as its cross does. A text being written keeps it, and an answer under way stops first.
    const panel = useRef(null);
    useEffect(() => {
        const onKey = (event) => {
            if (event.key !== 'Escape' || event.defaultPrevented || event.repeat || mode === 'edit' || document.fullscreenElement
                || document.querySelector('[role="dialog"], [role="menu"]')) {
                return;
            }
            const inside = panel.current?.contains(event.target);
            if (inside ? event.target.closest('input, textarea, [contenteditable="true"]') : document.querySelector('[data-testid="composer-run-stop"]')) {
                return;
            }
            event.preventDefault();
            ask(onClose);
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    });

    // The panel is as wide as the creator drags it, while the thread always keeps room to read.
    const widest = () => {
        const room = panel.current?.parentElement?.clientWidth || window.innerWidth - 240;
        return Math.min(960, Math.max(MIN_WIDTH, room - MIN_CHAT));
    };
    const keepWidth = (next) => {
        const kept = Math.round(Math.max(MIN_WIDTH, Math.min(widest(), next)));
        setWidth(kept);
        try {
            localStorage.setItem(WIDTH_KEY, String(kept));
        } catch {
            // A private window: the width is for this visit only.
        }
    };
    const resizeByKey = (event) => {
        const now = panel.current.getBoundingClientRect().width;
        const next = { ArrowLeft: now + 24, ArrowRight: now - 24, Home: widest(), End: MIN_WIDTH }[event.key];
        if (next !== undefined) {
            event.preventDefault();
            setWide(false);
            keepWidth(next);
        }
    };
    const resize = (event) => {
        event.preventDefault();
        const startX = event.clientX;
        const startW = panel.current.getBoundingClientRect().width;
        let last = startW;
        const prevCursor = document.body.style.cursor;
        const prevSelect = document.body.style.userSelect;
        document.body.style.cursor = 'col-resize';
        document.body.style.userSelect = 'none';
        const move = (e) => {
            last = Math.round(Math.max(MIN_WIDTH, Math.min(widest(), startW + (startX - e.clientX))));
            setWidth(last);
        };
        const up = () => {
            document.body.style.cursor = prevCursor;
            document.body.style.userSelect = prevSelect;
            window.removeEventListener('pointermove', move);
            window.removeEventListener('pointerup', up);
            window.removeEventListener('pointercancel', up);
            keepWidth(last);
        };
        window.addEventListener('pointermove', move);
        window.addEventListener('pointerup', up);
        window.addEventListener('pointercancel', up);
    };

    const editing = !isVideo && mode === 'edit' && view;
    // Everything that can be taken away, behind one button.
    const files = isVideo
        ? { video: videoMeta?.downloadUrl, render: videoMeta?.render, ...videoMeta?.exports }
        : { video: videoData?.download_url, render: videoData?.presentation?.render, ...videoData?.presentation?.exports };
    const canDownload = !editing && Boolean(files.video || files.guide);
    const specs = (isVideo && videoMeta?.specs) || [];
    const title = isVideo
        ? (videoMeta?.title || request?.video?.title || request?.prompt || 'Vidéo studio')
        : (writing?.title || view?.title || '');

    const videoBadge = isVideo && videoMeta?.status ? {
        ready: { dot: 'bg-[var(--ds-green)]', label: 'Prête' },
        // Under way: in the words the thread uses too (media/progress.js).
        working: { spin: true, label: videoMeta.statusLabel },
        waiting: { dot: 'bg-[var(--ds-text-muted)]', label: videoMeta.statusLabel },
        review: { dot: 'bg-[var(--ds-brand)]', label: videoMeta.statusLabel },
        cancelled: { dot: 'bg-[var(--ds-text-muted)]', label: videoMeta.statusLabel },
        drafting: { spin: true, label: 'Création…' },
        preview: { dot: 'bg-[var(--ds-brand)]', label: 'Aperçus' },
        failed: { dot: 'bg-[var(--ds-danger)]', label: 'Échec' },
    }[videoMeta.status] : null;

    return (
        <aside
            ref={panel}
            className={cn(
                'fixed inset-0 z-40 flex w-full flex-col bg-[var(--ds-surface-1)] md:relative md:inset-auto md:z-auto md:max-w-[calc(100%-360px)] md:border-l md:border-[var(--ds-border-divider)]',
                wide ? 'md:w-[min(72vw,1200px)]' : 'md:w-[var(--canvas-width)]',
            )}
            style={{ '--canvas-width': `${width}px` }}
            aria-label={__('Canvas')}
            data-testid="canvas"
        >
            <div
                role="separator"
                aria-orientation="vertical"
                aria-label={__('Resize the canvas')}
                aria-valuemin={MIN_WIDTH}
                aria-valuemax={widest()}
                aria-valuenow={width}
                tabIndex={0}
                data-testid="canvas-resizer"
                onPointerDown={resize}
                onKeyDown={resizeByKey}
                className="group absolute inset-y-0 -left-1 z-10 hidden w-2 cursor-col-resize touch-none select-none items-center justify-center focus-visible:outline-none md:flex"
            >
                <span className="h-full w-0.5 rounded-full bg-transparent transition-colors duration-150 group-hover:bg-[var(--ds-border)] group-focus-visible:bg-[var(--ds-brand)]/60 group-active:bg-[var(--ds-brand)]/60" />
            </div>

            {/* Unified airy canvas header: title + compact version on the left, clean ghost actions on the right. */}
            <div className={cn('@container flex h-12 shrink-0 items-center gap-1.5 px-4', (!video || editing) && !isVideo && !view?.note && 'border-b border-[var(--ds-border-divider)]')}>
                {isVideo
                    ? <Film className="size-4 shrink-0 text-[var(--ds-text-secondary)]" stroke={1.5} aria-hidden />
                    : <FileText className="size-4 shrink-0 text-[var(--ds-text-secondary)]" stroke={1.5} aria-hidden />}
                <Tooltip label={title} side="bottom">
                    <p className="min-w-0 truncate text-sm font-medium text-[var(--ds-text-primary)]">{title}</p>
                </Tooltip>
                {!isVideo && !writing && view && !editing && (
                    <VersionPicker versions={view.versions} shown={view.number} onShow={setShown} />
                )}
                <div className="min-w-0 flex-1" />
                {videoBadge && (
                    <span className="inline-flex shrink-0 items-center gap-1.5 px-1 text-xs text-[var(--ds-text-muted)]">
                        {videoBadge.spin
                            ? <Loader2 className="size-3 animate-spin text-[var(--ds-brand)]" />
                            : <span className={cn('size-1.5 rounded-full', videoBadge.dot)} />}
                        <span className="hidden @[380px]:inline">{videoBadge.label}</span>
                    </span>
                )}
                {canDownload && (
                    <DropdownMenu modal={false}>
                        <Tooltip label={__('Download')} side="bottom">
                            <DropdownMenuTrigger
                                aria-label={__('Download')}
                                className="grid size-7 shrink-0 place-items-center rounded-md text-[var(--ds-text-secondary)] transition-colors duration-150 hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)] data-[state=open]:text-[var(--ds-text-primary)] [&_svg]:size-4"
                                data-testid="canvas-download"
                            >
                                <Download stroke={1.5} />
                            </DropdownMenuTrigger>
                        </Tooltip>
                        <DropdownMenuContent align="end" className="w-auto min-w-[min(280px,calc(100vw-2rem))]" data-testid="canvas-download-menu">
                            {[
                                ['video', 'Vidéo (MP4)'],
                                ['guide', 'Guide écrit (PDF)'],
                                ['slides', 'Diaporama (PDF)'],
                                ['steps', 'Captures (images)'],
                                ['clips', 'Animations (vidéos courtes)'],
                            ].map(([key, label]) => (files[key]
                                ? (
                                    <DropdownMenuItem key={key} asChild className="whitespace-nowrap">
                                        <a href={files[key]} download>{label}</a>
                                    </DropdownMenuItem>
                                )
                                : (
                                    <DropdownMenuItem key={key} disabled className="gap-3 whitespace-nowrap">
                                        <span>{label}</span>
                                        <span className="ml-auto text-xs text-[var(--ds-text-muted)]">{files.render === 'pending' ? __('Being prepared') : 'Indisponible'}</span>
                                    </DropdownMenuItem>
                                )))}
                        </DropdownMenuContent>
                    </DropdownMenu>
                )}
                {isVideo && (
                    <DropdownMenu modal={false}>
                        <Tooltip label={__('More actions')} side="bottom">
                            <DropdownMenuTrigger
                                aria-label={__('More actions')}
                                data-testid="canvas-more"
                                className={cn('size-7 shrink-0 place-items-center rounded-md text-[var(--ds-text-secondary)] transition-colors duration-150 hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)] [&_svg]:size-4', canDownload || specs.length > 0 ? 'grid' : 'hidden md:grid')}
                            >
                                <MoreHorizontal stroke={1.5} />
                            </DropdownMenuTrigger>
                        </Tooltip>
                        <DropdownMenuContent align="end" className="w-64" data-testid="canvas-more-menu">
                            {request?.id && (videoMeta?.downloadUrl || request?.video?.status === 'ready') && onAddToCourse && (
                                <DropdownMenuItem onSelect={() => onAddToCourse({ requestId: request.id, title: request.video?.title || title })} data-testid="canvas-add-to-course-btn">
                                    <GraduationCap stroke={1.5} />{__('Add to a course')}
                                </DropdownMenuItem>
                            )}
                            <DropdownMenuItem onSelect={() => setWide((w) => !w)} className="hidden md:flex">
                                {wide ? <Minimize2 stroke={1.5} /> : <Maximize2 stroke={1.5} />}{wide ? __('Narrow the canvas') : __('Widen the canvas')}
                            </DropdownMenuItem>
                            {specs.length > 0 && (
                                <>
                                    <DropdownMenuSeparator />
                                    <p className="px-2 py-1.5 text-xs leading-5 text-[var(--ds-text-muted)] tabular-nums" data-testid="canvas-video-specs">{specs.join(' · ')}</p>
                                </>
                            )}
                        </DropdownMenuContent>
                    </DropdownMenu>
                )}
                {slides && !writing && !editing && (
                    <IconButton size="sm" label={__('Present')} onClick={() => setPresenting(0)} data-testid="canvas-present">
                        <Play stroke={1.5} />
                    </IconButton>
                )}
                {!isVideo && view && !writing && (
                    <SegmentedControl
                        iconOnly
                        className="shrink-0"
                        ariaLabel={__('Display')}
                        value={editing ? 'edit' : 'read'}
                        onChange={(next) => {
                            if (next === 'read') {
                                leave();
                                return;
                            }
                            setMode('edit');
                            // The slides and their thumbnails need the room.
                            if (slides) setWide(true);
                        }}
                        items={[
                            { id: 'read', label: __('Reading'), Icon: BookOpen, testId: 'canvas-read' },
                            { id: 'edit', label: view.editable ? __('Modify') : (view.note || __('An earlier version, read only.')), Icon: Pencil, disabled: !view.editable, testId: 'canvas-edit' },
                        ]}
                    />
                )}
                {editing && !writing && (
                    <Button size="sm" busy={saving} disabled={draft === null} onClick={() => save(draft)} data-testid="canvas-save">
                        {gesturesChanged ? <><Play />{__('Save and rehearse')}</> : <><Check />{__('Save')}</>}
                    </Button>
                )}
                {!isVideo && view && !writing && (
                    <DropdownMenu modal={false}>
                        <Tooltip label={__('More actions')} side="bottom">
                            <DropdownMenuTrigger
                                aria-label={__('More actions')}
                                className="grid size-7 place-items-center rounded-md text-[var(--ds-text-secondary)] transition-colors duration-150 hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)] data-[state=open]:bg-[var(--ds-fill-ghost-hover)] [&_svg]:size-4"
                            >
                                <MoreHorizontal stroke={1.5} />
                            </DropdownMenuTrigger>
                        </Tooltip>
                        <DropdownMenuContent align="end" className="w-56">
                            <DropdownMenuItem onSelect={copy} data-testid="canvas-copy-btn"><Copy stroke={1.5} />{__('Copy the text')}</DropdownMenuItem>
                            <DropdownMenuItem onSelect={download}><Download stroke={1.5} />{__('Download (.md)')}</DropdownMenuItem>
                            {!slides && !editing && (
                                <DropdownMenuItem onSelect={() => downloadDocx({ content: view.content.replace(PREVIEW_LINE, ''), title: view.title })} data-testid="canvas-docx"><FileText stroke={1.5} />{__('Export to Word')}</DropdownMenuItem>
                            )}
                            {slides && !editing && (
                                <>
                                    <DropdownMenuItem onSelect={() => exportSlidesPdf()} data-testid="canvas-slides-pdf"><Download stroke={1.5} />{__('Export as PDF (16:9)')}</DropdownMenuItem>
                                    <DropdownMenuItem onSelect={() => downloadSlidesPptx({ content: view.content, title: view.title })} data-testid="canvas-slides-pptx"><Presentation stroke={1.5} />{__('Export to PowerPoint')}</DropdownMenuItem>
                                </>
                            )}
                            <DropdownMenuSeparator />
                            {!scenario && !editing && (
                                <>
                                    {[['document', FileText, __('Document')], ['slides', Presentation, __('Presentation')]].map(([key, Icon, label]) => (
                                        <DropdownMenuItem key={key} onSelect={() => lay(key)} data-testid={`canvas-layout-${key}`}>
                                            <Icon stroke={1.5} />{label}
                                            {view.layout === key && <Check className="ml-auto size-3.5 shrink-0 text-[var(--ds-brand)]" />}
                                        </DropdownMenuItem>
                                    ))}
                                    <DropdownMenuSeparator />
                                </>
                            )}
                            <DropdownMenuItem onSelect={() => setWide((w) => !w)} className="hidden md:flex">
                                {wide ? <Minimize2 stroke={1.5} /> : <Maximize2 stroke={1.5} />}{wide ? __('Narrow the canvas') : __('Widen the canvas')}
                            </DropdownMenuItem>
                            {!scenario && target?.id && (
                                <>
                                    <DropdownMenuSeparator />
                                    <DropdownMenuItem
                                        className="text-[var(--ds-danger)] focus:text-[var(--ds-danger)]"
                                        onSelect={() => setDeleteDocOpen(true)}
                                        data-testid="canvas-delete-doc"
                                    >
                                        <Trash2 stroke={1.5} />{__('Delete document')}
                                    </DropdownMenuItem>
                                </>
                            )}
                        </DropdownMenuContent>
                    </DropdownMenu>
                )}
                <IconButton size="sm" label={__('Close the canvas')} onClick={() => ask(onClose)}><X stroke={1.5} /></IconButton>
            </div>

            {isVideo ? (
                <VideoCanvas
                    workspace={workspace}
                    mediaId={target.mediaId || request?.video?.id || null}
                    request={request}
                    draftingTool={target.drafting || null}
                    initialTab={target.tab || null}
                    initialFrame={typeof target.frameIndex === 'number' ? target.frameIndex : null}
                    stamp={target.stamp}
                    onSwitchScenario={request?.version ? () => onSwitchTarget?.({ kind: 'scenario', stamp: Date.now() }) : null}
                    onZoom={setZoom}
                    onVideoReady={onVideoReady}
                    onMeta={setVideoMeta}
                    onRetry={onRetryVideo}
                    onRetouch={onQuoteToChat ? ({ at, file }) => onQuoteToChat(`À ${at} de la vidéo`, file) : null}
                    creditsBack={creditsBack}
                />
            ) : (
                <>
                    {/* The views of its video, as when the video is open; then what there is to say about the text. */}
                    {video && !writing && !editing && onSwitchTarget && (
                        <VideoTabs
                            value="scenario"
                            onSelect={(key) => key !== 'scenario' && onSwitchTarget({ kind: 'video', mediaId: video.id, tab: key })}
                            frames={videoMeta?.tabs?.frames ?? previewsOf(videoData, video.is_2d).length}
                            steps={videoMeta?.tabs?.steps ?? videoData?.chapters?.length > 0}
                            scenario
                        />
                    )}
                    {!writing && view && (editing || view.note) && (
                        <p className="flex min-h-10 shrink-0 items-center border-b border-[var(--ds-border-divider)] px-4 py-1.5 text-xs text-[var(--ds-text-muted)]" data-testid="canvas-doc-toolbar">
                            {editing ? (draft === null ? __('No change yet.') : __('Changes not saved.')) : view.note}
                        </p>
                    )}

                    {writing ? (
                        <>
                            <p className="mx-4 mt-3 flex items-center gap-2 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]/60 px-3.5 py-2 text-xs font-medium text-[var(--ds-text-secondary)]" role="status" data-testid="canvas-writing">
                                <Loader2 className="size-3.5 animate-spin text-[var(--ds-brand)]" />
                                {__('The assistant is writing…')}
                            </p>
                            <div className="min-h-0 flex-1 overflow-y-auto overflow-x-hidden">
                                {writing.layout === 'slides'
                                    ? <Suspense fallback={null}><SlidesView content={writing.content} /></Suspense>
                                    : <DocumentView content={writing.content} />}
                            </div>
                        </>
                    ) : !view ? (
                        <div className="flex flex-1 flex-col items-center justify-center gap-3 p-8 text-center" data-testid="canvas-empty">
                            {data === null && (scenario || target?.id) ? (
                                <Loader2 className="size-5 animate-spin text-[var(--ds-text-muted)]" />
                            ) : (
                                <>
                                    <span className="grid size-11 place-items-center rounded-2xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]/70 text-[var(--ds-text-muted)]">
                                        <FileText className="size-5" aria-hidden />
                                    </span>
                                    <p className="max-w-xs text-sm text-[var(--ds-text-secondary)]">
                                        {__('The documents the assistant writes show here.')}
                                    </p>
                                </>
                            )}
                        </div>
                    ) : editing && slides ? (
                        <Suspense fallback={null}>
                            <SlidesEditor
                                key={target.id}
                                content={view.content}
                                onChange={setDraft}
                                onSave={() => draft !== null && save(draft)}
                                workspaceId={workspace.id}
                                docKey={`conv:${target.id}`}
                                assist={assist}
                                onUploadImage={uploadSlideImage}
                                onExportPdf={exportSlidesPdf}
                                title={view.title}
                            />
                        </Suspense>
                    ) : editing ? (
                        <DocumentEditor
                            key={`${target.kind}-${target.id}`}
                            workspaceId={workspace.id}
                            docKey={`conv:${target.id}`}
                            content={stripSlideDeckBlock(view.content)}
                            onChange={(next, changed) => setDraft(changed ? (scenario ? next : withDeckOf(next, view.content)) : null)}
                            assist={assist}
                            scenario={scenario}
                        />
                    ) : (
                        <>
                            {!view.latest && (
                                <div className="mx-4 mt-3 flex flex-wrap items-center gap-3 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]/60 px-3.5 py-2.5 text-xs text-[var(--ds-text-secondary)]">
                                    <History className="size-4 shrink-0 text-[var(--ds-text-muted)]" />
                                    <span className="flex-1">{__('You are reading version :n, an earlier one: it cannot be changed.', { n: view.number })}</span>
                                    <Button size="sm" variant="outline" disabled={saving || (scenario && !(request && CORRECTABLE.includes(request.status)))} onClick={() => save(view.content)}>
                                        {__('Start again from this version')}
                                    </Button>
                                </div>
                            )}
                            <div className="min-h-0 flex-1 overflow-y-auto overflow-x-hidden">
                                {slides
                                    ? <Suspense fallback={null}><SlidesView content={view.content} onPresentSlide={setPresenting} /></Suspense>
                                    : <DocumentView content={stripSlideDeckBlock(view.content)} onZoom={setZoom} onQuoteToChat={onQuoteToChat} />}
                            </div>
                        </>
                    )}
                </>
            )}

            {zoom && <ImageView src={zoom} onClose={() => setZoom(null)} />}

            {presenting !== null && slides && (
                <Suspense fallback={null}><Presenter content={view.content} start={presenting} onClose={() => setPresenting(null)} /></Suspense>
            )}
            {unsavedDialog}
            <Dialog open={deleteDocOpen} onOpenChange={(v) => !v && setDeleteDocOpen(false)}>
                <DialogContent
                    title={__('Delete « :name »?', { name: view?.title || __('Document') })}
                    description={__('This document and all of its versions will be permanently deleted from this conversation.')}
                    className="max-w-md"
                >
                    <div className="flex flex-col-reverse gap-2 pt-1 sm:flex-row sm:justify-end">
                        <Button type="button" variant="outline" disabled={deletingDoc} onClick={() => setDeleteDocOpen(false)}>
                            {__('Cancel')}
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            busy={deletingDoc}
                            data-testid="canvas-delete-doc-confirm"
                            onClick={async () => {
                                if (!target?.id || deletingDoc) return;
                                setDeletingDoc(true);
                                try {
                                    await api('DELETE', `${base}/documents/${target.id}`);
                                    toast.success(__('Document deleted.'));
                                    setDeleteDocOpen(false);
                                    onClose?.();
                                } catch (err) {
                                    toast.error(humanError(err));
                                } finally {
                                    setDeletingDoc(false);
                                }
                            }}
                        >
                            {!deletingDoc && <Trash2 />}
                            {__('Delete')}
                        </Button>
                    </div>
                </DialogContent>
            </Dialog>
        </aside>
    );
}
