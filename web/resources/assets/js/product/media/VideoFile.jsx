import { useEffect, useRef, useState } from 'react';
import { __ } from '../../base/translate';
import { MediaControls } from './Controls';

/** The links of the segments last five minutes: the playlists are read again before. */
const RELOAD_MS = 4 * 60 * 1000;

/**
 * A video a creator sent for a course (lot 6), once prepared: encrypted HLS
 * read by hls.js, as a tutorial, with our controls. `master` is the
 * address of its playlist of heights on the platform.
 */
export function VideoFile({ master, poster, className, startAt = 0, onTime }) {
    const video = useRef(null);
    const frame = useRef(null);
    const [failed, setFailed] = useState(false);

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
        return <p className="rounded-md bg-fill-1 px-3 py-6 text-center text-sm text-muted-foreground">{__('This video cannot be played right now.')}</p>;
    }
    // eslint-disable-next-line jsx-a11y/media-has-caption -- a video sent by the creator comes without subtitles
    return (
        <div ref={frame} className={className ?? 'grid w-full min-w-0 max-w-full overflow-hidden rounded-md bg-black'}>
            <video
                ref={video}
                playsInline
                poster={poster ?? undefined}
                className="aspect-video size-full min-w-0 cursor-pointer bg-black object-contain"
                onClick={(e) => (e.currentTarget.paused ? e.currentTarget.play().catch(() => {}) : e.currentTarget.pause())}
                {...played(startAt, onTime)}
            />
            <MediaControls media={video} frame={frame} />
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
