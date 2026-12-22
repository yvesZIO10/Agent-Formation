import { useCallback, useEffect, useId, useRef, useState } from 'react';
import { IconHeadphones as Headphones, IconPalette as Palette, IconBook as BookOpen, IconCheck as Check, IconChevronDown as ChevronDown, IconDownload as Download, IconLayout as LayoutTemplate, IconPlaylist as ListVideo, IconMessage as MessageSquare, IconLoader2 as Loader2, IconPlayerPlay as Play, IconAlertTriangle as TriangleAlert } from '@tabler/icons-react';
import { toast } from 'sonner';
import { __ } from '../../base/translate';
import { api, cn, humanError } from '../lib';
import { MediaControls, PlayerMenu, PlayerMenuItem } from './Controls';
import { PlaybackError, usePlayback } from './usePlayback';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuTrigger } from '../ui/dropdown-menu';
import { Button } from '../ui/button';
import { Tooltip } from '../ui/tooltip';
import { receiveFilm } from '../canvas/receive-film.mjs';

const SPEEDS = ['0.5', '0.75', '1', '1.25', '1.5', '2'];
const AUDIO_MODES = [
    {
        value: 'duck_original_under_voiceover',
        label: 'Son terrain + voix off',
        hint: 'Voix off avec sons machine préservés',
    },
    {
        value: 'keep_original_only',
        label: 'Son terrain uniquement',
        hint: 'Bande son d’origine sans voix off',
    },
    {
        value: 'replace_with_voiceover',
        label: 'Voix off uniquement',
        hint: 'Remplace le son d’origine',
    },
];
const WAITING = ['uploading', 'processing'];
/** What is behind the subtitles the player draws, as the montage burns them (Captions, 23/11). */
const PLATES = { none: 'transparent', dark: 'rgba(12, 12, 14, 0.78)', light: 'rgba(255, 255, 255, 0.9)' };
const OVERLAY_ICON_BTN = 'inline-flex size-7 shrink-0 items-center justify-center rounded-lg text-white/90 transition-colors duration-150 hover:bg-white/15 hover:text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white/70 @[480px]:size-8 [&_svg]:size-[16px] @[480px]:[&_svg]:size-[17px]';

/** The written guide (lot 5, D): the logo, the title, then each step with its gesture, its comment and its image. */
export function LessonGuide({ media, onSeek = null, embedded = false }) {
    const guide = media?.guide;
    if (!guide) {
        return null;
    }
    return (
        <article className={cn('grid gap-4', !embedded && 'rounded-xl border border-[var(--ds-border-divider)] p-4')} data-testid="video-guide">
            <header className="flex items-center gap-3">
                {guide.logo_url && <img src={guide.logo_url} alt="" className="h-8 w-auto max-w-32 object-contain" />}
                <h3 className="text-base font-semibold text-[var(--ds-text-primary)]">{guide.title}</h3>
            </header>
            {guide.introduction && <p className="text-sm leading-6 text-[var(--ds-text-secondary)]">{guide.introduction}</p>}
            <ol className="grid gap-5">
                {media.chapters.map((c) => (
                    <li key={c.step} className="grid gap-2">
                        <div className="flex flex-wrap items-baseline gap-2">
                            {onSeek && c.start_ms !== undefined && (
                                <button
                                    type="button"
                                    onClick={() => onSeek(c.start_ms)}
                                    className="inline-flex shrink-0 items-center gap-1 rounded-md bg-[var(--ds-brand)]/10 px-1.5 py-0.5 text-xs font-medium tabular-nums text-[var(--ds-brand)] transition-colors hover:bg-[var(--ds-brand)]/15"
                                    aria-label={__('Play from :time', { time: clock(c.start_ms) })}
                                >
                                    <Play className="size-2.5 fill-current" aria-hidden />
                                    {clock(c.start_ms)}
                                </button>
                            )}
                            <p className="text-sm font-medium text-[var(--ds-text-primary)]">{c.title}</p>
                        </div>
                        {c.comment && <p className="text-sm leading-6 text-[var(--ds-text-secondary)]">{c.comment}</p>}
                        {c.image_url && <img src={c.image_url} alt={c.title} loading="lazy" className="w-full rounded-lg border border-[var(--ds-border-divider)]" />}
                    </li>
                ))}
            </ol>
            {guide.conclusion && <p className="text-sm leading-6 text-[var(--ds-text-secondary)]">{guide.conclusion}</p>}
        </article>
    );
}

const Guide = LessonGuide;

const clock = (ms) => {
    const s = Math.floor(ms / 1000);
    return `${Math.floor(s / 60)}:${String(s % 60).padStart(2, '0')}`;
};

/**
 * The steps of the video, like the table of contents of an e-learning: the thumbnail, the time, the title and the
 * comment of each, the one playing marked and kept in view. Made for 100 steps: it scrolls on its own.
 */
const LAYOUTS = () => ({
    full: __('Full frame'),
    zoom: __('Zoom on the area'),
    before_after: __('Before / after'),
    sequence: __('Sequence'),
});

/** The layout of a step in the guide: chosen by the platform, changed here (decided on 10/11). */
function LayoutPicker({ step, layout, chosen, onChange }) {
    if (layout?.in) {
        return <span className="text-[12px] text-[var(--ds-text-muted)]">{__('With step :n', { n: layout.in })}</span>;
    }
    return (
        <DropdownMenu modal={false}>
            <DropdownMenuTrigger className="inline-flex h-6 items-center gap-1 rounded-full bg-[var(--ds-fill-ghost-hover)] px-2 text-[12px] font-medium text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-nav-active)] data-[state=open]:bg-[var(--ds-fill-nav-active)]" data-testid={`layout-${step}`}>
                <LayoutTemplate className="size-3" />{LAYOUTS()[layout?.kind] || layout?.kind}<ChevronDown className="size-3" />
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" className="w-52">
                <DropdownMenuLabel>{__('Layout in the guide')}</DropdownMenuLabel>
                <DropdownMenuItem onSelect={() => onChange(step, 'auto')}>
                    {__('Chosen for you')}{!chosen && <Check className="ml-auto text-[var(--ds-brand)]" />}
                </DropdownMenuItem>
                {Object.entries(LAYOUTS()).map(([key, label]) => (
                    <DropdownMenuItem key={key} onSelect={() => onChange(step, key)}>
                        {label}{chosen === key && <Check className="ml-auto text-[var(--ds-brand)]" />}
                    </DropdownMenuItem>
                ))}
            </DropdownMenuContent>
        </DropdownMenu>
    );
}

/** The title of a step without « Étape 3 · », said apart above it. */
const stepTitle = (title) => (title || '').replace(/^Étape \d+ · /u, '');

function Steps({ chapters, current, onSeek, layouts, chosen, onLayout }) {
    const list = useRef(null);
    useEffect(() => {
        list.current?.querySelector('[aria-current="step"]')?.scrollIntoView({ block: 'nearest' });
    }, [current?.step]);
    return (
        <nav className="flex min-h-0 flex-col" aria-label={__('Steps')} data-testid="video-chapters">
            <p className="flex items-center gap-2 px-2 pb-2 text-xs font-medium text-[var(--ds-text-muted)]">
                <ListVideo className="size-3.5" />{__(':count steps', { count: chapters.length })}
            </p>
            <ol ref={list} className="grid min-h-0 gap-0.5 overflow-y-auto pr-1">
                {chapters.map((c) => (
                    <li key={c.step} className="relative">
                        {onLayout && layouts && (
                            <span className="absolute right-2 bottom-1.5 z-10">
                                <LayoutPicker step={c.step} layout={layouts[String(c.step)]} chosen={chosen?.[String(c.step)]} onChange={onLayout} />
                            </span>
                        )}
                        <Tooltip label={c.title} side="top">
                            <button
                                type="button"
                                onClick={() => onSeek(c.start_ms)}
                                className={cn(
                                    'relative flex w-full items-start gap-3 rounded-lg px-2 py-2 text-left transition-colors duration-150 hover:bg-[var(--ds-fill-ghost-hover)]',
                                    onLayout && 'pb-8',
                                    current?.step === c.step && 'bg-[var(--ds-fill-ghost-hover)] before:absolute before:inset-y-2 before:left-0 before:w-0.5 before:rounded-full before:bg-[var(--ds-brand)]',
                                )}
                                aria-current={current?.step === c.step ? 'step' : undefined}
                            >
                                <span className="relative h-[54px] w-24 shrink-0 overflow-hidden rounded-md bg-[var(--ds-fill-nav-active)]">
                                    {c.thumbnail_url && <img src={c.thumbnail_url} alt="" className="size-full object-cover" />}
                                    {/* The time on the picture, as on a video site: the text keeps its own column. */}
                                    <span className="absolute bottom-1 right-1 rounded bg-black/70 px-1 text-[12px] leading-4 text-white tabular-nums">{clock(c.start_ms)}</span>
                                </span>
                                <span className="grid min-w-0 flex-1 gap-0.5">
                                    <span className="text-xs font-medium text-[var(--ds-text-muted)]">{__('Step :n', { n: c.step })}</span>
                                    <span className={cn('line-clamp-2 text-sm leading-5', current?.step === c.step ? 'font-medium text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-primary)]')}>
                                        {stepTitle(c.title)}
                                    </span>
                                    {c.comment && <span className="line-clamp-2 text-xs leading-[18px] text-[var(--ds-text-secondary)]">{c.comment}</span>}
                                </span>
                            </button>
                        </Tooltip>
                    </li>
                ))}
            </ol>
        </nav>
    );
}

/** The steps under a video, as the chapters of a video site: a time and a title per line, nothing that looks like a section. */
export function LessonChapters({ chapters, currentStep, onSeek, showComments = false }) {
    return (
        <ol className="grid gap-0.5" aria-label={__('Steps')} data-testid="video-chapters">
            {chapters.map((c) => {
                const on = currentStep === c.step;
                return (
                    <li key={c.step}>
                        <button
                            type="button"
                            onClick={() => onSeek(c.start_ms)}
                            aria-current={on ? 'step' : undefined}
                            className={cn(
                                'relative flex w-full items-start gap-3 rounded-lg px-2.5 py-2 text-left text-sm transition-colors duration-150',
                                on ? 'bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)]/60 hover:text-[var(--ds-text-primary)]',
                            )}
                        >
                            <span className={cn('mt-0.5 inline-flex w-11 shrink-0 items-center gap-1 text-xs font-medium tabular-nums', on ? 'text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-muted)]')}>
                                {on && <Play className="size-2.5 shrink-0 fill-current text-[var(--ds-brand)]" aria-hidden />}
                                {clock(c.start_ms)}
                            </span>
                            <span className="grid min-w-0 flex-1 gap-0.5">
                                <span className={cn('min-w-0 text-[var(--ds-text-primary)]', on && 'font-medium')}>{stepTitle(c.title)}</span>
                                {showComments && c.comment && (
                                    <span className="line-clamp-2 text-xs leading-relaxed text-[var(--ds-text-secondary)]">{c.comment}</span>
                                )}
                            </span>
                        </button>
                    </li>
                );
            })}
        </ol>
    );
}

function Chapters({ chapters, current, onSeek }) {
    return <LessonChapters chapters={chapters} currentStep={current?.step} onSeek={onSeek} />;
}

/** The canvas and the video of the thread talk through the window: the time played, and a step to play. */
const TIME = 'agent-video-time';
const SEEK = 'agent-video-seek';

/**
 * The steps of a video, alone, for the canvas (retours d'essai du 10/11): a click plays the step in the video of
 * the thread, the step being played is marked as the video goes.
 */
export function VideoSteps({ workspace, mediaId }) {
    const [media, setMedia] = useState(null);
    const [time, setTime] = useState(0);
    useEffect(() => {
        let alive = true;
        api('GET', `/api/workspaces/${workspace.id}/media/${mediaId}`).then(({ data }) => alive && setMedia(data)).catch(() => {});
        const follow = (e) => e.detail?.mediaId === mediaId && setTime(e.detail.ms);
        window.addEventListener(TIME, follow);
        return () => {
            alive = false;
            window.removeEventListener(TIME, follow);
        };
    }, [workspace.id, mediaId]);
    if (!media) {
        return <Loader2 className="mx-auto size-5 animate-spin text-[var(--ds-text-muted)]" />;
    }
    const current = media.chapters.findLast((c) => time >= c.start_ms) || media.chapters[0];
    const play = (ms) => window.dispatchEvent(new CustomEvent(SEEK, { detail: { mediaId, ms } }));
    const presentation = media.presentation || {};
    const layout = async (step, kind) => {
        try {
            const { data } = await api('PUT', `/api/workspaces/${workspace.id}/media/${mediaId}/layouts`, { layouts: { [step]: kind } });
            setMedia((m) => ({ ...m, presentation: { ...m.presentation, ...data, chosen: { ...(m.presentation?.chosen || {}), [step]: kind === 'auto' ? undefined : kind } } }));
        } catch {
            // The menu stays as it was: nothing changed.
        }
    };

    return (
        <div className="grid gap-2">
            {presentation.render === 'pending' && (
                <p className="flex items-center gap-2 rounded-lg bg-[var(--ds-fill-ghost-hover)] px-3 py-2 text-xs text-[var(--ds-text-secondary)]" role="status" data-testid="guide-rendering">
                    <Loader2 className="size-3.5 animate-spin" />{__('The guide, its slides and its animations are being prepared.')}
                </p>
            )}
            <Steps chapters={media.chapters} current={current} onSeek={play} layouts={presentation.layouts} chosen={presentation.chosen} onLayout={layout} />
        </div>
    );
}

/**
 * A video of the company (lot 4): encrypted HLS read by hls.js, its quality
 * chosen automatically or by hand, its speed, its subtitles (the comment of
 * each step until the voice-over), and one chapter per filmed step on its bar.
 * In the thread it stays light: the video, and a button that opens its steps
 * in the canvas (retours d'essai du 10/11). Elsewhere, its steps are listed
 * under it as the chapters of a video site, and its written guide comes on demand.
 */
/** The picture on screen, small, for the thread; null when the browser does not give it. */
function stillOf(video, at) {
    try {
        const canvas = document.createElement('canvas');
        canvas.width = Math.min(960, video.videoWidth);
        canvas.height = Math.round((canvas.width * video.videoHeight) / video.videoWidth);
        canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
        const bytes = Uint8Array.from(atob(canvas.toDataURL('image/jpeg', 0.85).split(',')[1]), (c) => c.charCodeAt(0));
        return new File([bytes], `image-${at.replace(/:/g, 'm')}.jpg`, { type: 'image/jpeg' });
    } catch {
        return null;
    }
}

export function Player({ workspace, apiBase = `/api/workspaces/${workspace?.id}`, mediaId, layout = 'canvas', onSteps, startAt = 0, onTime, onMediaState = null, onOpenSteps = null, rgbExport = null, onRgbExportChange = null, onRetouch = null }) {
    const base = `${apiBase}/media/${mediaId}`;
    const [media, setMedia] = useState(null);
    const [rgbSending, setRgbSending] = useState(false);
    const [rgbReceived, setRgbReceived] = useState(null);
    const rgbTransfer = useRef(null);
    useEffect(() => () => rgbTransfer.current?.abort(), []);
    const [error, setError] = useState(null);
    const [levels, setLevels] = useState([]);
    const [level, setLevel] = useState('-1');
    const [speed, setSpeed] = useState('1');
    const [subtitles, setSubtitles] = useState(true);
    const [height, setHeight] = useState(0);
    const [naturalRatio, setNaturalRatio] = useState(null);
    const [time, setTime] = useState(0);
    const [playing, setPlaying] = useState(false);
    const [controlsAwake, setControlsAwake] = useState(true);
    const [menuPinned, setMenuPinned] = useState(false);
    const [overlayMenu, setOverlayMenu] = useState(null); // 'audio' | 'download'
    const [guide, setGuide] = useState(false);
    const [savingAudio, setSavingAudio] = useState(false);
    const video = useRef(null);
    const frame = useRef(null);
    const playerId = useId();
    const hideTimer = useRef(null);

    const wakeControls = useCallback(() => {
        setControlsAwake(true);
        clearTimeout(hideTimer.current);
        hideTimer.current = setTimeout(() => setControlsAwake(false), 2400);
    }, []);

    useEffect(() => () => clearTimeout(hideTimer.current), []);

    const load = useCallback(async () => {
        try {
            const { data } = await api('GET', base);
            setMedia(data);
            setError(null);
            return data;
        } catch (e) {
            setError(e);
            return null;
        }
    }, [base]);

    // While the video is on its way, its state is read again every few seconds.
    useEffect(() => {
        let alive = true;
        let timer;
        const tick = async () => {
            const data = await load();
            if (alive && data && WAITING.includes(data.status)) {
                timer = setTimeout(tick, 5000);
            }
        };
        tick();
        return () => {
            alive = false;
            clearTimeout(timer);
        };
    }, [load]);

    const montagePending = media?.retouch?.montage === 'pending';
    const wasMontagePending = useRef(false);
    useEffect(() => {
        if (!montagePending) {
            if (wasMontagePending.current) {
                wasMontagePending.current = false;
                toast.success('Mixage audio mis à jour.');
            }
            return undefined;
        }
        wasMontagePending.current = true;
        let alive = true;
        const timer = setInterval(async () => {
            if (!alive) {
                return;
            }
            await load();
        }, 3000);
        return () => {
            alive = false;
            clearInterval(timer);
        };
    }, [montagePending, load]);

    const changeAudioMode = useCallback(async (nextMode) => {
        if (!workspace || !mediaId || savingAudio || montagePending || media?.audio_mode === nextMode) {
            return;
        }
        setSavingAudio(true);
        try {
            const { data } = await api('PUT', `/api/workspaces/${workspace.id}/media/${mediaId}/audio-mode`, {
                audio_mode: nextMode,
            });
            setMedia(data);
            toast.info('Montage audio relancé…');
        } catch (e) {
            toast.error(humanError(e));
        } finally {
            setSavingAudio(false);
        }
    }, [workspace, mediaId, savingAudio, montagePending, media?.audio_mode]);

    const ready = media?.status === 'ready';
    const { hls, failed, retry, canRecord } = usePlayback(video, ready ? media?.master_url : null, {
        revision: media?.montage_version, startAt, setLevels,
    });
    const [captionsError, setCaptionsError] = useState(false);
    const [trackRevision, setTrackRevision] = useState(0);
    const retryTrack = useCallback(() => {
        setCaptionsError(false);
        setTrackRevision(n => n + 1);
    }, []);
    useEffect(() => { setCaptionsError(false); }, [media?.subtitles_url, media?.montage_version]);
    useEffect(() => {
        const resume = () => {
            load();
            if (captionsError) retryTrack();
        };
        window.addEventListener('online', resume);
        return () => window.removeEventListener('online', resume);
    }, [load, captionsError, retryTrack]);

    useEffect(() => {
        if (video.current) {
            video.current.playbackRate = Number(speed);
        }
    }, [speed]);

    useEffect(() => {
        if (hls.current) {
            hls.current.currentLevel = Number(level);
        }
    }, [level, levels, hls]);

    // Shown or hidden when the player opens, as the creator chose; the learner can still switch them.
    const shownAtFirst = media?.captions?.shown !== false;
    useEffect(() => setSubtitles(shownAtFirst), [shownAtFirst, media?.id]);

    useEffect(() => {
        const track = video.current?.textTracks?.[0];
        if (track) {
            track.mode = subtitles ? 'showing' : 'hidden';
        }
    }, [subtitles, ready, trackRevision, media?.subtitles_url, media?.montage_version]);

    // The size of the subtitles follows the height of the video, as when they are burned into it.
    useEffect(() => {
        const element = video.current;
        if (!ready || !element) {
            return undefined;
        }
        const watch = new ResizeObserver(() => setHeight(element.clientHeight));
        watch.observe(element);
        return () => watch.disconnect();
    }, [ready]);

    // At the top or at the bottom, cue by cue, once the file is read.
    const position = media?.captions?.position;
    useEffect(() => {
        const element = video.current;
        const track = element?.textTracks?.[0];
        if (!ready || !track) {
            return undefined;
        }
        const place = () => Array.from(track.cues || []).forEach((cue) => { cue.line = position === 'top' ? 0 : 'auto'; });
        place();
        const tag = element.querySelector('track');
        tag?.addEventListener('load', place);
        return () => tag?.removeEventListener('load', place);
    }, [ready, position, subtitles, trackRevision, media?.subtitles_url, media?.montage_version]);

    const seek = useCallback((ms) => {
        if (video.current) {
            video.current.currentTime = ms / 1000;
            video.current.play().catch(() => {});
        }
    }, []);

    const currentChapter = media?.chapters?.length
        ? (media.chapters.findLast((c) => time >= c.start_ms) || media.chapters[0])
        : null;
    const currentStep = currentChapter?.step ?? null;

    // Publish chapter & written-guide metadata to an enclosing unified Lesson Hub without re-rendering per frame.
    useEffect(() => {
        if (!onMediaState) {
            return undefined;
        }
        if (ready && media) {
            onMediaState({ mediaId, media, currentStep, seek });
        } else {
            onMediaState(null);
        }
        return () => onMediaState(null);
    }, [ready, media, mediaId, currentStep, seek, onMediaState]);

    // A step clicked in the canvas plays here, in the video of the thread or studio canvas.
    useEffect(() => {
        if (layout !== 'thread' && layout !== 'studio') {
            return undefined;
        }
        const play = (e) => {
            if (e.detail?.mediaId === mediaId && video.current) {
                if (layout === 'thread') {
                    video.current.scrollIntoView({ behavior: 'smooth', block: 'center' });
                }
                video.current.currentTime = e.detail.ms / 1000;
                video.current.play().catch(() => {});
            }
        };
        window.addEventListener(SEEK, play);
        return () => window.removeEventListener(SEEK, play);
    }, [layout, mediaId]);

    useEffect(() => {
        if (ready && startAt > 0 && video.current) {
            video.current.currentTime = startAt / 1000;
            video.current.play().catch(() => {});
        }
    }, [ready, startAt]);

    if (!media) {
        return error
            ? <PlaybackError onRetry={load} message={__('The video could not be read.')} />
            : <div className="grid h-40 place-items-center rounded-xl bg-[var(--ds-fill-ghost-hover)]"><Loader2 className="size-5 animate-spin text-[var(--ds-text-muted)]" /></div>;
    }
    if (media.status === 'failed') {
        return (
            <p className="flex items-center gap-2 rounded-xl bg-[var(--ds-fill-ghost-hover)] px-3 py-2 text-sm text-[var(--ds-danger)]" data-testid="video-failed">
                <TriangleAlert className="size-4" />{media.failure_reason || __('The video could not be prepared.')}
            </p>
        );
    }
    if (!ready) {
        return (
            <p className="flex items-center gap-2 rounded-xl bg-[var(--ds-fill-ghost-hover)] px-3 py-2 text-sm text-[var(--ds-text-secondary)]" role="status" data-testid="video-waiting">
                <Loader2 className="size-4 animate-spin" />
                {media.status === 'uploading' && !media.is_2d ? __('The video is on its way from the workstation…') : __('The video is being prepared for streaming…')}
            </p>
        );
    }

    const current = currentChapter;
    const ratio = naturalRatio || (media.width && media.height ? media.width / media.height : 16 / 9);
    const clampedRatio = Math.min(2.35, Math.max(0.5, ratio));
    const isSquare = ratio >= 0.85 && ratio <= 1.18;
    const isPortrait = ratio < 0.85;

    const inThread = layout === 'thread';
    const inStudio = layout === 'studio';
    const inLesson = layout === 'lesson';
    const captions = media.captions;
    const cueId = 'video-' + playerId.replace(/[^a-zA-Z0-9_-]/g, '');
    const showOverlay = controlsAwake || !playing || menuPinned;

    const handleStageKeyDown = (e) => {
        if (e.target.closest?.('input, textarea, [contenteditable]')) return;
        const el = video.current;
        if (!el) return;
        const k = e.key.toLowerCase();
        if (k === ' ' || k === 'k') {
            e.preventDefault();
            (el.paused ? el.play().catch(() => {}) : el.pause());
            wakeControls();
        } else if (k === 'arrowleft' || k === 'j') {
            e.preventDefault();
            el.currentTime = Math.max(0, el.currentTime - (k === 'j' ? 10 : 5));
            wakeControls();
        } else if (k === 'arrowright' || k === 'l') {
            e.preventDefault();
            el.currentTime = Math.min(el.duration || el.currentTime, el.currentTime + (k === 'l' ? 10 : 5));
            wakeControls();
        } else if (k === 'm') {
            e.preventDefault();
            el.muted = !el.muted;
            wakeControls();
        } else if (k === 'f') {
            e.preventDefault();
            (document.fullscreenElement ? document.exitFullscreen() : frame.current?.requestFullscreen?.())?.catch?.(() => {});
        } else if (k === 'c' && media.subtitles_url) {
            e.preventDefault();
            setSubtitles((on) => !on);
            wakeControls();
        }
    };

    const rgbInfo = rgbExport || media.rgb_export || null;
    const rgbReady = rgbInfo?.status === 'ready';
    const rgbBusy = rgbSending || ['queued', 'encoding'].includes(rgbInfo?.status);
    const rgbDownloading = rgbReceived !== null && rgbInfo?.size_bytes > 0 && rgbReceived < rgbInfo.size_bytes;

    const prepareRgbExport = async () => {
        if (!rgbInfo || rgbBusy) return;
        setRgbSending(true);
        try {
            const { data } = await api('POST', `${base}/film/rgb`, {});
            if (data?.rgb_export) {
                setMedia((m) => (m ? { ...m, rgb_export: data.rgb_export } : m));
                onRgbExportChange?.(data.rgb_export);
            }
            toast.message(__('Preparing the RGB copy. You can leave this page and return later.'));
        } catch (err) {
            toast.error(humanError(err) || __('Could not prepare the copy. Try again.'));
        } finally {
            setRgbSending(false);
        }
    };

    const downloadRgbExport = async () => {
        if (!rgbInfo?.url || rgbTransfer.current) return;
        const large = rgbInfo.size_bytes > 96 * 1024 * 1024;
        if (large && !window.showSaveFilePicker) {
            const a = document.createElement('a');
            a.href = rgbInfo.url;
            a.download = 'film-rvb.webm';
            a.click();
            return;
        }
        const controller = new AbortController();
        rgbTransfer.current = controller;
        setRgbReceived(0);
        let writer;
        try {
            if (large) {
                const handle = await window.showSaveFilePicker({ suggestedName: 'film-rvb.webm' });
                writer = await handle.createWritable();
            }
            const blob = await receiveFilm(rgbInfo.url, rgbInfo.size_bytes, {
                signal: controller.signal,
                onProgress: setRgbReceived,
                write: writer ? (chunk) => writer.write(chunk) : null,
            });
            if (writer) {
                await writer.close();
            } else {
                const link = document.createElement('a');
                link.download = 'film-rvb.webm';
                link.href = URL.createObjectURL(blob);
                link.click();
                setTimeout(() => URL.revokeObjectURL(link.href), 60000);
            }
        } catch (failure) {
            await writer?.abort().catch(() => {});
            if (failure?.name !== 'AbortError') {
                toast.error(__('Transfer interrupted. Try downloading again.'));
            }
        } finally {
            rgbTransfer.current = null;
            setRgbReceived(null);
        }
    };

    // In the studio, the header of the canvas downloads: only the copy with the exact colours stays here.
    const canSwitchAudioMode = inStudio && Boolean(workspace) && Boolean(media.is_ingested) && !media.is_2d && !media.is_film;
    const saveMp4 = () => {
        const link = document.createElement('a');
        link.href = media.download_url;
        link.download = '';
        link.click();
    };
    const extraOverlayRight = (
        <>
            {canSwitchAudioMode && (
                <PlayerMenu
                    open={overlayMenu === 'audio'}
                    onClose={() => setOverlayMenu(null)}
                    label={montagePending ? 'Son de la vidéo · montage en cours' : 'Son de la vidéo'}
                    trigger={(
                        <Tooltip label={montagePending ? 'Montage audio en cours…' : 'Son de la vidéo'} side="top">
                            <button
                                type="button"
                                disabled={savingAudio}
                                aria-label="Son de la vidéo"
                                aria-haspopup="menu"
                                aria-expanded={overlayMenu === 'audio'}
                                onClick={() => setOverlayMenu((m) => (m === 'audio' ? null : 'audio'))}
                                data-testid="video-audio-mode-trigger"
                                className={cn(OVERLAY_ICON_BTN, (montagePending || savingAudio) && 'bg-white/20 text-white')}
                            >
                                {montagePending || savingAudio ? <Loader2 className="animate-spin" /> : <Headphones />}
                            </button>
                        </Tooltip>
                    )}
                >
                    {AUDIO_MODES.map((opt) => (
                        <PlayerMenuItem
                            key={opt.value}
                            active={media.audio_mode === opt.value}
                            disabled={savingAudio || montagePending}
                            hint={opt.hint}
                            testId={`video-audio-mode-${opt.value}`}
                            onClick={() => { setOverlayMenu(null); changeAudioMode(opt.value); }}
                        >
                            {opt.label}
                        </PlayerMenuItem>
                    ))}
                </PlayerMenu>
            )}
            {inThread && onSteps && media.chapters.length > 0 && (
                <Tooltip label={__('Steps')} side="top">
                    <button
                        type="button"
                        onClick={onSteps}
                        className={OVERLAY_ICON_BTN}
                        aria-label={__('Steps')}
                        data-testid="video-open-steps"
                    >
                        <ListVideo />
                    </button>
                </Tooltip>
            )}
            {!inThread && !inLesson && media.guide && (
                <Tooltip label={__('Written guide')} side="top">
                    <button
                        type="button"
                        aria-pressed={guide}
                        onClick={() => setGuide((on) => !on)}
                        aria-label={__('Written guide')}
                        className={cn(OVERLAY_ICON_BTN, guide && 'bg-white/20 text-white')}
                    >
                        <BookOpen />
                    </button>
                </Tooltip>
            )}
            {media.download_url && (rgbInfo ? (
                <PlayerMenu
                    open={overlayMenu === 'download'}
                    onClose={() => setOverlayMenu(null)}
                    label={inStudio ? __('Exact Brand Kit colors') : __('Download')}
                    trigger={(
                        <Tooltip label={inStudio ? __('Exact Brand Kit colors') : __('Download')} side="top">
                            <button
                                type="button"
                                aria-label={inStudio ? __('Exact Brand Kit colors') : __('Download')}
                                aria-haspopup="menu"
                                aria-expanded={overlayMenu === 'download'}
                                onClick={() => setOverlayMenu((m) => (m === 'download' ? null : 'download'))}
                                data-testid="video-download-menu"
                                className={cn(OVERLAY_ICON_BTN, (rgbBusy || rgbDownloading) && 'bg-white/20 text-white')}
                            >
                                {rgbBusy || rgbDownloading ? <Loader2 className="animate-spin" /> : inStudio ? <Palette /> : <Download />}
                            </button>
                        </Tooltip>
                    )}
                >
                    {!inStudio && (
                        <PlayerMenuItem hint={__('Standard format')} testId="video-download-mp4" onClick={() => { setOverlayMenu(null); saveMp4(); }}>MP4</PlayerMenuItem>
                    )}
                    <PlayerMenuItem
                        disabled={rgbBusy || rgbDownloading}
                        hint={rgbReady ? __('Exact Brand Kit colors') : __('Prepare RGB copy')}
                        testId="video-download-webm"
                        onClick={() => (rgbReady ? downloadRgbExport() : prepareRgbExport())}
                    >
                        {rgbDownloading
                            ? __('Receiving file · :percent%', { percent: Math.floor((100 * rgbReceived) / rgbInfo.size_bytes) })
                            : rgbBusy
                                ? __('Preparing…')
                                : rgbReady
                                    ? __('Download WebM · :size MB', { size: Math.ceil(rgbInfo.size_bytes / 1000000) })
                                    : __('WebM (exact Brand Kit colors)')}
                    </PlayerMenuItem>
                </PlayerMenu>
            ) : !inStudio && (
                <Tooltip label={__('Download')} side="top">
                    <a
                        href={media.download_url}
                        download
                        className={OVERLAY_ICON_BTN}
                        aria-label={__('Download')}
                        data-testid="video-download-mp4"
                    >
                        <Download />
                    </a>
                </Tooltip>
            ))}
        </>
    );

    const screen = (
        <div className="grid min-w-0 grid-cols-[minmax(0,1fr)] content-start gap-2.5">
            <div
                ref={frame}
                tabIndex={0}
                data-controls={showOverlay || overlayMenu ? 'open' : 'closed'}
                onMouseMove={wakeControls}
                onMouseEnter={wakeControls}
                onMouseLeave={() => { if (playing && !menuPinned) setControlsAwake(false); }}
                onKeyDown={handleStageKeyDown}
                className={cn(
                    'video-stage relative overflow-hidden rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ds-brand)]',
                    isSquare && (inStudio ? 'mx-auto w-full max-w-[min(560px,100%)]' : 'mx-auto w-full max-w-[540px]'),
                    isPortrait && (inStudio ? 'mx-auto w-full max-w-[min(340px,100%)]' : 'mx-auto w-full max-w-[360px]'),
                )}
            >
                {captions && (
                    <style>{`#${cueId}::cue { font-size: ${Math.max(12, Math.round((captions.size_px * (height || 360)) / 1220))}px; color: ${captions.color}; `
                        + `background: ${PLATES[captions.plate] || PLATES.dark}; text-shadow: ${captions.plate === 'none' ? '0 1px 3px rgba(0, 0, 0, 0.9)' : '0 1px 2px rgba(0, 0, 0, 0.5)'}; }`}</style>
                )}

                {/* A single step already has a label below the video. Keep short recordings unobstructed. */}
                {!inThread && current && media.chapters.length > 1 && (
                    <div
                        className={cn(
                            'pointer-events-none absolute inset-x-3 top-3 z-20 flex items-start justify-between transition-opacity duration-200',
                            showOverlay ? 'opacity-100' : 'opacity-0',
                        )}
                    >
                        {inLesson && onOpenSteps ? (
                            <Tooltip label={stepTitle(current.title)} side="bottom">
                                <button
                                    type="button"
                                    onClick={(e) => { e.stopPropagation(); onOpenSteps(); }}
                                    className="pointer-events-auto inline-flex max-w-[85%] items-center gap-2 rounded-full border border-white/15 bg-black/50 px-3 py-1 text-left text-xs text-white/95 backdrop-blur-md transition-colors hover:bg-black/70"
                                    data-testid="video-current-step"
                                >
                                    <span className="shrink-0 font-semibold tabular-nums text-emerald-300">{clock(current.start_ms)}</span>
                                    <span className="truncate">{stepTitle(current.title)}</span>
                                </button>
                            </Tooltip>
                        ) : (
                            <span
                                className="inline-flex max-w-[85%] items-center gap-2 rounded-full border border-white/15 bg-black/50 px-3 py-1 text-xs text-white/95 backdrop-blur-md"
                                data-testid="video-current-step"
                            >
                                <span className="shrink-0 font-semibold tabular-nums text-emerald-300">{clock(current.start_ms)}</span>
                                <span className="truncate">{stepTitle(current.title)}</span>
                            </span>
                        )}
                    </div>
                )}

                <video
                    id={cueId}
                    ref={video}
                    playsInline
                    poster={media.poster_url || undefined}
                    style={{ aspectRatio: String(clampedRatio) }}
                    className={cn(
                        'block w-full max-w-full cursor-pointer bg-[var(--ds-surface-1)] object-contain',
                        inStudio && 'max-h-[min(62vh,560px)]',
                    )}
                    onClick={(e) => {
                        (e.currentTarget.paused ? e.currentTarget.play().catch(() => {}) : e.currentTarget.pause());
                        wakeControls();
                    }}
                    onDoubleClick={() => (document.fullscreenElement ? document.exitFullscreen() : frame.current?.requestFullscreen?.())?.catch?.(() => {})}
                    onPlay={() => { setPlaying(true); wakeControls(); }}
                    onPause={(e) => { setPlaying(false); setControlsAwake(true); if (canRecord(e.currentTarget)) onTime?.(e.currentTarget.currentTime * 1000, true); }}
                    onEnded={() => { setPlaying(false); setControlsAwake(true); }}
                    onLoadedMetadata={(e) => {
                        if (e.currentTarget.videoWidth > 0 && e.currentTarget.videoHeight > 0) {
                            setNaturalRatio(e.currentTarget.videoWidth / e.currentTarget.videoHeight);
                        }
                    }}
                    onTimeUpdate={(e) => {
                        if (!canRecord(e.currentTarget)) return;
                        const ms = e.currentTarget.currentTime * 1000;
                        setTime(ms);
                        onTime?.(ms);
                        window.dispatchEvent(new CustomEvent(TIME, { detail: { mediaId, ms } }));
                    }}
                >
                    {media.subtitles_url && (
                        <track
                            key={[media.subtitles_url, media.montage_version, trackRevision].join('-')}
                            kind="subtitles"
                            src={media.subtitles_url}
                            srcLang="fr"
                            label={__('Comments of the steps')}
                            onError={() => setCaptionsError(true)}
                            onLoad={() => setCaptionsError(false)}
                            default
                        />
                    )}
                </video>

                <MediaControls
                    media={video}
                    frame={frame}
                    chapters={media.chapters}
                    visible={showOverlay || Boolean(overlayMenu)}
                    onMenuOpenChange={setMenuPinned}
                    speed={speed}
                    onSpeedChange={setSpeed}
                    speeds={SPEEDS}
                    levels={levels}
                    level={level}
                    onLevelChange={setLevel}
                    hasSubtitles={Boolean(media.subtitles_url)}
                    subtitles={subtitles && !captionsError}
                    onToggleSubtitles={() => {
                        if (captionsError) {
                            setSubtitles(true);
                            retryTrack();
                        } else setSubtitles((on) => !on);
                    }}
                    extraRight={extraOverlayRight}
                />
            </div>

            {failed && <PlaybackError onRetry={retry} />}
            {!failed && captionsError && subtitles && <PlaybackError onRetry={retryTrack} message={__('Subtitles could not be loaded.')} />}
            {!inThread && !inLesson && guide && media.guide && <Guide media={media} onSeek={seek} />}
        </div>
    );

    if (inThread || inLesson) {
        return <div data-testid="video-player">{screen}</div>;
    }
    // Elsewhere: the video at full width, its steps under it as chapters.
    return (
        // min-w-0: the width of the column, not of the video, whatever its height of the moment.
        <div className="grid min-w-0 gap-2" data-testid="video-player">
            {screen}
            {onRetouch && !failed && (
                <div className="flex justify-end">
                    <Button variant="outline" size="sm" onClick={() => { video.current?.pause(); onRetouch({ at: clock(time), file: stillOf(video.current, clock(time)) }); }} data-testid="video-retouch">
                        <MessageSquare stroke={1.5} />Retoucher ici, à {clock(time)}
                    </Button>
                </div>
            )}
            {media.chapters.length > 0 && <Chapters chapters={media.chapters} current={current} onSeek={seek} />}
        </div>
    );
}
