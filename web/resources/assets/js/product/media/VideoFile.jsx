import { useEffect, useRef, useState } from 'react';
import { __ } from '../../base/translate';

/** The links of the segments last five minutes: the playlists are read again before. */
const RELOAD_MS = 4 * 60 * 1000;

/**
 * A video a creator sent for a course (lot 6), once prepared: encrypted HLS
 * read by hls.js, as a tutorial, with the native controls. `master` is the
 * address of its playlist of heights on the platform.
 */
export function VideoFile({ master, poster, className, startAt = 0, onTime }) {
    const video = useRef(null);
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
        <video
            ref={video}
            controls
            playsInline
            poster={poster ?? undefined}
            className={className ?? 'aspect-video w-full min-w-0 max-w-full rounded-md bg-black object-contain'}
            {...played(startAt, onTime)}
        />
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
