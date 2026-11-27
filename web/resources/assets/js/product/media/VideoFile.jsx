import { useCallback, useEffect, useRef, useState } from 'react';
import { __ } from '../../base/translate';
import { cn } from '../lib';
import { MediaControls } from './Controls';

/** The links of the segments last five minutes: the playlists are read again before. */
const RELOAD_MS = 4 * 60 * 1000;

/**
 * A video a creator sent for a course (lot 6), once prepared: encrypted HLS
 * read by hls.js, with the same sleek overlay controls, auto-hide bar and natural aspect ratio.
 */
export function VideoFile({ master, poster, className, startAt = 0, onTime }) {
    const video = useRef(null);
    const frame = useRef(null);
    const hideTimer = useRef(null);
    const [failed, setFailed] = useState(false);
    const [playing, setPlaying] = useState(false);
    const [controlsAwake, setControlsAwake] = useState(true);
    const [menuPinned, setMenuPinned] = useState(false);
    const [speed, setSpeed] = useState('1');
    const [naturalRatio, setNaturalRatio] = useState(null);

    const wakeControls = useCallback(() => {
        setControlsAwake(true);
        clearTimeout(hideTimer.current);
        hideTimer.current = setTimeout(() => setControlsAwake(false), 2400);
    }, []);

    useEffect(() => () => clearTimeout(hideTimer.current), []);

    useEffect(() => {
        if (video.current) {
            video.current.playbackRate = Number(speed);
        }
    }, [speed]);

    useEffect(() => {
        const element = video.current;
        if (!element || !master) {
            return undefined;
        }
        let alive = true;
        let player = null;
        let reload;
        (async () => {
            const { default: Hls } = await import('hls.js');
            if (!alive) {
                return;
            }
            if (Hls.isSupported()) {
                player = new Hls({ enableWorker: true });
                player.on(Hls.Events.ERROR, (_, d) => d.fatal && setFailed(true));
                player.loadSource(master);
                player.attachMedia(element);
                reload = setInterval(() => player.loadSource(master), RELOAD_MS);
            } else if (element.canPlayType('application/vnd.apple.mpegurl')) {
                element.src = master;
            }
        })();
        return () => {
            alive = false;
            clearInterval(reload);
            player?.destroy();
        };
    }, [master]);

    if (failed) {
        return <p className="rounded-xl bg-fill-1 px-4 py-8 text-center text-sm text-muted-foreground">{__('This video cannot be played right now.')}</p>;
    }

    const showOverlay = controlsAwake || !playing || menuPinned;
    const clampedRatio = naturalRatio ? Math.min(2.35, Math.max(0.5, naturalRatio)) : 16 / 9;

    // eslint-disable-next-line jsx-a11y/media-has-caption -- a video sent by the creator comes without subtitles
    return (
        <div
            ref={frame}
            data-controls={showOverlay ? 'open' : 'closed'}
            onMouseMove={wakeControls}
            onMouseEnter={wakeControls}
            onMouseLeave={() => { if (playing && !menuPinned) setControlsAwake(false); }}
            className={cn(
                'video-stage relative w-full min-w-0 max-w-full overflow-hidden rounded-2xl bg-neutral-950 shadow-[0_8px_30px_rgba(0,0,0,0.08)] ring-1 ring-black/10 dark:ring-white/10',
                className,
            )}
        >
            <video
                ref={video}
                playsInline
                poster={poster ?? undefined}
                style={{ aspectRatio: String(clampedRatio) }}
                className="block w-full min-w-0 cursor-pointer bg-neutral-950 object-contain"
                onClick={(e) => {
                    (e.currentTarget.paused ? e.currentTarget.play().catch(() => {}) : e.currentTarget.pause());
                    wakeControls();
                }}
                onDoubleClick={() => (document.fullscreenElement ? document.exitFullscreen() : frame.current?.requestFullscreen?.())?.catch?.(() => {})}
                onPlay={() => { setPlaying(true); wakeControls(); }}
                onPause={(e) => { setPlaying(false); setControlsAwake(true); onTime?.(e.currentTarget.currentTime * 1000, true); }}
                onEnded={() => { setPlaying(false); setControlsAwake(true); }}
                onLoadedMetadata={(e) => {
                    if (e.currentTarget.videoWidth > 0 && e.currentTarget.videoHeight > 0) {
                        setNaturalRatio(e.currentTarget.videoWidth / e.currentTarget.videoHeight);
                    }
                    if (startAt > 0) {
                        e.currentTarget.currentTime = startAt / 1000;
                    }
                }}
                onTimeUpdate={(e) => onTime?.(e.currentTarget.currentTime * 1000)}
            />
            <MediaControls
                media={video}
                frame={frame}
                visible={showOverlay}
                onMenuOpenChange={setMenuPinned}
                speed={speed}
                onSpeedChange={setSpeed}
            />
        </div>
    );
}

/** An audio sent for a lesson, with our controls. */
export function AudioFile({ src, startAt = 0, onTime }) {
    const audio = useRef(null);
    return (
        <div className="grid">
            {/* eslint-disable-next-line jsx-a11y/media-has-caption -- an audio sent by the creator comes without a transcript */}
            <audio ref={audio} preload="metadata" src={src} {...played(startAt, onTime)} />
            <MediaControls media={audio} tone="light" />
        </div>
    );
}

/** Where a video or an audio starts, and its time told as it plays and when it stops: for the progress of a lesson. */
export function played(startAt, onTime) {
    return {
        onLoadedMetadata: (e) => {
            if (startAt > 0) {
                e.currentTarget.currentTime = startAt / 1000;
            }
        },
        onTimeUpdate: (e) => onTime?.(e.currentTarget.currentTime * 1000),
        onPause: (e) => onTime?.(e.currentTarget.currentTime * 1000, true),
    };
}
