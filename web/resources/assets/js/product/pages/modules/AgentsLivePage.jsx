import { useEffect, useRef, useState } from 'react';
import { Pause, Play, RotateCcw, Volume2, VolumeX, X } from 'lucide-react';
import { __ } from '../../../base/translate';
import { cn } from '../../lib';
import { Button } from '../../ui/button';
import { scrollAreaClass } from '../../ui/scroll-area';
import { PublicFrame } from '../../ui/public-frame';
import { landingFrame } from '../welcome';
import { BracketBadge, CtaButton, HatchDivider } from '../welcome/ConversePrimitives';
import { ConverseFaq } from '../welcome/ConverseFaq';
import { ConverseFinalCta } from '../welcome/ConverseFinalCta';
import { LandingFooter } from '../welcome/LandingFooter';
import { DayDial, ProblemSwitch, Reveal, SessionStory } from './AgentsLiveScenes';
import filmLight from '../../../../media/agents-live/agents-live-light.mp4?url';
import filmDark from '../../../../media/agents-live/agents-live-dark.mp4?url';
import loopLight from '../../../../media/agents-live/loop-light.mp4?url';
import loopDark from '../../../../media/agents-live/loop-dark.mp4?url';
import posterLight from '../../../../media/agents-live/poster-light.jpg?url';
import posterDark from '../../../../media/agents-live/poster-dark.jpg?url';
import coverLight from '../../../../media/agents-live/cover-light.jpg?url';
import coverDark from '../../../../media/agents-live/cover-dark.jpg?url';

// The film (agents-live-film/ at the root of the repository, made with Lemo-Opuscar in the landing's art direction),
// its chapters in seconds of the film. The page tells the same story, and every « See this moment » plays it there.
export const FILM_AT = { problem: 0, agent: 10.95, register: 15.4, live: 20.0, hand: 24.6, replay: 31.4, demo: 35.4, day: 39.7 };
const chapters = () => [
    { t: FILM_AT.problem, label: __('The problem') },
    { t: FILM_AT.agent, label: __('The agent') },
    { t: FILM_AT.register, label: __('Registering') },
    { t: FILM_AT.live, label: __('Live') },
    { t: FILM_AT.hand, label: __('A raised hand') },
    { t: FILM_AT.replay, label: __('The replay') },
    { t: FILM_AT.demo, label: __('Demo mode') },
    { t: FILM_AT.day, label: __('Day and night') },
];
const darkMode = () => document.documentElement.dataset.mode === 'dark';
const stillMotion = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false;
const fit = 'min(100%, calc((100svh - 12rem) * 16 / 9))'; // the film fits the height of any screen

/**
 * The hero is the film. Closed, it is a cover: the promise written over the film playing silently (without its
 * subtitles), its edges melting into the page, no frame. Play, and the cover folds away into the film itself, with
 * its sound, where the visitor stands (no scroll). It fits the height of the screen; the chapters lie under it.
 */
function FilmStage({ page, cta, api }) {
    const film = useRef(null), stage = useRef(null), keep = useRef(null);
    const [dark, setDark] = useState(darkMode);
    const [open, setOpen] = useState(false);
    const [ended, setEnded] = useState(false);
    const [playing, setPlaying] = useState(false);
    const [muted, setMuted] = useState(false);
    const [time, setTime] = useState(0);
    const [length, setLength] = useState(48.9);
    const list = chapters();

    // the other theme's film: same moment, same state (read before the source changes, which resets the time)
    useEffect(() => {
        const mo = new MutationObserver(() => {
            if (darkMode() === dark) return;
            const v = film.current; keep.current = { t: v.currentTime, playing: !v.paused };
            setDark(darkMode());
        });
        mo.observe(document.documentElement, { attributes: true, attributeFilter: ['data-mode'] });
        return () => mo.disconnect();
    }, [dark]);
    useEffect(() => {
        const v = film.current, k = keep.current; if (!k) return undefined;
        const resume = () => { v.currentTime = k.t; if (k.playing) v.play().catch(() => {}); keep.current = null; };
        v.addEventListener('loadedmetadata', resume, { once: true });
        return () => v.removeEventListener('loadedmetadata', resume);
    }, [dark]);

    const play = (at = 0) => {
        const v = film.current;
        setOpen(true); setEnded(false);
        v.currentTime = at; v.muted = muted;
        v.play().catch(() => { v.muted = true; setMuted(true); v.play().catch(() => {}); });
    };
    const close = () => { film.current?.pause(); setOpen(false); setEnded(false); };
    const toggle = () => { const v = film.current; if (v.paused) v.play().catch(() => {}); else v.pause(); };
    const sound = () => { const v = film.current; v.muted = !v.muted; setMuted(v.muted); };
    useEffect(() => {
        if (!open) return undefined;
        const esc = (e) => { if (e.key === 'Escape') close(); };
        window.addEventListener('keydown', esc);
        // a film nobody looks at stops
        const io = new IntersectionObserver(([e]) => { if (!e.isIntersecting) film.current?.pause(); }, { threshold: 0.25 });
        io.observe(stage.current);
        return () => { window.removeEventListener('keydown', esc); io.disconnect(); };
    }, [open]);
    // from anywhere on the page: back to the film, at its moment
    api.current = (at) => {
        const top = stage.current.getBoundingClientRect().top + window.scrollY - 96;
        window.scrollTo({ top, behavior: stillMotion() ? 'auto' : 'smooth' });
        play(at);
    };
    const current = list.reduce((k, c, i) => (time >= c.t ? i : k), 0);
    const fold = 'transition-all duration-700 ease-[cubic-bezier(.2,.7,.2,1)]';

    return (
        <section className="relative overflow-hidden bg-ground text-label-1" data-testid="agents-live-hero">
            <div className="mx-auto flex max-w-[1400px] flex-col items-center gap-4 px-4 pb-12 pt-4 sm:px-8">
                <div
                    ref={stage}
                    className={cn('relative w-full overflow-hidden', fold, open ? 'aspect-video rounded-2xl bg-ground shadow-[0_40px_120px_-50px_rgba(17,17,17,0.55)] ring-1 ring-hairline dark:ring-white/[0.1]' : 'aspect-[4/5] rounded-[32px] sm:aspect-video')}
                    style={{ width: fit, minWidth: 'min(100%, 680px)' }}
                >
                    {/* the cover: the film without words, playing silently, melting into the page */}
                    <div aria-hidden className={cn('absolute inset-0', fold, open ? 'scale-110 opacity-0' : 'scale-100 opacity-100')}>
                        <video
                            src={dark ? loopDark : loopLight}
                            poster={dark ? coverDark : coverLight}
                            muted autoPlay loop playsInline
                            className="absolute inset-0 size-full object-cover opacity-25 blur-[1.5px] dark:opacity-30"
                            style={{ WebkitMaskImage: 'radial-gradient(ellipse 75% 70% at 50% 50%, #000 35%, transparent 100%)', maskImage: 'radial-gradient(ellipse 75% 70% at 50% 50%, #000 35%, transparent 100%)' }}
                        />
                        <div className="absolute inset-0" style={{ background: 'radial-gradient(ellipse 60% 55% at 50% 50%, color-mix(in oklab, var(--ground) 88%, transparent) 0%, color-mix(in oklab, var(--ground) 60%, transparent) 62%, var(--ground) 100%)' }} />
                    </div>

                    {/* the film */}
                    <video
                        ref={film}
                        src={dark ? filmDark : filmLight}
                        poster={dark ? posterDark : posterLight}
                        playsInline
                        preload="metadata"
                        className={cn('absolute inset-0 size-full object-contain', fold, open ? 'scale-100 opacity-100' : 'pointer-events-none scale-[0.94] opacity-0')}
                        onPlay={() => setPlaying(true)}
                        onPause={() => setPlaying(false)}
                        onEnded={() => { setPlaying(false); setEnded(true); }}
                        onTimeUpdate={(e) => setTime(e.currentTarget.currentTime)}
                        onLoadedMetadata={(e) => setLength(e.currentTarget.duration || 48.9)}
                        onClick={open && !ended ? toggle : undefined}
                        aria-label={__('Agents Live, the film')}
                    />

                    {/* the promise, written on the film; it folds away when the film starts */}
                    <div className={cn('absolute inset-0 flex flex-col items-center justify-center gap-5 px-6 text-center', fold, open ? 'pointer-events-none -translate-y-8 opacity-0 blur-sm' : 'translate-y-0 opacity-100 blur-0')}>
                        <BracketBadge>{page.name}</BracketBadge>
                        <h1 className="max-w-4xl text-balance font-editorial text-[34px] font-normal leading-[1.04] tracking-[-0.02em] sm:text-5xl lg:text-[64px]">
                            {page.title[0]}<br className="hidden sm:inline" />{' '}<span className="italic text-[#FA5D19]">{page.title[1]}</span>
                        </h1>
                        <p className="max-w-2xl text-sm leading-6 text-label-2 sm:text-base sm:leading-7">{page.sub}</p>
                        <div className="mt-2 flex flex-wrap items-center justify-center gap-3">
                            <Button size="lg" onClick={() => play(0)}>
                                <Play className="fill-current" aria-hidden />{__('Watch the film')}<span className="font-mono text-xs opacity-60">0:{Math.round(length)}</span>
                            </Button>
                            {cta && <CtaButton cta={cta} />}
                        </div>
                    </div>

                    {/* the player's few controls */}
                    {open && !ended && (
                        <>
                            <div className="absolute right-3 top-3 flex gap-1.5">
                                <Button variant="outline" size="icon" onClick={sound} aria-pressed={!muted} aria-label={muted ? __('Turn on sound') : __('Mute')}>
                                    {muted ? <VolumeX aria-hidden /> : <Volume2 aria-hidden />}
                                </Button>
                                <Button variant="outline" size="icon" onClick={close} aria-label={__('Close the film')}>
                                    <X aria-hidden />
                                </Button>
                            </div>
                            <div className="absolute bottom-4 left-4">
                                <Button variant="outline" size="icon" onClick={toggle} aria-label={playing ? __('Pause') : __('Play')} className={cn(playing && 'opacity-0 hover:opacity-100 focus-visible:opacity-100')}>
                                    {playing ? <Pause aria-hidden /> : <Play aria-hidden />}
                                </Button>
                            </div>
                            <div className="absolute inset-x-0 bottom-0 h-1 bg-label-1/10">
                                <div className="h-full bg-[#FA5D19]" style={{ width: `${(time / length) * 100}%` }} />
                            </div>
                        </>
                    )}
                    {/* the end: again, or the one call */}
                    {open && ended && (
                        <div className="absolute inset-0 flex flex-col items-center justify-end gap-4 bg-gradient-to-t from-ground via-ground/40 to-transparent pb-10">
                            <div className="flex flex-wrap items-center justify-center gap-3">
                                <Button variant="outline" size="lg" onClick={() => play(0)}>
                                    <RotateCcw aria-hidden />{__('Watch again')}
                                </Button>
                                {cta && <CtaButton cta={cta} />}
                            </div>
                        </div>
                    )}
                </div>

                {/* the chapters, on one line (it scrolls sideways when the screen is narrow): they follow the film and open it anywhere */}
                <div className={scrollAreaClass({ axis: 'x', className: 'max-w-full' })} style={{ width: fit }}>
                    <ol className="mx-auto flex w-max gap-1">
                        {list.map((c, i) => (
                            <li key={c.t}>
                                <Button variant={open && i === current ? 'secondary' : 'ghost'} size="xs" onClick={() => play(c.t)} className={cn('font-mono uppercase tracking-[0.06em]', open && i === current && 'text-[#FA5D19]')}>
                                    <span className="opacity-50">0{i + 1}</span>{c.label}
                                </Button>
                            </li>
                        ))}
                    </ol>
                </div>
            </div>
        </section>
    );
}

/** The Agents Live page: the film first, then the same story, to play with. */
export function AgentsLivePage({ page, cta }) {
    const seek = useRef(() => {});
    const at = (t) => seek.current(t);

    return (
        <PublicFrame fullBleed showBasket={false} signOutRedirect="/" footer={<LandingFooter />} {...landingFrame(cta)}>
            <FilmStage page={page} cta={cta} api={seek} />
            <HatchDivider />
            <ProblemSwitch page={page} onSeek={at} />
            <HatchDivider />
            <SessionStory page={page} onSeek={at} />
            <HatchDivider />
            <DayDial page={page} onSeek={at} />
            <HatchDivider />
            <Reveal><ConverseFaq items={page.faq} /></Reveal>
            <HatchDivider />
            <ConverseFinalCta cta={cta} />
        </PublicFrame>
    );
}
