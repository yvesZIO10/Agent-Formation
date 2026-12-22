import { useEffect, useRef, useState } from 'react';
import { IconPlayerPause as Pause, IconPlayerPlay as Play, IconRotate as RotateCcw, IconVolume as Volume2, IconVolumeOff as VolumeX, IconX as X } from '@tabler/icons-react';
import { __ } from '../../../base/translate';
import { cn } from '../../lib';
import { Button } from '../../ui/button';
import { scrollAreaClass } from '../../ui/scroll-area';
import { BracketBadge, CtaButton } from '../welcome/ConversePrimitives';

// What the product pages told by a film share (Agents Live, SOP Studio…): the hero that is the film, and the small
// words of their scenes (rising into place, « See this moment in the film », the agent's orb, the section styles).
export const still = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false;
export const wrap = 'mx-auto max-w-6xl px-4 py-16 sm:px-8 sm:py-24';
export const h2 = 'text-balance font-editorial text-3xl font-medium leading-[1.08] tracking-[-0.02em] text-[var(--ds-text-primary)] sm:text-5xl';
export const card = 'rounded-2xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] dark:border-white/[0.1]';
export const mono = 'font-mono text-[10px] uppercase tracking-[0.1em]';

/** true once the element has been seen (and, with `live`, while it is on screen) */
export function useSeen(ref, { live = false, threshold = 0.3 } = {}) {
    const [seen, setSeen] = useState(false);
    useEffect(() => {
        const el = ref.current;
        if (!el) return undefined;
        // Above-the-fold elements must appear immediately on mount without waiting for an IO tick.
        const rect = el.getBoundingClientRect();
        if (rect.top < window.innerHeight && rect.bottom > 0) {
            setSeen(true);
            if (!live) return undefined;
        }
        const io = new IntersectionObserver(([e]) => {
            if (e.isIntersecting) { setSeen(true); if (!live) io.disconnect(); } else if (live) setSeen(false);
        }, { threshold });
        io.observe(el);
        return () => io.disconnect();
    }, [live, threshold]);
    return seen;
}

/** rises into place the first time it is seen (pass `immediate` for above-the-fold heroes) */
export function Reveal({ children, delay = 0, immediate = false, className }) {
    const ref = useRef(null), seen = useSeen(ref, { threshold: 0.1 });
    const visible = immediate || seen;
    return (
        <div ref={ref} className={cn('transition-all duration-500 ease-[cubic-bezier(.2,.7,.2,1)] motion-reduce:transition-none', visible ? 'translate-y-0 opacity-100' : 'translate-y-6 opacity-0 motion-reduce:translate-y-0 motion-reduce:opacity-100', className)} style={{ transitionDelay: `${immediate ? 0 : delay}ms` }}>
            {children}
        </div>
    );
}

export function SeeInFilm({ at, onSeek, label }) {
    return (
        <Button variant="ghost" size="sm" onClick={() => onSeek(at)} className="-ml-3 self-start">
            <Play className="fill-current text-[var(--ds-brand)]" aria-hidden />{label ?? __('See this moment in the film')}
        </Button>
    );
}

/** the agent: an orange orb that breathes while it speaks */
export function Orb({ size = 64, speaking = true, dim = false }) {
    return (
        <span className={cn('relative inline-flex shrink-0 items-center justify-center rounded-full bg-[var(--ds-brand)] transition-opacity duration-500', dim && 'opacity-40')} style={{ width: size, height: size }}>
            {speaking && <span className="absolute inset-0 animate-ping rounded-full bg-[var(--ds-brand)]/30 motion-reduce:hidden" aria-hidden />}
            <span className="flex items-end gap-[3px]" aria-hidden>
                {[0, 1, 2, 3, 4].map((i) => (
                    <span key={i} className={cn('w-[3px] rounded-full bg-white', speaking && 'al-bar')} style={{ height: speaking ? size * (0.14 + (i % 3) * 0.08) : 3, animationDelay: `${i * 0.11}s` }} />
                ))}
            </span>
        </span>
    );
}


const darkMode = () => document.documentElement.dataset.mode === 'dark';
const stillMotion = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false;
const fit = 'min(100%, calc((100svh - 12rem) * 16 / 9))'; // the film fits the height of any screen

/**
 * The hero is the film. Closed, it is a cover: the promise written over the film playing silently (without its
 * subtitles), its edges melting into the page, no frame. Play, and the cover folds away into the film itself, with
 * its sound, where the visitor stands (no scroll). It fits the height of the screen; the chapters lie under it.
 */
export function FilmStage({ page, cta, api, media, chapters }) {
    const film = useRef(null), stage = useRef(null), keep = useRef(null);
    const [dark, setDark] = useState(darkMode);
    const [open, setOpen] = useState(false);
    const [ended, setEnded] = useState(false);
    const [playing, setPlaying] = useState(false);
    const [muted, setMuted] = useState(false);
    const [time, setTime] = useState(0);
    const [length, setLength] = useState(media.length);
    const list = chapters;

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
        <section className="relative overflow-hidden bg-[var(--ds-surface-0)] text-[var(--ds-text-primary)]" data-testid="agents-live-hero">
            <div className="mx-auto flex max-w-[1400px] flex-col items-center gap-4 px-4 pb-12 pt-4 sm:px-8">
                <div
                    ref={stage}
                    className={cn('relative w-full overflow-hidden', fold, open ? 'landing-dots aspect-video rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-0)] p-2 sm:p-3 dark:border-white/[0.08] dark:bg-black/20' : 'flex min-h-[420px] items-center justify-center rounded-[28px] sm:block sm:min-h-0 sm:aspect-video sm:rounded-[32px]')}
                    style={{ width: fit, minWidth: 'min(100%, 680px)' }}
                >
                    {/* the cover: the film without words, playing silently, melting into the page */}
                    <div aria-hidden className={cn('absolute inset-0', fold, open ? 'scale-110 opacity-0' : 'scale-100 opacity-100')}>
                        <video
                            src={dark ? media.loop.dark : media.loop.light}
                            poster={dark ? media.cover.dark : media.cover.light}
                            muted autoPlay loop playsInline
                            className="absolute inset-0 size-full object-cover opacity-25 blur-[1.5px] dark:opacity-30"
                            style={{ WebkitMaskImage: 'radial-gradient(ellipse 75% 70% at 50% 50%, #000 35%, transparent 100%)', maskImage: 'radial-gradient(ellipse 75% 70% at 50% 50%, #000 35%, transparent 100%)' }}
                        />
                        <div className="absolute inset-0" style={{ background: 'radial-gradient(ellipse 60% 55% at 50% 50%, color-mix(in oklab, var(--ds-surface-0) 88%, transparent) 0%, color-mix(in oklab, var(--ds-surface-0) 60%, transparent) 62%, var(--ds-surface-0) 100%)' }} />
                    </div>

                    {/* the film */}
                    <video
                        ref={film}
                        src={dark ? media.film.dark : media.film.light}
                        poster={dark ? media.poster.dark : media.poster.light}
                        playsInline
                        preload="metadata"
                        className={cn('absolute inset-0 size-full object-contain', fold, open ? 'scale-100 opacity-100' : 'pointer-events-none scale-[0.94] opacity-0')}
                        onPlay={() => setPlaying(true)}
                        onPause={() => setPlaying(false)}
                        onEnded={() => { setPlaying(false); setEnded(true); }}
                        onTimeUpdate={(e) => setTime(e.currentTarget.currentTime)}
                        onLoadedMetadata={(e) => setLength(e.currentTarget.duration || media.length)}
                        onClick={open && !ended ? toggle : undefined}
                        aria-label={media.label}
                    />

                    {/* the promise, written on the film; it folds away when the film starts */}
                    <div className={cn('z-10 flex w-full flex-col items-center justify-center gap-4 px-4 py-8 text-center sm:absolute sm:inset-0 sm:gap-5 sm:px-6 sm:py-0', fold, open ? 'pointer-events-none absolute inset-0 -translate-y-8 opacity-0 blur-sm' : 'relative translate-y-0 opacity-100 blur-0')}>
                        <BracketBadge>{page.name}</BracketBadge>
                        <h1 className="max-w-4xl text-balance font-editorial text-[28px] font-normal leading-[1.08] tracking-[-0.02em] sm:text-5xl sm:leading-[1.04] lg:text-[64px]">
                            {page.title[0]}<br className="hidden sm:inline" />{' '}<span className="italic text-[var(--ds-brand)]">{page.title[1]}</span>
                        </h1>
                        <p className="max-w-2xl text-sm leading-6 text-[var(--ds-text-secondary)] sm:text-base sm:leading-7">{page.sub}</p>
                        <div className="mt-1 flex flex-wrap items-center justify-center gap-2.5 sm:mt-2 sm:gap-3">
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
                            <div className="absolute inset-x-0 bottom-0 h-1 bg-[var(--ds-text-primary)]/10">
                                <div className="h-full bg-[var(--ds-brand)]" style={{ width: `${(time / length) * 100}%` }} />
                            </div>
                        </>
                    )}
                    {/* the end: again, or the one call */}
                    {open && ended && (
                        <div className="absolute inset-0 flex flex-col items-center justify-end gap-4 bg-gradient-to-t from-[var(--ds-surface-0)] via-[var(--ds-surface-0)]/40 to-transparent pb-10">
                            <div className="flex flex-wrap items-center justify-center gap-3">
                                <Button variant="outline" size="lg" onClick={() => play(0)}>
                                    <RotateCcw aria-hidden />{__('Watch again')}
                                </Button>
                                {cta && <CtaButton cta={cta} />}
                            </div>
                        </div>
                    )}
                </div>

                {/* the chapters, on one line (scrolls sideways with soft edge fades on narrow screens) */}
                <div className="relative w-full max-w-full" style={{ width: fit }}>
                    <div aria-hidden="true" className="pointer-events-none absolute inset-y-0 left-0 z-10 w-6 bg-gradient-to-r from-[var(--ds-surface-0)] to-transparent sm:w-8 lg:hidden" />
                    <div aria-hidden="true" className="pointer-events-none absolute inset-y-0 right-0 z-10 w-8 bg-gradient-to-l from-[var(--ds-surface-0)] to-transparent sm:w-10 lg:hidden" />
                    <div className={scrollAreaClass({ axis: 'x', className: 'max-w-full snap-x snap-mandatory pb-1' })}>
                        <ol className="mx-auto flex w-max gap-1 px-4 lg:px-0">
                            {list.map((c, i) => (
                                <li key={c.t} className="snap-start">
                                    <Button variant={open && i === current ? 'secondary' : 'ghost'} size="xs" onClick={() => play(c.t)} className={cn('whitespace-nowrap font-mono uppercase tracking-[0.06em]', open && i === current && 'text-[var(--ds-brand)]')}>
                                        <span className="opacity-50">0{i + 1}</span>{c.label}
                                    </Button>
                                </li>
                            ))}
                        </ol>
                    </div>
                </div>
            </div>
        </section>
    );
}

/**
 * A story told as the visitor scrolls: the words on the left, the scene on the right, pinned, changing with the step
 * being read. On a phone, each scene sits under its words. Each step: { at (film time), title, text, Scene }.
 */
export function ScrollStory({ badge, title, lead, steps, onSeek }) {
    const [active, setActive] = useState(0);
    const refs = useRef([]);
    useEffect(() => {
        const io = new IntersectionObserver((es) => es.forEach((e) => { if (e.isIntersecting) setActive(Number(e.target.dataset.step)); }), { rootMargin: '-45% 0px -45% 0px' });
        refs.current.forEach((el) => el && io.observe(el));
        return () => io.disconnect();
    }, []);
    const [wide, setWide] = useState(() => (typeof window !== 'undefined' ? window.matchMedia?.('(min-width: 1024px)').matches ?? false : false));
    useEffect(() => {
        const mq = window.matchMedia?.('(min-width: 1024px)');
        if (!mq) return undefined;
        const onChange = (e) => setWide(e.matches);
        setWide(mq.matches);
        mq.addEventListener?.('change', onChange);
        return () => mq.removeEventListener?.('change', onChange);
    }, []);

    return (
        <section id="comment-ca-marche" className="scroll-mt-20 bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
            <div className={cn(wrap, 'flex flex-col gap-6')}>
                <Reveal className="flex max-w-2xl flex-col gap-4">
                    <BracketBadge>{badge}</BracketBadge>
                    <h2 className={h2}>{title}</h2>
                    {lead && <p className="text-sm leading-7 text-[var(--ds-text-secondary)] sm:text-base">{lead}</p>}
                </Reveal>
                <div className="grid grid-cols-1 gap-10 lg:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]">
                    <ol className="flex flex-col">
                        {steps.map(({ at, title: name, text, Scene }, i) => (
                            <li key={name} ref={(el) => { refs.current[i] = el; }} data-step={i} className="flex flex-col gap-4 py-8 lg:min-h-[62vh] lg:justify-center lg:py-0">
                                <div className={cn('flex flex-col gap-3 transition-opacity duration-500 lg:border-l-2 lg:pl-6', active === i ? 'lg:border-[var(--ds-brand)] lg:opacity-100' : 'lg:border-[var(--ds-border-divider)] lg:opacity-40')}>
                                    <span className="font-mono text-sm text-[var(--ds-brand)]">0{i + 1}</span>
                                    <h3 className="font-editorial text-2xl sm:text-3xl">{name}</h3>
                                    <p className="max-w-md text-sm leading-7 text-[var(--ds-text-secondary)] sm:text-base">{text}</p>
                                    {onSeek && <SeeInFilm at={at} onSeek={onSeek} />}
                                </div>
                                {!wide && <div className="min-h-[300px] lg:hidden"><Scene active={active === i} /></div>}
                            </li>
                        ))}
                    </ol>
                    {wide && (
                        <div className="hidden lg:block">
                            <div className="sticky top-28 h-[min(520px,64vh)]">
                                {steps.map(({ title: name, Scene }, i) => (
                                    <div key={name} className={cn('absolute inset-0 flex items-center transition-all duration-700 ease-[cubic-bezier(.2,.7,.2,1)]', active === i ? 'translate-y-0 scale-100 opacity-100' : i < active ? 'pointer-events-none -translate-y-6 scale-[0.97] opacity-0' : 'pointer-events-none translate-y-6 scale-[0.97] opacity-0')} aria-hidden={active !== i}>
                                        <Scene active={active === i} />
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}
                </div>
            </div>
        </section>
    );
}
