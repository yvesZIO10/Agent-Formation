import { useCallback, useEffect, useRef, useState } from 'react';
import { cn } from '../lib';
import { MediaControls } from './Controls';
import { PlaybackError, usePlayback } from './usePlayback';

/**
 * A video a creator sent for a course (lot 6), once prepared: encrypted HLS
 * read by hls.js, with the same sleek overlay controls, auto-hide bar and natural aspect ratio.
 * A plain file is given as `src` instead; `ratio` keeps the frame of a list, the rest goes to the video.
 */
export function VideoFile({ master, src, poster, className, startAt = 0, onTime, ratio = null, ...media }) {
    const video = useRef(null);
    const frame = useRef(null);
    const hideTimer = useRef(null);
    const { failed, retry, canRecord } = usePlayback(video, master, { startAt });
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

    const showOverlay = controlsAwake || !playing || menuPinned;
    const clampedRatio = ratio ?? (naturalRatio ? Math.min(2.35, Math.max(0.5, naturalRatio)) : 16 / 9);

    // eslint-disable-next-line jsx-a11y/media-has-caption -- a video sent by the creator comes without subtitles
    const screen = (
        <div
            ref={frame}
            data-controls={showOverlay ? 'open' : 'closed'}
            onMouseMove={wakeControls}
            onMouseEnter={wakeControls}
            onMouseLeave={() => { if (playing && !menuPinned) setControlsAwake(false); }}
            className={cn(
                'video-stage relative w-full min-w-0 max-w-full overflow-hidden rounded-xl border border-[var(--ds-border)] bg-[var(--ds-surface-1)]',
                className,
            )}
        >
            <video
                ref={video}
                playsInline
                src={src}
                preload={src ? 'metadata' : undefined}
                poster={poster ?? undefined}
                style={{ aspectRatio: String(clampedRatio) }}
                className="block w-full min-w-0 cursor-pointer bg-[var(--ds-surface-1)] object-contain"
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
                onTimeUpdate={(e) => { if (canRecord(e.currentTarget)) onTime?.(e.currentTarget.currentTime * 1000); }}
                {...media}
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
    return <>{screen}{failed && <PlaybackError onRetry={retry} />}</>;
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
