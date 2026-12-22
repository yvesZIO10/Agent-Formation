import { useCallback, useEffect, useRef, useState } from 'react';
import { __ } from '../../base/translate';
import { Button } from '../components/ui';

// The segment links live for five minutes. Fetch fresh playlists before that.
const RELOAD_MS = 4 * 60 * 1000;

/** Both types of lesson video have the same signed-stream lifecycle. */
export function usePlayback(video, master, { revision, startAt = 0, setLevels } = {}) {
    const [failed, setFailed] = useState(false);
    const [attempt, setAttempt] = useState(0);
    const hls = useRef(null);
    const resume = useRef(null);
    const initial = useRef(startAt);
    useEffect(() => { initial.current = startAt; }, [startAt]);

    const retry = useCallback(() => {
        setFailed(false);
        setAttempt(n => n + 1);
    }, []);

    useEffect(() => {
        resume.current = null;
        setFailed(false);
        setLevels?.([]);
    }, [master, revision, setLevels]);

    useEffect(() => {
        const element = video.current;
        if (!master || !element) return undefined;
        let alive = true;
        let broken = false;
        let player;
        let reload;
        // loadSource detaches the MediaSource. Capture this *before* the pause
        // and timeupdate events from a detach can replace the old playhead by zero.
        const remember = () => {
            if (!resume.current && element.readyState > 0) {
                resume.current = {
                    seconds: element.currentTime,
                    play: !element.paused && !element.ended,
                    rate: element.playbackRate,
                };
            }
        };
        const restore = () => {
            const saved = resume.current;
            resume.current = null;
            const seconds = saved?.seconds ?? initial.current / 1000;
            if (seconds > 0) element.currentTime = Math.min(seconds, element.duration || seconds);
            if (saved?.rate) element.playbackRate = saved.rate;
            if (saved?.play) element.play().catch(() => {});
        };
        const fail = () => {
            if (!alive || broken) return;
            remember();
            broken = true;
            clearInterval(reload);
            setFailed(true);
        };
        const online = () => { if (broken) retry(); };
        const renew = () => {
            if (!alive || broken) return;
            remember();
            if (player) {
                player.config.startPosition = resume.current?.seconds ?? -1;
                player.loadSource(master);
            } else {
                element.src = master;
            }
        };
        element.addEventListener('loadedmetadata', restore);
        window.addEventListener('online', online);
        (async () => {
            const { default: Hls } = await import('hls.js');
            if (!alive) return;
            if (Hls.isSupported()) {
                player = new Hls({
                    enableWorker: true,
                    startPosition: resume.current?.seconds ?? -1,
                    // DemoBox publishes a separate native VTT, never an in-band subtitle rendition.
                    // Hls.js otherwise clears native cues at attach AND on every manifest renewal.
                    timelineController: undefined,
                    subtitleTrackController: undefined,
                    subtitleStreamController: undefined,
                });
                hls.current = player;
                player.on(Hls.Events.MANIFEST_PARSED, (_, d) => {
                    setLevels?.(d.levels.map((level, i) => ({ value: String(i), label: level.height + 'p' })));
                });
                player.on(Hls.Events.ERROR, (_, data) => { if (data.fatal) fail(); });
                player.loadSource(master);
                player.attachMedia(element);
            } else if (element.canPlayType('application/vnd.apple.mpegurl')) {
                element.addEventListener('error', fail);
                element.src = master;
            } else {
                fail();
                return;
            }
            reload = setInterval(renew, RELOAD_MS);
        })().catch(fail);
        return () => {
            alive = false;
            clearInterval(reload);
            window.removeEventListener('online', online);
            element.removeEventListener('loadedmetadata', restore);
            element.removeEventListener('error', fail);
            player?.destroy();
            hls.current = null;
        };
    }, [video, master, revision, attempt, retry, setLevels]);

    // A temporary detachment is not learner progress or a user-initiated pause.
    const canRecord = useCallback(element => !resume.current && element.readyState >= 1, []);
    return { hls, failed, retry, canRecord };
}

export function PlaybackError({ onRetry, message = __('This video cannot be played right now.') }) {
    return (
        <div role="alert" className="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-[var(--ds-fill-secondary)] p-3 text-sm text-[var(--ds-text-primary)]">
            <span>{message}</span>
            <Button size="sm" variant="secondary" data-testid="video-retry" onClick={onRetry}>{__('Retry')}</Button>
        </div>
    );
}
