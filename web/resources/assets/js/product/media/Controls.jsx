import { useEffect, useState } from 'react';
import { Maximize, Minimize, Pause, Play, Volume2, VolumeX } from 'lucide-react';
import { __ } from '../../base/translate';
import { cn } from '../lib';

const clock = (s) => {
    const t = Math.max(0, Math.floor(s || 0));
    return `${Math.floor(t / 60)}:${String(t % 60).padStart(2, '0')}`;
};

/** What the element says of itself: playing, where, how long, muted, full screen. */
function useMedia(media, frame) {
    const [state, setState] = useState({ playing: false, time: 0, duration: 0, muted: false, full: false });
    useEffect(() => {
        const el = media.current;
        if (!el) return undefined;
        const read = () => setState({
            playing: !el.paused && !el.ended,
            time: el.currentTime,
            duration: Number.isFinite(el.duration) ? el.duration : 0,
            muted: el.muted,
            full: Boolean(frame?.current) && document.fullscreenElement === frame.current,
        });
        const events = ['play', 'pause', 'ended', 'timeupdate', 'durationchange', 'loadedmetadata', 'volumechange'];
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

const BUTTON = 'inline-flex size-8 shrink-0 items-center justify-center rounded-full text-current transition-colors duration-150 hover:bg-white/15 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring [&_svg]:size-4';

/**
 * Our controls of a video or an audio, never the browser's: play, the time and its bar (the steps marked on it),
 * the sound, the full screen. `frame` is what goes full screen; without it, an audio, there is no full screen.
 */
export function MediaControls({ media, frame = null, marks = [], tone = 'dark', className }) {
    const { playing, time, duration, muted, full } = useMedia(media, frame);
    const el = () => media.current;
    const toggle = () => (el()?.paused ? el()?.play().catch(() => {}) : el()?.pause());
    const go = (s) => {
        if (el() && duration) el().currentTime = Math.min(duration, Math.max(0, s));
    };
    const at = (e) => {
        const box = e.currentTarget.getBoundingClientRect();
        go(((e.clientX - box.left) / box.width) * duration);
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
    const screen = () => (document.fullscreenElement ? document.exitFullscreen() : frame.current?.requestFullscreen())?.catch?.(() => {});
    const share = duration ? Math.min(100, (100 * time) / duration) : 0;

    return (
        <div
            className={cn('flex items-center gap-1 px-1.5 py-1 text-xs tabular-nums', tone === 'dark' ? 'bg-black/80 text-white' : 'rounded-full bg-fill-1 text-label-1', className)}
            data-testid="media-controls"
        >
            <button type="button" className={BUTTON} onClick={toggle} aria-label={playing ? __('Pause') : __('Play')}>
                {playing ? <Pause /> : <Play />}
            </button>
            <span className="shrink-0 px-1">{clock(time)}</span>
            <div
                role="slider"
                tabIndex={0}
                aria-label={__('Position')}
                aria-valuemin={0}
                aria-valuemax={Math.round(duration)}
                aria-valuenow={Math.round(time)}
                aria-valuetext={`${clock(time)} / ${clock(duration)}`}
                className="group relative h-6 min-w-0 flex-1 cursor-pointer focus-visible:outline-none"
                onPointerDown={(e) => {
                    e.currentTarget.setPointerCapture(e.pointerId);
                    at(e);
                }}
                onPointerMove={(e) => e.buttons === 1 && at(e)}
                onKeyDown={keys}
            >
                <span className={cn('absolute inset-x-0 top-1/2 h-1 -translate-y-1/2 rounded-full group-focus-visible:ring-2 group-focus-visible:ring-ring', tone === 'dark' ? 'bg-white/25' : 'bg-fill-3')} />
                <span className="absolute left-0 top-1/2 h-1 -translate-y-1/2 rounded-full bg-primary" style={{ width: `${share}%` }} />
                {duration > 0 && marks.map((s) => <span key={s} className={cn('absolute top-1/2 h-1 w-0.5 -translate-y-1/2', tone === 'dark' ? 'bg-black' : 'bg-surface')} style={{ left: `${(100 * s) / duration}%` }} />)}
                <span className="absolute top-1/2 size-3 -translate-x-1/2 -translate-y-1/2 rounded-full bg-primary shadow" style={{ left: `${share}%` }} />
            </div>
            <span className="shrink-0 px-1 opacity-70">{clock(duration)}</span>
            <button type="button" className={BUTTON} onClick={() => el() && (el().muted = !el().muted)} aria-label={muted ? __('Turn the sound on') : __('Mute')}>
                {muted ? <VolumeX /> : <Volume2 />}
            </button>
            {frame && (
                <button type="button" className={BUTTON} onClick={screen} aria-label={full ? __('Leave full screen') : __('Full screen')}>
                    {full ? <Minimize /> : <Maximize />}
                </button>
            )}
        </div>
    );
}
