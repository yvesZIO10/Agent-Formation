import { Suspense, lazy, useEffect, useRef, useState } from 'react';
import { IconWaveSine as AudioLines, IconBadgeCc as Captions, IconChevronLeft as ChevronLeft, IconChevronRight as ChevronRight, IconMovie as Clapperboard, IconFileText as FileText, IconMovie as Film, IconPhoto as Images, IconListNumbers as ListOrdered, IconPlaylist as ListVideo, IconLoader2 as Loader2, IconArrowsMaximize as Maximize2, IconMusic as Music, IconSparkles as Sparkles, IconAlertTriangle as TriangleAlert } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { api, cn } from '../lib';
import { Tooltip } from '../ui/tooltip';
import { FilmMaking, FilmStyleOffer } from './FilmMaking';

const Player = lazy(() => import('../media/Player.jsx').then((m) => ({ default: m.Player })));
const VideoSteps = lazy(() => import('../media/Player.jsx').then((m) => ({ default: m.VideoSteps })));

const RENDER_STEPS = [
    { icon: AudioLines, label: 'Voix off' },
    { icon: Music, label: 'Bande-son' },
    { icon: Sparkles, label: 'Motion blur 60 i/s' },
    { icon: Clapperboard, label: 'Assemblage' },
];

const WORKSTATION_STEPS = [
    { icon: AudioLines, label: () => __('Voice-over') },
    { icon: Captions, label: () => __('Subtitles') },
    { icon: ListOrdered, label: () => __('Chapters') },
    { icon: Clapperboard, label: () => __('Assembly') },
];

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

function StoryboardViewer({ frames, activeIndex, onSelect, onZoom, footer }) {
    const count = frames.length;
    const idx = Math.max(0, Math.min(activeIndex, count - 1));
    const currentUrl = frames[idx];

    return (
        <div className="grid min-w-0 gap-3" data-testid="canvas-video-storyboard">
            <div className="group relative flex items-center justify-center overflow-hidden rounded-2xl border border-hairline bg-surface-2/50 p-3">
                <Tooltip label="Agrandir l'aperçu" side="top">
                    <button
                        type="button"
                        onClick={() => onZoom?.(currentUrl)}
                        className="relative block max-w-full cursor-zoom-in focus:outline-none"
                    >
                        <img
                            src={currentUrl}
                            alt={__('Frame :n', { n: idx + 1 })}
                            className="max-h-[min(56vh,520px)] max-w-full rounded-lg object-contain shadow-[0_2px_12px_rgba(0,0,0,0.08)]"
                        />
                    </button>
                </Tooltip>
                {count > 1 && (
                    <>
                        <button
                            type="button"
                            onClick={() => onSelect((idx - 1 + count) % count)}
                            aria-label="Image précédente"
                            className="absolute left-2.5 top-1/2 grid size-8 -translate-y-1/2 place-items-center rounded-lg bg-surface/90 text-label-1 shadow-xs ring-1 ring-hairline transition hover:bg-surface"
                        >
                            <ChevronLeft className="size-4" />
                        </button>
                        <button
                            type="button"
                            onClick={() => onSelect((idx + 1) % count)}
                            aria-label="Image suivante"
                            className="absolute right-2.5 top-1/2 grid size-8 -translate-y-1/2 place-items-center rounded-lg bg-surface/90 text-label-1 shadow-xs ring-1 ring-hairline transition hover:bg-surface"
                        >
                            <ChevronRight className="size-4" />
                        </button>
                    </>
                )}
                <div className="pointer-events-none absolute right-2.5 bottom-2.5 flex items-center gap-1.5 rounded-lg bg-black/70 px-2.5 py-1 text-[11px] font-medium text-white tabular-nums backdrop-blur-xs">
                    <span>Image {idx + 1} / {count}</span>
                    <Maximize2 className="size-3 opacity-75" />
                </div>
            </div>

            {count > 1 && (
                <div className="flex gap-2 overflow-x-auto pb-1" role="listbox" aria-label="Aperçus clés">
                    {frames.map((url, i) => (
                        <button
                            key={url}
                            type="button"
                            role="option"
                            aria-selected={i === idx}
                            onClick={() => onSelect(i)}
                            className={cn(
                                'relative shrink-0 overflow-hidden rounded-lg border bg-fill-1 transition-all',
                                i === idx
                                    ? 'border-primary ring-2 ring-primary/25'
                                    : 'border-hairline opacity-75 hover:opacity-100',
                            )}
                        >
                            <img src={url} alt={`Aperçu ${i + 1}`} className="h-16 w-auto min-w-14 max-w-28 object-contain" />
                            <span className="absolute right-1 bottom-1 rounded bg-black/65 px-1 text-[10px] leading-4 text-white tabular-nums">
                                {i + 1}
                            </span>
                        </button>
                    ))}
                </div>
            )}

            {footer && <p className="text-center text-xs text-label-3">{footer}</p>}
        </div>
    );
}

/**
 * Antigravity-style Studio Video Canvas inside the right panel:
 * shows live generation progress, interactive preview storyboard frames,
 * live rendering stage, and the full interactive video player + chapters once ready.
 */
export function VideoCanvas({ workspace, mediaId, request, draftingTool, stamp, onSwitchScenario, onZoom, onVideoReady, onMeta }) {
    const [media, setMedia] = useState(null);
    const [tab, setTab] = useState('video');
    const [frameIdx, setFrameIdx] = useState(0);
    const [lit, setLit] = useState(0);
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

    useEffect(() => {
        setTab('video');
        setFrameIdx(0);
        setSeekMs(0);
        wasReady.current = false;
    }, [activeId]);

    useEffect(() => {
        if (!activeId) {
            setMedia(null);
            return undefined;
        }
        let alive = true;
        let timer;
        let failures = 0;
        const poll = async () => {
            try {
                const { data } = await api('GET', `/api/workspaces/${workspace.id}/media/${activeId}`);
                if (!alive) {
                    return;
                }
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
    }, [workspace.id, activeId, draftingTool, stamp, reconnected, request?.video?.render, request?.video?.status, request?.video?.montage, request?.video?.retouch]); // eslint-disable-line react-hooks/exhaustive-deps

    const frames = Array.isArray(media?.retouch?.frames) && media.retouch.frames.length > 0
        ? media.retouch.frames
        : [media?.retouch?.title_url, media?.retouch?.caption_url].filter(Boolean);

    const status = media?.status || request?.video?.status || null;
    const is2d = Boolean(media?.is_2d || request?.video?.is_2d || request?.software === 'animation_2d');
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

    // Keep header metadata in Canvas.jsx in sync with live video state.
    useEffect(() => {
        onMeta?.({
            title: media?.title || request?.video?.title || request?.prompt || 'Vidéo studio',
            status: isFailed ? 'failed' : media?.film ? (media.film.stage === 'review' ? 'review' : !media.film.working ? 'queued' : media.film.stage === 'plan' ? 'scenario' : 'making') : isRendering ? 'rendering' : isDrafting ? 'drafting' : isReady ? 'ready' : frames.length > 0 ? 'preview' : 'drafting',
            downloadUrl: isReady ? (media?.download_url || null) : null,
            render: media?.presentation?.render,
            exports: isReady ? (media?.presentation?.exports || null) : null,
            width: media?.width || request?.video?.width || null,
            height: media?.height || request?.video?.height || null,
            fps: media?.fps || null,
            durationMs: media?.duration_ms || request?.video?.duration_ms || null,
            bpm: media?.music?.bpm || null,
        });
    }, [media, request?.video?.title, request?.video?.width, request?.video?.height, request?.video?.duration_ms, request?.prompt, isFailed, isRendering, isDrafting, isReady, frames.length, onMeta]);

    // Cycle active highlight pill while rendering or drafting.
    useEffect(() => {
        if (!isRendering && !isDrafting) {
            return undefined;
        }
        const timer = setInterval(() => setLit((n) => (n + 1) % RENDER_STEPS.length), 1800);
        return () => clearInterval(timer);
    }, [isRendering, isDrafting]);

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
    const hasScenarioTab = Boolean(request?.version);
    const showTabs = hasStepsTab || hasFramesTab || hasScenarioTab;
    // A film the studio is still making goes through none of these steps: it shows none, rather than false ones.
    const stepsList = isFilm && status === 'uploading' ? [] : is2d ? RENDER_STEPS : WORKSTATION_STEPS;

    const [foot, setFoot] = useState(null);
    return (
        <div className="flex min-h-0 flex-1 flex-col" data-testid="canvas-video">
            {(showTabs || specs.length > 0) && (
                <div className="flex h-10 shrink-0 items-center gap-2 border-b border-hairline px-4">
                    {showTabs && (
                        <div className="flex items-center gap-0.5" role="tablist" aria-label={__('View')}>
                            <button
                                type="button"
                                role="tab"
                                aria-selected={tab === 'video'}
                                aria-pressed={tab === 'video'}
                                onClick={() => setTab('video')}
                                data-testid="canvas-pane-video"
                                className={cn(
                                    'inline-flex h-7 items-center gap-1.5 whitespace-nowrap rounded-md px-2.5 text-[13px] transition-colors duration-150 [&_svg]:size-3.5',
                                    tab === 'video'
                                        ? 'bg-[var(--ds-fill-ghost-selected)] font-medium text-label-1'
                                        : 'text-label-2 hover:bg-[var(--ds-fill-ghost-hover)] hover:text-label-1',
                                )}
                            >
                                <Film stroke={1.5} />Vidéo
                            </button>
                            {hasFramesTab && (
                                <button
                                    type="button"
                                    role="tab"
                                    aria-selected={tab === 'frames'}
                                    aria-pressed={tab === 'frames'}
                                    onClick={() => setTab('frames')}
                                    data-testid="canvas-pane-frames"
                                    className={cn(
                                        'inline-flex h-7 items-center gap-1.5 whitespace-nowrap rounded-md px-2.5 text-[13px] transition-colors duration-150 [&_svg]:size-3.5',
                                        tab === 'frames'
                                            ? 'bg-[var(--ds-fill-ghost-selected)] font-medium text-label-1'
                                            : 'text-label-2 hover:bg-[var(--ds-fill-ghost-hover)] hover:text-label-1',
                                    )}
                                >
                                    <Images stroke={1.5} />Aperçus ({frames.length})
                                </button>
                            )}
                            {hasStepsTab && (
                                <button
                                    type="button"
                                    role="tab"
                                    aria-selected={tab === 'steps'}
                                    aria-pressed={tab === 'steps'}
                                    onClick={() => setTab('steps')}
                                    data-testid="canvas-pane-steps"
                                    className={cn(
                                        'inline-flex h-7 items-center gap-1.5 whitespace-nowrap rounded-md px-2.5 text-[13px] transition-colors duration-150 [&_svg]:size-3.5',
                                        tab === 'steps'
                                            ? 'bg-[var(--ds-fill-ghost-selected)] font-medium text-label-1'
                                            : 'text-label-2 hover:bg-[var(--ds-fill-ghost-hover)] hover:text-label-1',
                                    )}
                                >
                                    <ListVideo stroke={1.5} />{__('Steps')}
                                </button>
                            )}
                            {hasScenarioTab && onSwitchScenario && (
                                <button
                                    type="button"
                                    role="tab"
                                    aria-selected={false}
                                    onClick={onSwitchScenario}
                                    data-testid="canvas-pane-scenario"
                                    className="inline-flex h-7 items-center gap-1.5 whitespace-nowrap rounded-md px-2.5 text-[13px] text-label-2 transition-colors duration-150 hover:bg-[var(--ds-fill-ghost-hover)] hover:text-label-1 [&_svg]:size-3.5"
                                >
                                    <FileText stroke={1.5} />{__('Scenario')}
                                </button>
                            )}
                        </div>
                    )}
                    {specs.length > 0 && (
                        <span className="ml-auto truncate text-[11.5px] text-label-3 tabular-nums" data-testid="canvas-video-specs">
                            {specs.join(' · ')}
                        </span>
                    )}
                </div>
            )}

            <div className="min-h-0 flex-1 overflow-y-auto overflow-x-hidden p-5">
                {tab === 'steps' && hasStepsTab ? (
                    <Suspense fallback={<Loader2 className="mx-auto size-5 animate-spin text-label-3" />}>
                        <VideoSteps workspace={workspace} mediaId={activeId} />
                    </Suspense>
                ) : tab === 'frames' && frames.length > 0 ? (
                    <StoryboardViewer
                        frames={frames}
                        activeIndex={frameIdx}
                        onSelect={setFrameIdx}
                        onZoom={onZoom}
                        footer="Cliquez sur une image pour l'agrandir."
                    />
                ) : isReady && activeId ? (
                    <>
                        {media?.film_style && <FilmStyleOffer style={media.film_style} workspace={workspace} mediaId={activeId} onChanged={setMedia} />}
                        <Suspense fallback={<div className="grid h-64 place-items-center rounded-xl bg-fill-1"><Loader2 className="size-5 animate-spin text-label-3" /></div>}>
                            <Player
                                workspace={workspace}
                                mediaId={activeId}
                                layout="studio"
                                startAt={seekMs}
                                rgbExport={media?.id === activeId ? (media?.rgb_export || null) : null}
                                onRgbExportChange={(info) => {
                                    setMedia(m => m?.id === activeId ? { ...m, rgb_export: info } : m);
                                    setReconnected(n => n + 1);
                                }}
                            />
                        </Suspense>
                    </>
                ) : media?.film && activeId ? (
                    <FilmMaking film={media.film} workspace={workspace} mediaId={activeId} onChanged={setMedia} footer={foot} />
                ) : isFailed ? (
                    <div className="grid place-items-center gap-3 rounded-2xl border border-destructive/20 bg-destructive/5 p-8 text-center" data-testid="canvas-video-failed">
                        <TriangleAlert className="size-8 text-destructive" />
                        <p className="text-sm font-medium text-label-1">La vidéo n&apos;a pas pu être générée</p>
                        <p className="max-w-md text-xs text-label-2">{media?.failure_reason || request?.video?.failure_reason || __('The video could not be prepared.')}</p>
                    </div>
                ) : isRendering ? (
                    <div className="grid gap-4" data-testid="canvas-video-rendering" role="status" aria-live="polite">
                        <div className="relative overflow-hidden rounded-2xl border border-hairline bg-surface-2/45 p-6">
                            {frames.length > 0 && (
                                <div className="mb-5 flex justify-center">
                                    <img
                                        src={frames[Math.min(frameIdx, frames.length - 1)]}
                                        alt="Aperçu en cours de rendu"
                                        className="max-h-[min(42vh,380px)] rounded-xl object-contain opacity-90 shadow-sm"
                                    />
                                </div>
                            )}
                            <div className="mx-auto flex max-w-md flex-col items-center gap-3 text-center">
                                <span className="relative grid size-11 place-items-center rounded-full bg-surface text-primary shadow-xs ring-1 ring-hairline">
                                    <span className="absolute inset-0 animate-ping rounded-full bg-primary/15 motion-reduce:hidden" aria-hidden />
                                    <Film className="relative size-5" />
                                </span>
                                <div className="grid gap-1">
                                    <p className="text-[15px] font-medium text-label-1">
                                        {status === 'uploading' && isFilm
                                            ? "L'atelier fabrique le film : comptez de une à plusieurs heures."
                                            : status === 'uploading' && !is2d
                                            ? __('The workstation sends the video.')
                                            : is2d
                                                ? 'Rendu de la vidéo finale en cours…'
                                                : __('The video is being prepared for playback.')}
                                    </p>
                                    <p className="text-xs text-label-3">
                                        {isFilm && status === 'uploading'
                                            ? 'Vous pouvez fermer cette page : le film apparaîtra ici, et un message vous préviendra dans le fil.'
                                            : 'La vidéo apparaîtra automatiquement ici dès que le rendu est prêt.'}
                                    </p>
                                </div>
                                <ul className="mt-1 flex flex-wrap justify-center gap-1.5" aria-hidden>
                                    {stepsList.map((part, i) => {
                                        const PartIcon = part.icon;
                                        const label = typeof part.label === 'function' ? part.label() : part.label;
                                        return (
                                            <li
                                                key={label}
                                                className={cn(
                                                    'flex items-center gap-1 rounded-lg px-2.5 py-1 text-xs transition-colors duration-300',
                                                    i === lit ? 'bg-surface font-medium text-label-1 shadow-2xs ring-1 ring-hairline' : 'text-label-3',
                                                )}
                                            >
                                                <PartIcon className="size-3" />
                                                {label}
                                            </li>
                                        );
                                    })}
                                </ul>
                            </div>
                        </div>

                        {frames.length > 1 && (
                            <div className="grid gap-1.5">
                                <p className="text-xs font-medium text-label-3">Aperçus clés ({frames.length})</p>
                                <div className="flex gap-2 overflow-x-auto pb-1">
                                    {frames.map((url, i) => (
                                        <button
                                            key={url}
                                            type="button"
                                            onClick={() => setFrameIdx(i)}
                                            className={cn(
                                                'relative shrink-0 overflow-hidden rounded-lg border bg-fill-1 transition-all',
                                                i === frameIdx ? 'border-primary ring-2 ring-primary/25' : 'border-hairline opacity-75 hover:opacity-100',
                                            )}
                                        >
                                            <img src={url} alt={`Aperçu ${i + 1}`} className="h-14 w-auto min-w-12 max-w-24 object-contain" />
                                            <span className="absolute right-1 bottom-1 rounded bg-black/65 px-1 text-[10px] leading-4 text-white tabular-nums">{i + 1}</span>
                                        </button>
                                    ))}
                                </div>
                            </div>
                        )}
                    </div>
                ) : frames.length > 0 ? (
                    <div className="grid gap-3">
                        {isDrafting && (
                            <div className="flex items-center gap-2 rounded-xl bg-fill-1 px-3.5 py-2 text-xs text-label-2" role="status">
                                <Loader2 className="size-3.5 shrink-0 animate-spin text-primary" />
                                <span>{DRAFT_LABELS[draftingTool] || 'Mise à jour des aperçus clés…'}</span>
                            </div>
                        )}
                        <StoryboardViewer
                            frames={frames}
                            activeIndex={frameIdx}
                            onSelect={setFrameIdx}
                            onZoom={onZoom}
                            footer="Aperçus clés prêts — cliquez sur Confirmer dans la conversation pour lancer le rendu vidéo final."
                        />
                    </div>
                ) : (
                    <div className="flex min-h-[320px] flex-col items-center justify-center gap-4 rounded-2xl border border-hairline bg-surface-2/45 p-8 text-center" data-testid="canvas-video-drafting" role="status">
                        <span className="relative grid size-12 place-items-center rounded-2xl bg-surface text-primary shadow-xs ring-1 ring-hairline">
                            <span className="absolute inset-0 animate-ping rounded-2xl bg-primary/15 motion-reduce:hidden" aria-hidden />
                            <Film className="relative size-6" />
                        </span>
                        <div className="grid max-w-sm gap-1.5">
                            <p className="text-[15px] font-medium text-label-1">
                                {DRAFT_LABELS[draftingTool] || 'Préparation de la vidéo studio…'}
                            </p>
                            <p className="text-xs leading-5 text-label-3">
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
