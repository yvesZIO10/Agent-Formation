import { useEffect, useRef, useState } from 'react';
import { IconBadgeCc as Captions, IconCheck as Check, IconMaximize as Maximize, IconMinimize as Minimize, IconPlayerPause as Pause, IconPictureInPicture as PictureInPicture2, IconPlayerPlay as Play, IconRotate as RotateCcw, IconAdjustmentsHorizontal as Settings2, IconVolume2 as Volume1, IconVolume as Volume2, IconVolumeOff as VolumeX } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { cn } from '../lib';
import { ClickOutsidePopover, MenuPanel, MenuRowItem } from '../components/ui/Overlays';
import { Tooltip } from '../ui/tooltip';

const clock = (s) => {
    const t = Math.max(0, Math.floor(s || 0));
    const h = Math.floor(t / 3600);
    const m = Math.floor((t % 3600) / 60);
    const sec = t % 60;
    return h > 0
        ? `${h}:${String(m).padStart(2, '0')}:${String(sec).padStart(2, '0')}`
        : `${m}:${String(sec).padStart(2, '0')}`;
};

const stepLabel = (title) => (title || '').replace(/^Étape \d+ · /u, '');

/** Reads playback, buffering, volume, fullscreen and PiP state from a video/audio element. */
function useMedia(media, frame) {
    const [state, setState] = useState({
        playing: false,
        ended: false,
        time: 0,
        duration: 0,
        buffered: 0,
        volume: 1,
        muted: false,
        full: false,
        pip: false,
    });
    useEffect(() => {
        const el = media.current;
        if (!el) return undefined;
        const readBuffered = () => {
            try {
                const { buffered, currentTime } = el;
                for (let i = buffered.length - 1; i >= 0; i -= 1) {
                    if (buffered.start(i) <= currentTime + 0.5) {
                        return buffered.end(i);
                    }
                }
                return buffered.length > 0 ? buffered.end(buffered.length - 1) : 0;
            } catch {
                return 0;
            }
        };
        const read = () => setState({
            playing: !el.paused && !el.ended,
            ended: Boolean(el.ended),
            time: el.currentTime || 0,
            duration: Number.isFinite(el.duration) ? el.duration : 0,
            buffered: readBuffered(),
            volume: el.muted ? 0 : (el.volume ?? 1),
            muted: Boolean(el.muted || el.volume === 0),
            full: Boolean(frame?.current) && document.fullscreenElement === frame.current,
            pip: Boolean(document.pictureInPictureElement && document.pictureInPictureElement === el),
        });
        const events = [
            'play', 'pause', 'ended', 'timeupdate', 'durationchange', 'loadedmetadata',
            'volumechange', 'progress', 'enterpictureinpicture', 'leavepictureinpicture',
        ];
        events.forEach((e) => el.addEventListener(e, read));
        document.addEventListener('fullscreenchange', read);
        read();
        return () => {
            events.forEach((e) => el.removeEventListener(e, read));
            document.removeEventListener('fullscreenchange', read);
        };
    }, [media, frame]);
    return state;
}

const DARK_BTN = 'relative inline-flex size-8 shrink-0 items-center justify-center rounded-lg text-white/90 transition-colors duration-150 hover:bg-white/15 hover:text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white/70 [&_svg]:size-[17px]';
const LIGHT_BTN = 'inline-flex size-8 shrink-0 items-center justify-center rounded-lg text-label-1 transition-colors duration-150 hover:bg-fill-2 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring [&_svg]:size-4';

/** Adaptive fixed-portal menu rendered inside document.fullscreenElement || document.body (zero position: absolute). */
function OverlayMenuPopover({ open, onClose, label, trigger, children }) {
    return (
        <ClickOutsidePopover
            open={open}
            onClose={onClose}
            side="top"
            align="end"
            offset={8}
            popover={(
                <MenuPanel minWidth={148} aria-label={label} onClick={(e) => e.stopPropagation()}>
                    <div className="px-2.5 py-1 text-[11px] font-medium text-[var(--ds-text-muted)]">{label}</div>
                    {children}
                </MenuPanel>
            )}
        >
            {trigger}
        </ClickOutsidePopover>
    );
}

function OverlayMenuItem({ active, onClick, children }) {
    return (
        <MenuRowItem
            label={children}
            rightIcon={active ? 'check' : undefined}
            onPress={onClick}
        />
    );
}

/**
 * Modern media controls: floating glassmorphic overlay for video (auto-hide, chapter hover preview,
 * expandable volume slider, integrated subtitles/speed/quality/PiP/fullscreen) and sleek inline bar for audio.
 */
export function MediaControls({
    media,
    frame = null,
    chapters = [],
    marks = [],
    tone = 'dark',
    visible = true,
    onMenuOpenChange = null,
    speed = null,
    onSpeedChange = null,
    speeds = ['0.5', '0.75', '1', '1.25', '1.5', '2'],
    levels = [],
    level = '-1',
    onLevelChange = null,
    hasSubtitles = false,
    subtitles = false,
    onToggleSubtitles = null,
    extraRight = null,
    className,
}) {
    const { playing, ended, time, duration, buffered, volume, muted, full, pip } = useMedia(media, frame);
    const [menu, setMenu] = useState(null); // 'speed' | 'quality' | null
    const [hover, setHover] = useState(null); // { pct, sec, title }
    const [dragging, setDragging] = useState(false);
    const barRef = useRef(null);

    useEffect(() => {
        onMenuOpenChange?.(Boolean(menu) || dragging);
    }, [menu, dragging, onMenuOpenChange]);

    useEffect(() => {
        if (!menu) return undefined;
        const close = (e) => {
            if (!barRef.current?.contains(e.target)) {
                setMenu(null);
            }
        };
        const onEsc = (e) => {
            if (e.key === 'Escape') {
                setMenu(null);
            }
        };
        document.addEventListener('pointerdown', close);
        window.addEventListener('keydown', onEsc);
        return () => {
            document.removeEventListener('pointerdown', close);
            window.removeEventListener('keydown', onEsc);
        };
    }, [menu]);

    const el = () => media.current;
    const toggle = (e) => {
        e?.stopPropagation?.();
        const node = el();
        if (!node) return;
        if (node.ended) {
            node.currentTime = 0;
            node.play().catch(() => {});
        } else if (node.paused) {
            node.play().catch(() => {});
        } else {
            node.pause();
        }
    };
    const go = (s) => {
        if (el() && duration) el().currentTime = Math.min(duration, Math.max(0, s));
    };
    const ratioFromEvent = (e) => {
        const box = e.currentTarget.getBoundingClientRect();
        return Math.min(1, Math.max(0, (e.clientX - box.left) / box.width));
    };
    const chapterAt = (sec) => {
        if (!chapters?.length) return null;
        const ms = sec * 1000;
        const found = chapters.findLast((c) => ms >= c.start_ms) || chapters[0];
        return found ? stepLabel(found.title) : null;
    };
    const updateHover = (e) => {
        if (!duration) return;
        const r = ratioFromEvent(e);
        const sec = r * duration;
        setHover({ pct: r * 100, sec, title: chapterAt(sec) });
    };
    const keys = (e) => {
        const step = { ArrowLeft: -5, ArrowRight: 5, PageDown: -30, PageUp: 30 }[e.key];
        if (step) {
            e.preventDefault();
            go(time + step);
        } else if (e.key === 'Home' || e.key === 'End') {
            e.preventDefault();
            go(e.key === 'Home' ? 0 : duration);
        }
    };
    const toggleMute = () => {
        const node = el();
        if (!node) return;
        if (node.muted || node.volume === 0) {
            node.muted = false;
            if (node.volume === 0) node.volume = 0.8;
        } else {
            node.muted = true;
        }
    };
    const setVol = (v) => {
        const node = el();
        if (!node) return;
        const next = Math.min(1, Math.max(0, v));
        node.volume = next;
        node.muted = next === 0;
    };
    const toggleScreen = () => (document.fullscreenElement ? document.exitFullscreen() : frame?.current?.requestFullscreen?.())?.catch?.(() => {});
    const togglePip = () => {
        const node = el();
        if (!node) return;
        (document.pictureInPictureElement ? document.exitPictureInPicture() : node.requestPictureInPicture?.())?.catch?.(() => {});
    };

    const share = duration ? Math.min(100, (100 * time) / duration) : 0;
    const bufferedShare = duration ? Math.min(100, (100 * buffered) / duration) : 0;
    const chapterMarks = chapters?.length > 1
        ? chapters.slice(1).map((c) => c.start_ms / 1000)
        : marks;
    const VolumeIcon = muted ? VolumeX : volume < 0.5 ? Volume1 : Volume2;
    const canPip = Boolean(frame && typeof document !== 'undefined' && document.pictureInPictureEnabled);

    // Sleek inline bar for audio lessons (`tone="light"`).
    if (tone === 'light') {
        return (
            <div
                className={cn('flex items-center gap-2 rounded-xl border border-stroke bg-surface px-2.5 py-2 text-xs tabular-nums text-label-1 shadow-xs', className)}
                data-testid="media-controls"
            >
                <button type="button" className={LIGHT_BTN} onClick={toggle} aria-label={playing ? __('Pause') : __('Play')}>
                    {playing ? <Pause className="fill-current" /> : <Play className="translate-x-px fill-current" />}
                </button>
                <span className="shrink-0 font-medium text-label-1">{clock(time)}</span>
                <div
                    role="slider"
                    tabIndex={0}
                    aria-label={__('Position')}
                    aria-valuemin={0}
                    aria-valuemax={Math.round(duration)}
                    aria-valuenow={Math.round(time)}
                    aria-valuetext={`${clock(time)} / ${clock(duration)}`}
                    className="group/scrub relative flex h-6 min-w-0 flex-1 cursor-pointer items-center focus-visible:outline-none"
                    onPointerDown={(e) => {
                        e.currentTarget.setPointerCapture(e.pointerId);
                        setDragging(true);
                        go(ratioFromEvent(e) * duration);
                    }}
                    onPointerMove={(e) => e.buttons === 1 && go(ratioFromEvent(e) * duration)}
                    onPointerUp={() => setDragging(false)}
                    onKeyDown={keys}
                >
                    <div className="relative h-1.5 w-full overflow-hidden rounded-full bg-fill-2 group-focus-visible/scrub:ring-2 group-focus-visible/scrub:ring-ring">
                        <span className="absolute inset-y-0 left-0 rounded-full bg-fill-3" style={{ width: `${bufferedShare}%` }} />
                        <span className="absolute inset-y-0 left-0 rounded-full bg-primary" style={{ width: `${share}%` }} />
                    </div>
                    <span
                        className="absolute top-1/2 size-3 -translate-x-1/2 -translate-y-1/2 rounded-full bg-primary shadow ring-2 ring-surface transition-transform duration-150 group-hover/scrub:scale-110"
                        style={{ left: `${share}%` }}
                    />
                </div>
                <span className="shrink-0 text-label-3">{clock(duration)}</span>
                <button type="button" className={LIGHT_BTN} onClick={toggleMute} aria-label={muted ? __('Turn the sound on') : __('Mute')}>
                    <VolumeIcon />
                </button>
            </div>
        );
    }

    const showBar = visible || !playing || Boolean(menu) || dragging;
    const activeLevel = levels.find((l) => l.value === level);

    return (
        <>
            {/* Center glassmorphic Play / Replay trigger when paused. */}
            {!playing && (
                <div className="pointer-events-none absolute inset-0 z-10 flex items-center justify-center">
                    <button
                        type="button"
                        onClick={toggle}
                        aria-label={ended ? __('Play') : __('Play')}
                        className="pointer-events-auto inline-flex size-14 items-center justify-center rounded-full bg-black/50 text-white shadow-[0_8px_30px_rgba(0,0,0,0.35)] ring-1 ring-white/25 backdrop-blur-md transition-all duration-200 hover:scale-105 hover:bg-primary hover:ring-primary/50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white"
                    >
                        {ended
                            ? <RotateCcw className="size-6" />
                            : <Play className="size-6 translate-x-0.5 fill-current" />}
                    </button>
                </div>
            )}

            {/* Floating cinema overlay bar at the bottom of the video. */}
            <div
                ref={barRef}
                data-testid="media-controls"
                onClick={(e) => e.stopPropagation()}
                className={cn(
                    'absolute inset-x-0 bottom-0 z-20 bg-gradient-to-t from-black/85 via-black/45 to-transparent px-3.5 pb-2.5 pt-10 text-white transition-opacity duration-200',
                    showBar ? 'opacity-100' : 'pointer-events-none opacity-0',
                    className,
                )}
            >
                {/* Row 1: Interactive chapter scrubber with floating hover tooltip */}
                <div
                    role="slider"
                    tabIndex={0}
                    aria-label={__('Position')}
                    aria-valuemin={0}
                    aria-valuemax={Math.round(duration)}
                    aria-valuenow={Math.round(time)}
                    aria-valuetext={`${clock(time)} / ${clock(duration)}`}
                    className="group/scrub relative mb-1.5 flex h-5 w-full cursor-pointer items-center focus-visible:outline-none"
                    onPointerEnter={updateHover}
                    onPointerLeave={() => !dragging && setHover(null)}
                    onPointerDown={(e) => {
                        e.currentTarget.setPointerCapture(e.pointerId);
                        setDragging(true);
                        const r = ratioFromEvent(e);
                        go(r * duration);
                        updateHover(e);
                    }}
                    onPointerMove={(e) => {
                        updateHover(e);
                        if (e.buttons === 1) {
                            go(ratioFromEvent(e) * duration);
                        }
                    }}
                    onPointerUp={() => setDragging(false)}
                    onKeyDown={keys}
                >
                    {hover && duration > 0 && (
                        <div
                            className="pointer-events-none absolute bottom-6 z-30 flex max-w-[260px] -translate-x-1/2 items-center gap-1.5 rounded-lg border border-white/15 bg-neutral-950/90 px-2.5 py-1 text-[11px] leading-tight text-white shadow-xl backdrop-blur-md"
                            style={{ left: `${Math.min(88, Math.max(12, hover.pct))}%` }}
                        >
                            <span className="shrink-0 font-semibold tabular-nums text-white">{clock(hover.sec)}</span>
                            {hover.title && <span className="truncate text-white/75">{hover.title}</span>}
                        </div>
                    )}
                    <div className={cn(
                        'relative w-full overflow-hidden rounded-full bg-white/25 transition-[height] duration-150 group-focus-visible/scrub:ring-2 group-focus-visible/scrub:ring-white/80',
                        dragging ? 'h-1.5' : 'h-1 group-hover/scrub:h-1.5',
                    )}>
                        <span className="absolute inset-y-0 left-0 bg-white/35 transition-[width] duration-200" style={{ width: `${bufferedShare}%` }} />
                        {hover && (
                            <span className="absolute inset-y-0 left-0 bg-white/25" style={{ width: `${hover.pct}%` }} />
                        )}
                        <span className="absolute inset-y-0 left-0 bg-primary" style={{ width: `${share}%` }} />
                        {duration > 0 && chapterMarks.map((s) => (
                            <span
                                key={s}
                                className="absolute inset-y-0 w-[2px] -translate-x-1/2 bg-black/80"
                                style={{ left: `${(100 * s) / duration}%` }}
                            />
                        ))}
                    </div>
                    <span
                        className={cn(
                            'pointer-events-none absolute top-1/2 size-3.5 -translate-x-1/2 -translate-y-1/2 rounded-full bg-white shadow-md ring-2 ring-primary transition-transform duration-150',
                            dragging ? 'scale-100' : 'scale-0 group-hover/scrub:scale-100 group-focus-visible/scrub:scale-100',
                        )}
                        style={{ left: `${share}%` }}
                    />
                </div>

                {/* Row 2: Unified crisp playback + settings controls */}
                <div className="flex items-center justify-between gap-2" data-testid="video-controls">
                    <div className="flex min-w-0 items-center gap-1">
                        <Tooltip label={playing ? __('Pause') : __('Play')} side="top">
                            <button type="button" className={DARK_BTN} onClick={toggle} aria-label={playing ? __('Pause') : __('Play')}>
                                {playing
                                    ? <Pause className="fill-current" />
                                    : <Play className="translate-x-px fill-current" />}
                            </button>
                        </Tooltip>

                        {/* Volume button + sleek hover slider */}
                        <div className="group/vol flex items-center">
                            <Tooltip label={muted ? __('Turn the sound on') : __('Mute')} side="top">
                                <button type="button" className={DARK_BTN} onClick={toggleMute} aria-label={muted ? __('Turn the sound on') : __('Mute')}>
                                    <VolumeIcon />
                                </button>
                            </Tooltip>
                            <div className="flex w-0 items-center overflow-hidden opacity-0 transition-all duration-200 group-hover/vol:w-16 group-hover/vol:pr-1 group-hover/vol:opacity-100 focus-within:w-16 focus-within:pr-1 focus-within:opacity-100">
                                <input
                                    type="range"
                                    min={0}
                                    max={1}
                                    step={0.05}
                                    value={muted ? 0 : volume}
                                    aria-label={__('Volume')}
                                    onChange={(e) => setVol(Number(e.target.value))}
                                    className="h-1 w-full cursor-pointer accent-primary"
                                />
                            </div>
                        </div>

                        <span className="shrink-0 select-none whitespace-nowrap px-1.5 text-xs font-medium tabular-nums text-white/95">
                            {clock(time)}
                            <span className="text-white/50"> / {clock(duration)}</span>
                        </span>
                    </div>

                    <div className="flex shrink-0 items-center gap-0.5">
                        {hasSubtitles && onToggleSubtitles && (
                            <Tooltip label={__('Subtitles')} side="top">
                                <button
                                    type="button"
                                    aria-pressed={subtitles}
                                    aria-label={__('Subtitles')}
                                    onClick={onToggleSubtitles}
                                    className={DARK_BTN}
                                >
                                    <Captions className={cn(!subtitles && 'opacity-65')} />
                                    {subtitles && (
                                        <span className="absolute bottom-1 left-1/2 h-[2px] w-4 -translate-x-1/2 rounded-full bg-primary" />
                                    )}
                                </button>
                            </Tooltip>
                        )}

                        {onSpeedChange && speed !== null && (
                            <OverlayMenuPopover
                                open={menu === 'speed'}
                                onClose={() => setMenu(null)}
                                label={__('Speed')}
                                trigger={(
                                    <Tooltip label={menu === 'speed' ? null : __('Speed')} side="top">
                                        <button
                                            type="button"
                                            onClick={() => setMenu((m) => (m === 'speed' ? null : 'speed'))}
                                            aria-haspopup="menu"
                                            aria-expanded={menu === 'speed'}
                                            aria-label={`${__('Speed')} : ${speed.replace('.', ',')}×`}
                                            className={cn(
                                                'inline-flex h-8 shrink-0 items-center justify-center rounded-lg px-2 text-xs font-semibold tabular-nums text-white/90 transition-colors duration-150 hover:bg-white/15 hover:text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white/70',
                                                menu === 'speed' && 'bg-white/15 text-white',
                                            )}
                                        >
                                            {`${speed.replace('.', ',')}×`}
                                        </button>
                                    </Tooltip>
                                )}
                            >
                                {speeds.map((s) => (
                                    <OverlayMenuItem
                                        key={s}
                                        active={speed === s}
                                        onClick={() => { onSpeedChange(s); setMenu(null); }}
                                    >
                                        {s === '1' ? '1× (Normal)' : `${s.replace('.', ',')}×`}
                                    </OverlayMenuItem>
                                ))}
                            </OverlayMenuPopover>
                        )}

                        {levels.length > 1 && onLevelChange && (
                            <OverlayMenuPopover
                                open={menu === 'quality'}
                                onClose={() => setMenu(null)}
                                label={__('Quality')}
                                trigger={(
                                    <Tooltip label={menu === 'quality' ? null : __('Quality')} side="top">
                                        <button
                                            type="button"
                                            onClick={() => setMenu((m) => (m === 'quality' ? null : 'quality'))}
                                            aria-haspopup="menu"
                                            aria-expanded={menu === 'quality'}
                                            aria-label={`${__('Quality')} : ${activeLevel ? activeLevel.label : __('Auto')}`}
                                            className={cn(
                                                'inline-flex h-8 shrink-0 items-center gap-1 rounded-lg px-2 text-xs font-medium text-white/90 transition-colors duration-150 hover:bg-white/15 hover:text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white/70 [&_svg]:size-3.5',
                                                menu === 'quality' && 'bg-white/15 text-white',
                                            )}
                                        >
                                            <Settings2 />
                                            <span className="hidden tabular-nums sm:inline">{activeLevel ? activeLevel.label : __('Auto')}</span>
                                        </button>
                                    </Tooltip>
                                )}
                            >
                                <OverlayMenuItem
                                    active={level === '-1'}
                                    onClick={() => { onLevelChange('-1'); setMenu(null); }}
                                >
                                    {__('Automatic')}
                                </OverlayMenuItem>
                                {levels.slice().reverse().map((opt) => (
                                    <OverlayMenuItem
                                        key={opt.value}
                                        active={level === opt.value}
                                        onClick={() => { onLevelChange(opt.value); setMenu(null); }}
                                    >
                                        {opt.label}
                                    </OverlayMenuItem>
                                ))}
                            </OverlayMenuPopover>
                        )}

                        {extraRight}

                        {canPip && (
                            <Tooltip label={__('Picture-in-Picture')} side="top">
                                <button
                                    type="button"
                                    className={DARK_BTN}
                                    onClick={togglePip}
                                    aria-pressed={pip}
                                    aria-label={__('Picture-in-Picture')}
                                >
                                    <PictureInPicture2 />
                                </button>
                            </Tooltip>
                        )}

                        {frame && (
                            <Tooltip label={full ? __('Leave full screen') : __('Full screen')} side="top">
                                <button
                                    type="button"
                                    className={DARK_BTN}
                                    onClick={toggleScreen}
                                    aria-label={full ? __('Leave full screen') : __('Full screen')}
                                >
                                    {full ? <Minimize /> : <Maximize />}
                                </button>
                            </Tooltip>
                        )}
                    </div>
                </div>
            </div>
        </>
    );
}
