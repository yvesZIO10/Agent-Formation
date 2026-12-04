import { useEffect, useRef, useState } from 'react';
import { ArrowRight, FileText, Film, Radio } from 'lucide-react';
import { __ } from '../../../base/translate';
import { cn } from '../../lib';
import { BracketBadge } from './ConversePrimitives';
import { useEpisode } from './story/useEpisode';
import { SOUND_EVENT, pageActivated, soundOn } from './story/sound';
import { EpisodeSoundToggle } from './EpisodeSound';
import { modulePath } from '../modules/content';
import alLight from '../../../../media/landing/agents-live-light.mp4?url';
import alDark from '../../../../media/landing/agents-live-dark.mp4?url';
import alPosterLight from '../../../../media/landing/agents-live-light.jpg?url';
import alPosterDark from '../../../../media/landing/agents-live-dark.jpg?url';
import sopLight from '../../../../media/landing/sop-studio-light.mp4?url';
import sopDark from '../../../../media/landing/sop-studio-dark.mp4?url';
import sopPosterLight from '../../../../media/landing/sop-studio-light.jpg?url';
import sopPosterDark from '../../../../media/landing/sop-studio-dark.jpg?url';
import capLight from '../../../../media/landing/capsules-light.mp4?url';
import capDark from '../../../../media/landing/capsules-dark.mp4?url';
import capPosterLight from '../../../../media/landing/capsules-light.jpg?url';
import capPosterDark from '../../../../media/landing/capsules-dark.jpg?url';

const HOLD_MS = 1400; // the result stays on screen this long after the episode (and its voice) ends, then the tabs turn

// In French, each tab plays an excerpt of its module's film (the films of the product pages, made with Lemo-Opuscar,
// voiced in French); in another language the drawn episode keeps its own voice-over. `beats`: where, in the excerpt,
// « you ask », « the agent works » and « you get » begin (seconds). Cut from the films without cutting any sentence.
const EXCERPTS = {
    webinar: { light: alLight, dark: alDark, poster: { light: alPosterLight, dark: alPosterDark }, beats: [0, 4.7, 16.2] },
    sop: { light: sopLight, dark: sopDark, poster: { light: sopPosterLight, dark: sopPosterDark }, beats: [0, 1.7, 9.4] },
    capsule: { light: capLight, dark: capDark, poster: { light: capPosterLight, dark: capPosterDark }, beats: [0, 4.2, 12.4] },
};
const french = () => (document.documentElement.lang || '').toLowerCase().startsWith('fr');
const darkMode = () => document.documentElement.dataset.mode === 'dark';

/**
 * The excerpt of a module's film: it plays while the section is on screen, with its voice when the visitor's sound
 * choice allows it (the same as the hero's, story/sound.js), and tells the tabs its beat, its progress and its end.
 */
function FilmExcerpt({ id, playing, onBeat, onProgress, onEnd }) {
    const video = useRef(null);
    const ex = EXCERPTS[id];
    const [dark, setDark] = useState(darkMode);
    useEffect(() => {
        const mo = new MutationObserver(() => setDark(darkMode()));
        mo.observe(document.documentElement, { attributes: true, attributeFilter: ['data-mode'] });
        return () => mo.disconnect();
    }, []);
    // the voice follows the visitor's choice; before any gesture, browsers keep it silent
    useEffect(() => {
        const sync = () => { if (video.current) video.current.muted = !(soundOn() && pageActivated()); };
        sync();
        const events = ['pointerdown', 'keydown', 'touchend'];
        window.addEventListener(SOUND_EVENT, sync);
        events.forEach((e) => window.addEventListener(e, sync, { passive: true }));
        return () => { window.removeEventListener(SOUND_EVENT, sync); events.forEach((e) => window.removeEventListener(e, sync)); };
    }, []);
    useEffect(() => {
        const v = video.current;
        if (!playing) { v.pause(); return; }
        v.currentTime = 0;
        v.muted = !(soundOn() && pageActivated());
        v.play().catch(() => { v.muted = true; v.play().catch(() => {}); });
    }, [playing, id, dark]);
    const time = (e) => {
        const t = e.currentTarget.currentTime, d = e.currentTarget.duration || 1;
        onBeat(ex.beats.filter((b) => t >= b).length - 1);
        onProgress(Math.min(1, t / d));
    };
    return (
        <video
            ref={video}
            key={`${id}-${dark ? 'dark' : 'light'}`}
            src={dark ? ex.dark : ex.light}
            poster={dark ? ex.poster.dark : ex.poster.light}
            playsInline
            muted
            preload="metadata"
            onTimeUpdate={time}
            onEnded={onEnd}
            aria-hidden="true"
            className="block aspect-video max-h-[calc(100svh-15rem)] w-full bg-ground object-contain"
        />
    );
}

// the modules (decided on 04/12/2026), each with its own page (pages/modules); the full course moved to the Courses page
const productions = () => [
    {
        id: 'webinar',
        page: 'agents-live',
        icon: Radio,
        label: __('Agents Live'),
        text: __('One live agent presents, answers by voice and gives the floor in turn.'),
        gives: [__('Registration page'), __('Calendar invite'), __('Reminders'), __('Raised-hand queue')],
        work: __('The agent speaks'),
    },
    {
        id: 'sop',
        page: 'sop-studio',
        icon: FileText,
        label: __('SOP Studio'),
        text: __('Your procedures, drawn out step by step, published to your teams and read by their assistant.'),
        gives: [__('Procedure'), __('PDF guide'), __('Diagram')],
        work: __('The agent structures'),
    },
    {
        id: 'capsule',
        page: 'capsules',
        icon: Film,
        label: __('Capsules'),
        text: __('An animated capsule, written, voiced and edited from your brief.'),
        gives: [__('Animated scenes'), __('Voice-over'), __('Subtitles')],
        work: __('The agent edits'),
    },
];

/**
 * « And also » — the other productions of the same chat (the filmed tutorial is the whole page above), as tabs: in French each one
 * plays an excerpt of its module's film (FilmExcerpt); otherwise each is told as a short episode
 * in the hero's style (story/episodes.js): you ask, the agent works, you get, each told by a voice-over (useEpisode.js).
 * An episode plays while the section is on screen, holds on its result, then the tabs turn, until someone chooses one;
 * a tab turns only once its voice has finished, never in the middle of a line. On a wide screen the tabs stand in a
 * column beside the episode, and the episode never grows taller than the window, so it is seen whole on any screen.
 */
export function ConverseProductions() {
    const items = productions();
    const [index, setIndex] = useState(0);
    const [auto, setAuto] = useState(() => !(window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false));
    const [seen, setSeen] = useState(false);
    const tabs = useRef([]);
    const canvas = useRef(null);
    const panel = useRef(null); // what « on screen » is measured on: the canvas is hidden when the film plays
    const [beat, setBeat] = useState(0);
    const [ended, setEnded] = useState(false);
    const timer = useRef(null); // the selected tab's timer, filled as the episode plays

    useEffect(() => {
        // on screen = a third of the episode visible, whatever the height of the window
        const io = new IntersectionObserver(([entry]) => setSeen(entry.isIntersecting), { threshold: 0.35 });
        io.observe(panel.current);
        return () => io.disconnect();
    }, []);

    useEffect(() => setEnded(false), [index, seen]);
    useEffect(() => {
        if (!auto || !seen || !ended) {
            return undefined;
        }
        const turn = window.setTimeout(() => setIndex((i) => (i + 1) % items.length), HOLD_MS);
        return () => window.clearTimeout(turn);
    }, [auto, seen, ended, items.length]);

    const choose = (i) => {
        setAuto(false);
        setIndex(i);
    };

    const onKeyDown = (e) => {
        const step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[e.key];
        if (!step) {
            return;
        }
        e.preventDefault();
        const next = (index + step + items.length) % items.length;
        choose(next);
        tabs.current[next]?.focus();
    };

    const onPointerMove = (e) => {
        const box = e.currentTarget.getBoundingClientRect();
        e.currentTarget.style.setProperty('--spot-x', `${e.clientX - box.left}px`);
        e.currentTarget.style.setProperty('--spot-y', `${e.clientY - box.top}px`);
    };

    const current = items[index];
    const film = french();
    const onProgress = (p) => timer.current?.style.setProperty('--p', String(p));
    useEpisode(canvas, current.id, {
        playing: seen && !film,
        onBeat: setBeat,
        onEnd: () => setEnded(true),
        onProgress,
    });
    const beats = [__('You ask'), current.work, __('You get')];

    return (
        <section
            className="bg-surface text-label-1"
            id="productions" data-testid="landing-productions"
        >
            <div className="mx-auto max-w-6xl px-4 py-16 sm:px-8 sm:py-20">
                <div className="mb-8 grid gap-8 lg:grid-cols-12 lg:items-end">
                    <div className="flex flex-col gap-5 lg:col-span-7">
                        <BracketBadge>{__('And also')}</BracketBadge>
                        <h2 className="font-editorial text-3xl font-medium leading-[1.08] tracking-[-0.02em] text-label-1 sm:text-5xl">
                            {__('And also,')}{' '}
                            <span className="text-[#FA5D19]">{__('from the same chat.')}</span>
                        </h2>
                    </div>
                    <div className="lg:col-span-5 lg:text-right">
                        <p className="text-sm leading-7 text-label-2 sm:text-base dark:text-label-2">
                            {__('Live sessions hosted by an agent, internal procedures, animated capsules: you describe them the same way, you validate them the same way.')}
                        </p>
                    </div>
                </div>

                <div className="lg:grid lg:grid-cols-[minmax(0,16rem)_minmax(0,1fr)] lg:items-start lg:gap-4">
                <div role="tablist" aria-label={__('The other productions')} className="grid grid-cols-1 gap-px overflow-hidden rounded-t-2xl border border-b-0 border-hairline bg-hairline sm:grid-cols-3 lg:grid-cols-1 lg:rounded-2xl lg:border-b dark:border-white/[0.1] dark:bg-white/[0.1]">
                    {items.map(({ id, icon: Icon, label, text }, i) => {
                        const selected = i === index;
                        return (
                            <button
                                key={id}
                                ref={(el) => { tabs.current[i] = el; }}
                                type="button"
                                role="tab"
                                id={`production-tab-${id}`}
                                aria-selected={selected}
                                aria-controls="production-panel"
                                tabIndex={selected ? 0 : -1}
                                onClick={() => choose(i)}
                                onKeyDown={onKeyDown}
                                className={cn(
                                    'relative grid content-start gap-2 whitespace-normal p-4 text-left transition-colors duration-150 sm:p-5',
                                    selected
                                        ? 'bg-surface dark:bg-surface'
                                        : 'bg-ground hover:bg-surface dark:bg-ground dark:hover:bg-surface',
                                )}
                            >
                                <span className={cn('inline-flex items-center gap-2 font-mono text-[11px] font-medium uppercase tracking-[0.08em]', selected ? 'text-label-1 dark:text-white' : 'text-label-2 dark:text-label-2')}>
                                    <Icon className={cn('size-4', selected && 'text-[#FA5D19]')} aria-hidden />
                                    {label}
                                </span>
                                <span className="hidden text-sm leading-6 text-label-2 sm:block dark:text-label-2">{text}</span>
                                <span className="absolute inset-x-0 bottom-0 h-0.5 lg:inset-x-auto lg:inset-y-0 lg:left-0 lg:h-auto lg:w-0.5" aria-hidden="true">
                                    {selected && <span ref={timer} className={cn('block size-full bg-[#FA5D19]', auto && seen && 'landing-tab-timer')} />}
                                </span>
                            </button>
                        );
                    })}
                </div>

                <div
                    ref={panel}
                    role="tabpanel"
                    id="production-panel"
                    aria-labelledby={`production-tab-${current.id}`}
                    onPointerMove={onPointerMove}
                    className="landing-spot rounded-b-2xl border border-hairline bg-surface p-2 sm:p-3 lg:rounded-2xl dark:border-white/[0.1] dark:bg-surface"
                >
                    <p className="sr-only">{current.text}</p>
                    <p className="px-2 pb-3 pt-1 text-sm leading-6 text-label-2 sm:hidden dark:text-label-2">{current.text}</p>
                    <div className="overflow-hidden rounded-xl border border-hairline bg-ground dark:border-white/[0.08]">
                        <div className="flex items-center border-b border-hairline pr-2 dark:border-white/[0.08]">
                        <ol aria-hidden="true" className="flex flex-1 flex-wrap items-center gap-x-5 gap-y-1 px-4 py-2.5 font-mono text-[10px] uppercase tracking-[0.1em]">
                            {beats.map((b, i) => (
                                <li key={b} className={cn('inline-flex items-center gap-2 transition-colors duration-300', i === beat ? 'text-label-1' : 'text-label-3')}>
                                    <span className={i <= beat ? 'text-[#FA5D19]' : undefined}>0{i + 1}</span>
                                    {b}
                                </li>
                            ))}
                        </ol>
                        {/* the voice-over, the same choice as the hero's */}
                        <EpisodeSoundToggle />
                        </div>
                        {film && <FilmExcerpt id={current.id} playing={seen} onBeat={setBeat} onProgress={onProgress} onEnd={() => setEnded(true)} />}
                        <canvas ref={canvas} aria-hidden="true" className={cn('block aspect-[16/10] max-h-[calc(100svh-15rem)] w-full', film && 'hidden')} />
                    </div>
                    <ul className="flex flex-wrap items-center gap-2 px-2 pb-1 pt-3 sm:px-3">
                        <li className="font-mono text-[10px] uppercase tracking-[0.1em] text-label-2 dark:text-label-2">{__('You get')}</li>
                        {current.gives.map((give) => (
                            <li key={give} className="inline-flex items-center gap-1.5 border border-hairline bg-ground px-2.5 py-1 font-mono text-[10px] uppercase tracking-[0.06em] text-label-1 dark:border-white/[0.1] dark:bg-white/[0.04] dark:text-white/90">
                                <span className="size-1.5 bg-[#FA5D19]" aria-hidden="true" />
                                {give}
                            </li>
                        ))}
                        <li className="ml-auto">
                            <a href={modulePath(current.page)} className="inline-flex items-center gap-1.5 text-xs font-medium text-label-1 underline-offset-4 hover:text-[#FA5D19] hover:underline">
                                {__('Find out more')}<ArrowRight className="size-3.5" aria-hidden />
                            </a>
                        </li>
                    </ul>
                </div>
                </div>
            </div>
        </section>
    );
}
