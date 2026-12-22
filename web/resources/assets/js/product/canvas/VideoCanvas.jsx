import { Suspense, lazy, useEffect, useRef, useState } from 'react';
import { IconChevronLeft as ChevronLeft, IconChevronRight as ChevronRight, IconFileText as FileText, IconMovie as Film, IconGripHorizontal as GripHorizontal, IconPhoto as Images, IconPlaylist as ListVideo, IconLoader2 as Loader2, IconArrowsMaximize as Maximize2 } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { api, cn } from '../lib';
import { ChatErrorBanner } from '../ui/chat-primitives';
import { reportVideo, useVideoProgress } from '../media/progress';
import { VideoProgressCard } from '../media/VideoProgressCard';
import { Tooltip } from '../ui/tooltip';
import { FilmMaking, FilmStyleOffer } from './FilmMaking';

const Player = lazy(() => import('../media/Player.jsx').then((m) => ({ default: m.Player })));
const VideoSteps = lazy(() => import('../media/Player.jsx').then((m) => ({ default: m.VideoSteps })));

const DRAFT_LABELS = {
    prepare_voiceover: 'Enregistrement de la voix off et détection des temps…',
    generate_music: 'Composition de la bande-son originale et analyse du rythme…',
    fetch_stock_media: 'Préparation des visuels et médias de scène…',
    capture_product_visual: 'Capture en direct de l’interface produit…',
    import_media_to_project: 'Importation des captures réelles dans le projet…',
    generate_scene_images: 'Création des visuels de studio…',
    generate_scene_videos: 'Génération des plans vidéo…',
    draft_2d_scene: 'Mise en scène et aperçu de la séquence…',
    draft_2d_video: 'Composition des scènes, rendu des aperçus clés et audit visuel…',
    render_2d_video: 'Lancement du rendu vidéo final…',
    inspect_recorded_video: 'Inspection des captures de la vidéo…',
    edit_video: 'Préparation des retouches et effets visuels…',
    mount_video: 'Lancement du montage vidéo…',
};

function formatClock(ms) {
    if (!ms || ms <= 0) {
        return null;
    }
    const s = Math.round(ms / 1000);
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
}

/**
 * Horizontal thumbnail strip with direct drag-to-pull scrolling, edge chevrons,
 * and a tactile draggable grab handle ("poignée") underneath when overflowing.
 */
function DraggablePreviewStrip({ items, activeIndex, onSelect, compact = false }) {
    const scrollerRef = useRef(null);
    const trackRef = useRef(null);
    const dragState = useRef({ active: false, startX: 0, startScroll: 0, moved: false });
    const handleDrag = useRef({ active: false, startX: 0, startScroll: 0 });
    const [dragging, setDragging] = useState(false);
    const [metrics, setMetrics] = useState({ canScroll: false, left: false, right: false, ratio: 1, progress: 0 });

    const measure = () => {
        const el = scrollerRef.current;
        if (!el) return;
        const max = Math.max(0, el.scrollWidth - el.clientWidth);
        const canScroll = max > 4;
        setMetrics({
            canScroll,
            left: el.scrollLeft > 4,
            right: el.scrollLeft < max - 4,
            ratio: el.scrollWidth > 0 ? Math.max(0.22, Math.min(1, el.clientWidth / el.scrollWidth)) : 1,
            progress: max > 0 ? el.scrollLeft / max : 0,
        });
    };

    useEffect(() => {
        measure();
        const el = scrollerRef.current;
        if (!el || typeof ResizeObserver === 'undefined') return undefined;
        const ro = new ResizeObserver(measure);
        ro.observe(el);
        return () => ro.disconnect();
    }, [items.length]);

    useEffect(() => {
        const el = scrollerRef.current;
        const activeBtn = el?.querySelector?.('[aria-selected="true"]');
        activeBtn?.scrollIntoView?.({ inline: 'nearest', block: 'nearest', behavior: 'smooth' });
    }, [activeIndex]);

    const onStripPointerDown = (e) => {
        if (e.button !== 0) return;
        const el = scrollerRef.current;
        if (!el || el.scrollWidth <= el.clientWidth + 4) return;
        dragState.current = { active: true, startX: e.clientX, startScroll: el.scrollLeft, moved: false };
    };

    const onStripPointerMove = (e) => {
        if (!dragState.current.active) return;
        const dx = e.clientX - dragState.current.startX;
        if (!dragState.current.moved && Math.abs(dx) > 5) {
            dragState.current.moved = true;
            setDragging(true);
            scrollerRef.current?.setPointerCapture?.(e.pointerId);
        }
        if (dragState.current.moved && scrollerRef.current) {
            scrollerRef.current.scrollLeft = dragState.current.startScroll - dx;
            measure();
        }
    };

    const endStripDrag = (e) => {
        if (!dragState.current.active) return;
        const wasMoved = dragState.current.moved;
        dragState.current.active = false;
        setDragging(false);
        if (wasMoved) {
            try { scrollerRef.current?.releasePointerCapture?.(e.pointerId); } catch {}
            // Keep moved=true until the immediately following click event is ignored.
            setTimeout(() => { dragState.current.moved = false; }, 0);
        }
    };

    const onHandlePointerDown = (e) => {
        if (e.button !== 0) return;
        e.preventDefault();
        const el = scrollerRef.current;
        if (!el) return;
        handleDrag.current = { active: true, startX: e.clientX, startScroll: el.scrollLeft };
        setDragging(true);
        e.currentTarget.setPointerCapture?.(e.pointerId);
    };

    const onHandlePointerMove = (e) => {
        if (!handleDrag.current.active) return;
        const el = scrollerRef.current;
        const track = trackRef.current;
        if (!el || !track) return;
        const maxScroll = Math.max(1, el.scrollWidth - el.clientWidth);
        const thumbW = Math.max(44, track.clientWidth * metrics.ratio);
        const maxTrack = Math.max(1, track.clientWidth - thumbW);
        const dx = e.clientX - handleDrag.current.startX;
        el.scrollLeft = Math.max(0, Math.min(maxScroll, handleDrag.current.startScroll + (dx / maxTrack) * maxScroll));
        measure();
    };

    const endHandleDrag = (e) => {
        if (!handleDrag.current.active) return;
        handleDrag.current.active = false;
        setDragging(false);
        try { e.currentTarget.releasePointerCapture?.(e.pointerId); } catch {}
    };

    const nudge = (dir) => {
        const el = scrollerRef.current;
        if (!el) return;
        el.scrollBy({ left: dir * Math.max(140, el.clientWidth * 0.65), behavior: 'smooth' });
    };

    const thumbPct = Math.round(metrics.ratio * 100);
    const offsetPct = Math.round(metrics.progress * (100 - thumbPct));

    return (
        <div className="grid w-full min-w-0 grid-cols-[minmax(0,1fr)] gap-2" data-testid="preview-strip">
            <div className="relative min-w-0">
                <div
                    ref={scrollerRef}
                    role="listbox"
                    aria-label="Aperçus clés"
                    onScroll={measure}
                    onPointerDown={onStripPointerDown}
                    onPointerMove={onStripPointerMove}
                    onPointerUp={endStripDrag}
                    onPointerCancel={endStripDrag}
                    className={cn(
                        'no-scrollbar flex w-full min-w-0 select-none gap-2 overflow-x-auto py-0.5',
                        metrics.canScroll && (dragging ? 'cursor-grabbing' : 'cursor-grab'),
                    )}
                >
                    {items.map((item, i) => (
                        <Tooltip key={`${item.url}-${i}`} label={item.label} side="top">
                            <button
                                type="button"
                                role="option"
                                aria-selected={i === activeIndex}
                                draggable={false}
                                onClick={(e) => {
                                    if (dragState.current.moved) {
                                        e.preventDefault();
                                        return;
                                    }
                                    onSelect(i);
                                }}
                                className={cn(
                                    'relative shrink-0 overflow-hidden rounded-[var(--ds-radius-base)] border bg-[var(--ds-surface-0)] transition-all',
                                    i === activeIndex
                                        ? 'border-[var(--ds-brand)] ring-2 ring-[color-mix(in_srgb,var(--ds-brand)_28%,transparent)]'
                                        : 'border-[var(--ds-border-tile)] opacity-80 hover:opacity-100',
                                )}
                            >
                                <img
                                    src={item.url}
                                    alt={item.label}
                                    draggable={false}
                                    onLoad={measure}
                                    className={cn(
                                        'pointer-events-none w-auto object-contain',
                                        compact ? 'h-14 min-w-12 max-w-24' : 'h-16 min-w-14 max-w-28',
                                    )}
                                />
                                <span className="pointer-events-none absolute right-1 bottom-1 rounded bg-[var(--ds-scrim)] px-1 text-[12px] leading-4 font-medium text-white tabular-nums backdrop-blur-xs">
                                    {i + 1}
                                </span>
                            </button>
                        </Tooltip>
                    ))}
                </div>
                {metrics.left && (
                    <button
                        type="button"
                        onClick={() => nudge(-1)}
                        aria-label="Faire défiler vers la gauche"
                        className="absolute left-1 top-1/2 z-10 grid hit size-7 -translate-y-1/2 place-items-center rounded-full bg-[var(--ds-surface-popover)] text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-panel-sm)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)]"
                    >
                        <ChevronLeft stroke={1.5} className="size-4" />
                    </button>
                )}
                {metrics.right && (
                    <button
                        type="button"
                        onClick={() => nudge(1)}
                        aria-label="Faire défiler vers la droite"
                        className="absolute right-1 top-1/2 z-10 grid hit size-7 -translate-y-1/2 place-items-center rounded-full bg-[var(--ds-surface-popover)] text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-panel-sm)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)]"
                    >
                        <ChevronRight stroke={1.5} className="size-4" />
                    </button>
                )}
            </div>

            {metrics.canScroll && (
                <div
                    ref={trackRef}
                    className="relative h-5 w-full rounded-full bg-[var(--ds-fill-secondary)]"
                    data-testid="preview-strip-handle-track"
                >
                    <button
                        type="button"
                        aria-label="Tirer pour faire défiler les aperçus"
                        data-testid="preview-strip-handle"
                        onPointerDown={onHandlePointerDown}
                        onPointerMove={onHandlePointerMove}
                        onPointerUp={endHandleDrag}
                        onPointerCancel={endHandleDrag}
                        style={{ width: `${thumbPct}%`, left: `${offsetPct}%` }}
                        className={cn(
                            'absolute top-0.5 bottom-0.5 flex min-w-[44px] items-center justify-center rounded-full bg-[var(--ds-surface-popover)] text-[var(--ds-text-muted)] shadow-[var(--ds-shadow-card-flat)] transition-colors hover:text-[var(--ds-text-primary)]',
                            dragging ? 'cursor-grabbing text-[var(--ds-text-primary)]' : 'cursor-grab',
                        )}
                    >
                        <GripHorizontal stroke={1.5} className="size-3.5" aria-hidden="true" />
                    </button>
                </div>
            )}
        </div>
    );
}

function StoryboardViewer({ items, activeIndex, onSelect, onZoom, footer }) {
    const count = items.length;
    const idx = Math.max(0, Math.min(activeIndex, count - 1));
    const current = items[idx];
    const currentUrl = current?.url;
    const currentLabel = current?.label || __('Frame :n', { n: idx + 1 });

    return (
        <div className="grid w-full min-w-0 grid-cols-[minmax(0,1fr)] gap-3" data-testid="canvas-video-storyboard">
            <div className="group relative flex items-center justify-center overflow-hidden rounded-2xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]/50 p-3">
                <Tooltip label="Agrandir l'aperçu" side="top">
                    <button
                        type="button"
                        onClick={() => onZoom?.(currentUrl)}
                        className="relative block max-w-full cursor-zoom-in focus:outline-none"
                    >
                        <img
                            src={currentUrl}
                            alt={currentLabel}
                            className="max-h-[min(56vh,520px)] max-w-full rounded-lg object-contain"
                        />
                    </button>
                </Tooltip>
                {count > 1 && (
                    <>
                        <button
                            type="button"
                            onClick={() => onSelect((idx - 1 + count) % count)}
                            aria-label="Image précédente"
                            className="absolute left-2.5 top-1/2 grid hit size-8 -translate-y-1/2 place-items-center rounded-lg bg-[var(--ds-surface-1)]/90 text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-tile-more)] ring-1 ring-[var(--ds-border-divider)] transition hover:bg-[var(--ds-surface-1)]"
                        >
                            <ChevronLeft className="size-4" />
                        </button>
                        <button
                            type="button"
                            onClick={() => onSelect((idx + 1) % count)}
                            aria-label="Image suivante"
                            className="absolute right-2.5 top-1/2 grid hit size-8 -translate-y-1/2 place-items-center rounded-lg bg-[var(--ds-surface-1)]/90 text-[var(--ds-text-primary)] shadow-[var(--ds-shadow-tile-more)] ring-1 ring-[var(--ds-border-divider)] transition hover:bg-[var(--ds-surface-1)]"
                        >
                            <ChevronRight className="size-4" />
                        </button>
                    </>
                )}
                <div className="pointer-events-none absolute right-2.5 bottom-2.5 flex items-center gap-1.5 rounded-lg bg-black/70 px-2.5 py-1 text-[12px] font-medium text-white tabular-nums backdrop-blur-xs">
                    <span>{currentLabel} · {idx + 1} / {count}</span>
                    <Maximize2 className="size-3 opacity-75" />
                </div>
            </div>

            {count > 1 && (
                <DraggablePreviewStrip items={items} activeIndex={idx} onSelect={onSelect} />
            )}

            {footer && <p className="text-center text-xs text-[var(--ds-text-muted)]">{footer}</p>}
        </div>
    );
}

/** What the tab of the previews shows for a video. */
export function previewsOf(media, is2d) {
    const frames = (Array.isArray(media?.retouch?.frames) ? media.retouch.frames : []).map((url, i) => ({ url, label: __('Frame :n', { n: i + 1 }) }));
    return is2d && frames.length > 0 ? frames : [
        ...frames,
        media?.retouch?.title_url && { url: media.retouch.title_url, label: __('Title screen') },
        media?.retouch?.caption_url && { url: media.retouch.caption_url, label: __('Subtitles') },
    ].filter(Boolean);
}

/** The views of a video, the same whichever is open: they always fit, nothing else shares their line. */
export function VideoTabs({ value, onSelect, frames = 0, steps = false, scenario = false }) {
    const tabs = [
        ['video', Film, 'Vidéo'],
        frames > 0 && ['frames', Images, `Aperçus (${frames})`],
        steps && ['steps', ListVideo, __('Steps')],
        scenario && ['scenario', FileText, __('Scenario')],
    ].filter(Boolean);
    return (
        <div className="@container shrink-0 border-b border-[var(--ds-border-tile)] px-3">
            <div className="flex h-10 items-center gap-0.5" role="tablist" aria-label={__('View')} data-testid="canvas-tabs">
                {tabs.map(([key, Icon, label]) => (
                    <button
                        key={key}
                        type="button"
                        role="tab"
                        aria-selected={value === key}
                        onClick={() => onSelect(key)}
                        data-testid={`canvas-pane-${key}`}
                        className={cn(
                            'inline-flex hit h-7 shrink-0 items-center gap-1.5 whitespace-nowrap rounded-[var(--ds-radius-base)] px-2 text-[13px] transition-colors duration-150 @[420px]:px-2.5 [&_svg]:hidden @[420px]:[&_svg]:block [&_svg]:size-3.5',
                            value === key
                                ? 'bg-[var(--ds-fill-ghost-selected)] font-medium text-[var(--ds-text-primary)]'
                                : 'text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                        )}
                    >
                        <Icon stroke={1.5} />{label}
                    </button>
                ))}
            </div>
        </div>
    );
}

/**
 * Antigravity-style Studio Video Canvas inside the right panel:
 * shows live generation progress, interactive preview storyboard frames,
 * live rendering stage, and the full interactive video player + chapters once ready.
 */
export function VideoCanvas({ workspace, mediaId, request, draftingTool, initialTab = null, initialFrame = null, stamp, onSwitchScenario, onZoom, onVideoReady, onMeta, onRetry = null, creditsBack = false, onRetouch = null }) {
    const [media, setMedia] = useState(null);
    const [tab, setTab] = useState(initialTab || 'video');
    const [frameIdx, setFrameIdx] = useState(typeof initialFrame === 'number' ? initialFrame : 0);
    const [seekMs, setSeekMs] = useState(0);
    const wasReady = useRef(false);
    const filmStage = useRef(undefined);

    const [reconnected, setReconnected] = useState(0);
    useEffect(() => {
        const refresh = () => setReconnected(n => n + 1);
        window.addEventListener('online', refresh);
        return () => window.removeEventListener('online', refresh);
    }, []);
    const activeId = mediaId || request?.video?.id || null;
    // Shared with the thread: what one of the two reads, both show.
    const progress = useVideoProgress(activeId);

    useEffect(() => {
        setTab(initialTab || 'video');
        setFrameIdx(typeof initialFrame === 'number' ? initialFrame : 0);
        setSeekMs(0);
        wasReady.current = false;
    }, [activeId]); // eslint-disable-line react-hooks/exhaustive-deps

    useEffect(() => {
        if (initialTab) {
            setTab(initialTab);
        }
        if (typeof initialFrame === 'number') {
            setFrameIdx(initialFrame);
        }
    }, [stamp, initialTab, initialFrame]);

    useEffect(() => {
        if (!activeId) {
            setMedia(null);
            return undefined;
        }
        let alive = true;
        let timer;
        let failures = 0;
        const poll = async () => {
            const askedAt = Date.now();
            try {
                const { data } = await api('GET', `/api/workspaces/${workspace.id}/media/${activeId}`);
                if (!alive) {
                    return;
                }
                reportVideo(activeId, data.progress, askedAt);
                failures = 0;
                setMedia(data);
                // A film changed stage (its scenario arrived, its making started): the platform wrote it in the thread, which reads it again.
                const stageNow = data.film?.stage ?? null;
                if (filmStage.current !== undefined && filmStage.current !== stageNow) {
                    onVideoReady?.(data);
                }
                filmStage.current = stageNow;
                const isReadyNow = data.status === 'ready' && data.retouch?.montage !== 'pending';
                if (isReadyNow && !wasReady.current) {
                    wasReady.current = true;
                    onVideoReady?.(data);
                } else if (!isReadyNow) {
                    wasReady.current = false;
                }
                const busy = Boolean(draftingTool)
                    || ['queued', 'encoding'].includes(data.rgb_export?.status)
                    || data.status === 'processing'
                    || (data.status === 'uploading' && (!data.is_2d || data.is_film))
                    || data.presentation?.render === 'pending'
                    || data.retouch?.status === 'pending'
                    || data.retouch?.montage === 'pending';
                if (busy) {
                    timer = setTimeout(poll, 3000);
                }
            } catch {
                if (alive && ++failures <= 5) {
                    timer = setTimeout(poll, Math.min(30000, 1500 * 2 ** failures));
                }
            }
        };
        poll();
        return () => {
            alive = false;
            clearTimeout(timer);
        };
    }, [workspace.id, activeId, draftingTool, stamp, reconnected, progress?.key, request?.video?.render, request?.video?.status, request?.video?.montage, request?.video?.retouch]); // eslint-disable-line react-hooks/exhaustive-deps

    const status = media?.status || request?.video?.status || null;
    const is2d = Boolean(media?.is_2d || request?.video?.is_2d || request?.software === 'animation_2d');
    const previewItems = previewsOf(media, is2d);
    const frames = previewItems.map((item) => item.url);
    // A film of the film studio: asked, it waits as `uploading` while the studio makes it (one to several hours).
    const isFilm = Boolean(media?.is_film || request?.video?.is_film);
    const montage = media?.retouch?.montage ?? request?.video?.montage ?? null;
    const retouchStatus = media?.retouch?.status ?? request?.video?.retouch ?? null;

    const isRendering = status === 'processing'
        || montage === 'pending'
        || (status === 'uploading' && (!is2d || isFilm));
    const isReady = status === 'ready' && !isRendering;
    const isFailed = status === 'failed';
    const isDrafting = Boolean(draftingTool) || retouchStatus === 'pending' || (is2d && !isFilm && status === 'uploading' && frames.length === 0);

    const width = media?.width || request?.video?.width || null;
    const height = media?.height || request?.video?.height || null;
    const rawDurationMs = media?.duration_ms || request?.video?.duration_ms || null;
    // Ignore the temporary 10s placeholder created before draft_2d_video computes the real composition length.
    const duration = (is2d && status === 'uploading' && frames.length === 0 && rawDurationMs === 10000)
        ? null
        : formatClock(rawDurationMs);
    const bpm = media?.music?.bpm ? `${Math.round(media.music.bpm)} BPM` : null;
    const specs = [
        width && height ? `${width}×${height}` : null,
        media?.fps ? `${media.fps} i/s` : null,
        media?.presentation?.version > 0 ? `Documents v${media.presentation.version}` : null,
        media?.montage_version > 0 ? `Montage v${media.montage_version}` : null,
        media?.film_credits != null ? `${Number(media.film_credits).toLocaleString('fr-FR', { maximumFractionDigits: 6 })} crédits film` : null,
        duration,
        bpm ? `♪ ${bpm}` : null,
    ].filter(Boolean);

    const hasStepsTab = isReady && Array.isArray(media?.chapters) && media.chapters.length > 0;
    const hasFramesTab = isReady && frames.length > 0;
    const hasScenarioTab = Boolean(request?.version && onSwitchScenario);
    const showTabs = hasStepsTab || hasFramesTab || hasScenarioTab;
    // Keep header metadata in Canvas.jsx in sync with live video state.
    useEffect(() => {
        onMeta?.({
            title: media?.title || request?.video?.title || request?.prompt || 'Vidéo studio',
            status: progress && progress.phase !== 'documents' && progress.phase !== 'montage_failed' ? progress.state : isDrafting ? 'drafting' : isReady ? 'ready' : frames.length > 0 ? 'preview' : 'drafting',
            statusLabel: progress?.short,
            downloadUrl: isReady ? (media?.download_url || null) : null,
            render: media?.presentation?.render,
            exports: isReady ? (media?.presentation?.exports || null) : null,
            specs,
            tabs: { frames: hasFramesTab ? frames.length : 0, steps: hasStepsTab },
        });
    }, [media, request?.video?.title, request?.video?.width, request?.video?.height, request?.video?.duration_ms, request?.prompt, progress?.key, isDrafting, isReady, frames.length, onMeta]);

    // Jump back to Video tab when a step is clicked inside VideoSteps.
    useEffect(() => {
        const onSeek = (e) => {
            if (e.detail?.mediaId === activeId && typeof e.detail?.ms === 'number') {
                setSeekMs(e.detail.ms);
                setTab('video');
            }
        };
        window.addEventListener('agent-video-seek', onSeek);
        return () => window.removeEventListener('agent-video-seek', onSeek);
    }, [activeId]);

    const failure = progress?.state === 'failed' ? (
        <ChatErrorBanner
            className="max-w-full"
            heading={progress.title}
            message={progress.asked ? `${progress.reason} Une nouvelle demande est partie dans le fil.` : progress.reason}
            onRetry={progress.asked ? null : onRetry}
            creditsBack={creditsBack}
        />
    ) : null;
    const [foot, setFoot] = useState(null);
    return (
        <div className="flex min-h-0 flex-1 flex-col" data-testid="canvas-video">
            {showTabs && (
                <VideoTabs
                    value={tab}
                    onSelect={(key) => (key === 'scenario' ? onSwitchScenario() : setTab(key))}
                    frames={hasFramesTab ? frames.length : 0}
                    steps={hasStepsTab}
                    scenario={hasScenarioTab}
                />
            )}

            <div className="min-h-0 flex-1 overflow-y-auto overflow-x-hidden p-4 sm:p-5">
                {tab === 'steps' && hasStepsTab ? (
                    <Suspense fallback={<Loader2 className="mx-auto size-5 animate-spin text-[var(--ds-text-muted)]" />}>
                        <VideoSteps workspace={workspace} mediaId={activeId} />
                    </Suspense>
                ) : tab === 'frames' && previewItems.length > 0 ? (
                    <StoryboardViewer
                        items={previewItems}
                        activeIndex={frameIdx}
                        onSelect={setFrameIdx}
                        onZoom={onZoom}
                        footer="Cliquez sur une image pour l'agrandir."
                    />
                ) : isReady && activeId ? (
                    <>
                        {failure && <div className="mb-4">{failure}</div>}
                        {media?.film_style && <FilmStyleOffer style={media.film_style} workspace={workspace} mediaId={activeId} onChanged={setMedia} />}
                        <Suspense fallback={<div className="grid h-64 place-items-center rounded-xl bg-[var(--ds-fill-ghost-hover)]"><Loader2 className="size-5 animate-spin text-[var(--ds-text-muted)]" /></div>}>
                            <Player
                                workspace={workspace}
                                mediaId={activeId}
                                layout="studio"
                                startAt={seekMs}
                                onRetouch={onRetouch}
                                rgbExport={media?.id === activeId ? (media?.rgb_export || null) : null}
                                onRgbExportChange={(info) => {
                                    setMedia(m => m?.id === activeId ? { ...m, rgb_export: info } : m);
                                    setReconnected(n => n + 1);
                                }}
                            />
                        </Suspense>
                    </>
                ) : media?.film && progress && activeId ? (
                    <FilmMaking film={media.film} progress={progress} workspace={workspace} mediaId={activeId} onChanged={(data) => { reportVideo(activeId, data.progress, Date.now()); setMedia(data); }} footer={foot} />
                ) : progress?.state === 'cancelled' ? (
                    <div className="grid place-items-center gap-2 p-8 text-center" data-testid="canvas-video-cancelled">
                        <p className="text-sm font-medium text-[var(--ds-text-primary)]">{progress.title}</p>
                        <p className="max-w-md text-[13px] text-[var(--ds-text-secondary)]">{progress.hint}</p>
                    </div>
                ) : isFailed ? (
                    <div className="grid justify-items-center" data-testid="canvas-video-failed">
                        {failure}
                    </div>
                ) : isRendering ? (
                    <div className="grid gap-4" data-testid="canvas-video-rendering" role="status" aria-live="polite">
                        {frames.length > 0 && (
                            <div className="flex justify-center overflow-hidden rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-2)] p-4 shadow-[var(--ds-shadow-card-flat)]">
                                <img
                                    src={frames[Math.min(frameIdx, frames.length - 1)]}
                                    alt="Aperçu en cours de rendu"
                                    className="max-h-[min(40vh,360px)] rounded-lg object-contain opacity-95"
                                />
                            </div>
                        )}
                        {progress && <VideoProgressCard progress={progress} testId="canvas-video-progress" className="mx-auto max-w-full" />}

                        {previewItems.length > 1 && (
                            <div className="grid gap-1.5">
                                <p className="text-xs font-medium text-[var(--ds-text-muted)]">Aperçus clés ({previewItems.length})</p>
                                <DraggablePreviewStrip items={previewItems} activeIndex={frameIdx} onSelect={setFrameIdx} compact />
                            </div>
                        )}
                    </div>
                ) : frames.length > 0 ? (
                    <div className="grid gap-3">
                        {isDrafting && (
                            <div className="flex items-center gap-2 rounded-xl bg-[var(--ds-fill-ghost-hover)] px-3.5 py-2 text-xs text-[var(--ds-text-secondary)]" role="status">
                                <Loader2 className="size-3.5 shrink-0 animate-spin text-[var(--ds-brand)]" />
                                <span>{DRAFT_LABELS[draftingTool] || 'Mise à jour des aperçus clés…'}</span>
                            </div>
                        )}
                        <StoryboardViewer
                            items={previewItems}
                            activeIndex={frameIdx}
                            onSelect={setFrameIdx}
                            onZoom={onZoom}
                            footer="Aperçus clés prêts — cliquez sur Confirmer dans la conversation pour lancer le rendu vidéo final."
                        />
                    </div>
                ) : (
                    <div className="flex min-h-[320px] flex-col items-center justify-center gap-4 rounded-2xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]/45 p-8 text-center" data-testid="canvas-video-drafting" role="status">
                        <span className="relative grid size-12 place-items-center rounded-2xl bg-[var(--ds-surface-1)] text-[var(--ds-brand)] ring-1 ring-[var(--ds-border-divider)]">
                            <Film className="relative size-6" />
                        </span>
                        <div className="grid max-w-sm gap-1.5">
                            <p className="text-[15px] font-medium text-[var(--ds-text-primary)]">
                                {DRAFT_LABELS[draftingTool] || 'Préparation de la vidéo studio…'}
                            </p>
                            <p className="text-xs leading-5 text-[var(--ds-text-muted)]">
                                Les aperçus clés et la vidéo finale s&apos;afficheront ici au fil de la génération.
                            </p>
                        </div>
                    </div>
                )}
            </div>
            {/* The foot of the canvas, outside what scrolls: a film puts its decision there. */}
            <div ref={setFoot} className="shrink-0" />
        </div>
    );
}
