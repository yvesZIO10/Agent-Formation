import { useEffect, useRef, useState } from 'react';
import { Film, GraduationCap, Radio, Volume2, VolumeX } from 'lucide-react';
import { __ } from '../../../base/translate';
import { cn } from '../../lib';
import { BracketBadge } from './ConversePrimitives';
import { useEpisode } from './story/useEpisode';
import { SOUND_EVENT, pageActivated, soundOn, write as writeSound } from './story/sound';

const HOLD_MS = 1400; // the result stays on screen this long after the episode (and its voice) ends, then the tabs turn

const productions = () => [
    {
        id: 'capsule',
        icon: Film,
        label: __('Video capsule'),
        text: __('An animated capsule, written, voiced and edited from your brief.'),
        gives: [__('Animated scenes'), __('Voice-over'), __('Music'), __('16:9, 1:1 and 9:16')],
        work: __('The agent edits'),
    },
    {
        id: 'webinar',
        icon: Radio,
        label: __('Live webinar'),
        text: __('One live agent presents, answers by voice and gives the floor in turn.'),
        gives: [__('Registration page'), __('Calendar invite'), __('Reminders'), __('Raised-hand queue')],
        work: __('The agent speaks'),
    },
    {
        id: 'course',
        icon: GraduationCap,
        label: __('Full course'),
        text: __('The whole programme: modules, lessons, quizzes and the certificate.'),
        gives: [__('Modules and lessons'), __('Quizzes'), __('Certificate'), __('SCORM export')],
        work: __('The agent builds'),
    },
];

/**
 * « And also » — the other productions of the same chat (the filmed tutorial is the whole page above), as tabs, each told as a short episode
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
    const [beat, setBeat] = useState(0);
    const [ended, setEnded] = useState(false);
    const timer = useRef(null); // the selected tab's timer, filled as the episode plays
    const [sound, setSound] = useState(soundOn);
    const [active, setActive] = useState(pageActivated);
    useEffect(() => {
        const sync = () => { setSound(soundOn()); setActive(pageActivated()); };
        window.addEventListener(SOUND_EVENT, sync);
        ['pointerdown', 'keydown', 'touchend'].forEach((e) => window.addEventListener(e, sync, { passive: true }));
        return () => {
            window.removeEventListener(SOUND_EVENT, sync);
            ['pointerdown', 'keydown', 'touchend'].forEach((e) => window.removeEventListener(e, sync));
        };
    }, []);
    const speaking = sound && active; // the voice can speak: before a first gesture, or turned off, the button calls

    useEffect(() => {
        // on screen = a third of the episode visible, whatever the height of the window
        const io = new IntersectionObserver(([entry]) => setSeen(entry.isIntersecting), { threshold: 0.35 });
        io.observe(canvas.current);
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
    useEpisode(canvas, current.id, {
        playing: seen,
        onBeat: setBeat,
        onEnd: () => setEnded(true),
        onProgress: (p) => timer.current?.style.setProperty('--p', String(p)),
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
                            {__('A video capsule, a live webinar or a whole course: you describe it the same way, you validate it the same way.')}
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
                        <button
                            type="button"
                            onClick={() => writeSound(speaking ? 'off' : null)}
                            aria-pressed={speaking}
                            aria-label={speaking ? __('Mute') : __('Turn on sound')}
                            title={speaking ? __('Mute') : __('Turn on sound')}
                            className={cn(
                                'flex items-center justify-center rounded-full transition-colors',
                                speaking
                                    ? 'size-7 text-[#FA5D19] hover:bg-surface'
                                    : 'sound-call h-7 gap-1.5 border border-[#FA5D19]/60 bg-surface px-2.5 text-[11px] font-medium text-label-1',
                            )}
                        >
                            {speaking
                                ? <Volume2 className="size-3.5" aria-hidden />
                                : <><VolumeX className="size-3.5 text-[#FA5D19]" aria-hidden /><span>{__('Turn on sound')}</span></>}
                        </button>
                        </div>
                        <canvas ref={canvas} aria-hidden="true" className="block aspect-[16/10] max-h-[calc(100svh-15rem)] w-full" />
                    </div>
                    <ul className="flex flex-wrap items-center gap-2 px-2 pb-1 pt-3 sm:px-3">
                        <li className="font-mono text-[10px] uppercase tracking-[0.1em] text-label-2 dark:text-label-2">{__('You get')}</li>
                        {current.gives.map((give) => (
                            <li key={give} className="inline-flex items-center gap-1.5 border border-hairline bg-ground px-2.5 py-1 font-mono text-[10px] uppercase tracking-[0.06em] text-label-1 dark:border-white/[0.1] dark:bg-white/[0.04] dark:text-white/90">
                                <span className="size-1.5 bg-[#FA5D19]" aria-hidden="true" />
                                {give}
                            </li>
                        ))}
                    </ul>
                </div>
                </div>
            </div>
        </section>
    );
}
