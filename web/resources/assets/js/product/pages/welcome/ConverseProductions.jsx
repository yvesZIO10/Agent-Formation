import { useEffect, useRef, useState } from 'react';
import { Film, GraduationCap, MonitorSmartphone, Radio } from 'lucide-react';
import { __ } from '../../../base/translate';
import { cn } from '../../lib';
import { BracketBadge } from './ConversePrimitives';
import { CapsuleVignette, CourseVignette, LiveVignette, TutorialVignette } from './ProductionVignettes';

const ROTATE_MS = 9000;

const productions = () => [
    {
        id: 'tutorial',
        icon: MonitorSmartphone,
        label: __('Software tutorial'),
        text: __('The agent opens your software, performs the task and films it.'),
        gives: [__('HD video'), __('Voice-over'), __('Subtitles'), __('PDF guide'), __('Quiz')],
        Screen: TutorialVignette,
    },
    {
        id: 'capsule',
        icon: Film,
        label: __('Video capsule'),
        text: __('An animated capsule, written, voiced and edited from your brief.'),
        gives: [__('Animated scenes'), __('Voice-over'), __('Music'), __('16:9, 1:1 and 9:16')],
        Screen: CapsuleVignette,
    },
    {
        id: 'webinar',
        icon: Radio,
        label: __('Live webinar'),
        text: __('One live agent presents, answers by voice and gives the floor in turn.'),
        gives: [__('Registration page'), __('Calendar invite'), __('Reminders'), __('Raised-hand queue')],
        Screen: LiveVignette,
    },
    {
        id: 'course',
        icon: GraduationCap,
        label: __('Full course'),
        text: __('The whole programme: modules, lessons, quizzes and the certificate.'),
        gives: [__('Modules and lessons'), __('Quizzes'), __('Certificate'), __('SCORM export')],
        Screen: CourseVignette,
    },
];

/**
 * Section 3 — One prompt, four productions: the four modes of the chat as tabs, each told in three drawings
 * (you ask, the agent works, you get). The tabs turn by themselves until someone chooses one.
 */
export function ConverseProductions() {
    const items = productions();
    const [index, setIndex] = useState(0);
    const [auto, setAuto] = useState(() => !(window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false));
    const [seen, setSeen] = useState(false);
    const section = useRef(null);
    const tabs = useRef([]);

    useEffect(() => {
        const io = new IntersectionObserver(([entry]) => setSeen(entry.isIntersecting), { threshold: 0.25 });
        io.observe(section.current);
        return () => io.disconnect();
    }, []);

    useEffect(() => {
        if (!auto || !seen) {
            return undefined;
        }
        const timer = window.setTimeout(() => setIndex((i) => (i + 1) % items.length), ROTATE_MS);
        return () => window.clearTimeout(timer);
    }, [auto, seen, index, items.length]);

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
    const Screen = current.Screen;

    return (
        <section
            ref={section}
            className="bg-[#F8F7F4] text-[#111111] dark:bg-[#0A0A0B] dark:text-[#F5F5F4]"
            id="productions" data-testid="landing-productions"
        >
            <div className="mx-auto max-w-6xl border-x border-[#E5E4DF] px-4 py-16 sm:px-8 sm:py-24 dark:border-white/[0.08]">
                <div className="mb-12 grid gap-8 lg:grid-cols-12 lg:items-end">
                    <div className="flex flex-col gap-5 lg:col-span-7">
                        <BracketBadge>{__('One prompt, four productions')}</BracketBadge>
                        <h2 className="text-3xl font-semibold leading-[1.08] tracking-[-0.035em] text-[#111111] sm:text-5xl dark:text-[#F5F5F4]">
                            {__('Say what you need,')}{' '}
                            <span className="text-[#FA5D19]">{__('it gets produced.')}</span>
                        </h2>
                    </div>
                    <div className="lg:col-span-5 lg:text-right">
                        <p className="text-sm leading-7 text-[#66645E] sm:text-base dark:text-[#A1A1AA]">
                            {__('The same chat makes a filmed tutorial, an animated capsule, a live webinar or a whole course. Pick a mode, describe, validate.')}
                        </p>
                    </div>
                </div>

                <div role="tablist" aria-label={__('The four productions')} className="grid grid-cols-2 gap-px overflow-hidden rounded-t-2xl border border-b-0 border-[#E5E4DF] bg-[#E5E4DF] lg:grid-cols-4 dark:border-white/[0.1] dark:bg-white/[0.1]">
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
                                        ? 'bg-white dark:bg-[#121214]'
                                        : 'bg-[#F8F7F4] hover:bg-white dark:bg-[#0A0A0B] dark:hover:bg-[#121214]',
                                )}
                            >
                                <span className={cn('inline-flex items-center gap-2 font-mono text-[11px] font-medium uppercase tracking-[0.08em]', selected ? 'text-[#111111] dark:text-white' : 'text-[#66645E] dark:text-[#A1A1AA]')}>
                                    <Icon className={cn('size-4', selected && 'text-[#FA5D19]')} aria-hidden />
                                    {label}
                                </span>
                                <span className="hidden text-sm leading-6 text-[#66645E] sm:block dark:text-[#A1A1AA]">{text}</span>
                                <span className="absolute inset-x-0 bottom-0 h-0.5" aria-hidden="true">
                                    {selected && (
                                        <span
                                            key={auto && seen ? `timer-${index}` : 'still'}
                                            className={cn('block h-full bg-[#FA5D19]', auto && seen ? 'landing-tab-timer' : 'w-full')}
                                            style={auto && seen ? { animationDuration: `${ROTATE_MS}ms` } : undefined}
                                        />
                                    )}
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
                    className="landing-spot rounded-b-2xl border border-[#E5E4DF] bg-white p-2 sm:p-3 dark:border-white/[0.1] dark:bg-[#121214]"
                >
                    <p className="sr-only">{current.text}</p>
                    <p className="px-2 pb-3 pt-1 text-sm leading-6 text-[#66645E] sm:hidden dark:text-[#A1A1AA]">{current.text}</p>
                    <div key={current.id} className={cn('landing-dots rounded-xl border border-[#E5E4DF] bg-[#F8F7F4] p-3 sm:p-6 dark:border-white/[0.08] dark:bg-[#0B0B0C]', !seen && 'mini-paused')}>
                        <Screen />
                    </div>
                    <ul className="flex flex-wrap items-center gap-2 px-2 pb-1 pt-3 sm:px-3">
                        <li className="font-mono text-[10px] uppercase tracking-[0.1em] text-[#66645E] dark:text-[#A1A1AA]">{__('You get')}</li>
                        {current.gives.map((give) => (
                            <li key={give} className="inline-flex items-center gap-1.5 border border-[#E5E4DF] bg-[#F8F7F4] px-2.5 py-1 font-mono text-[10px] uppercase tracking-[0.06em] text-[#111111] dark:border-white/[0.1] dark:bg-white/[0.04] dark:text-white/90">
                                <span className="size-1.5 bg-[#FA5D19]" aria-hidden="true" />
                                {give}
                            </li>
                        ))}
                    </ul>
                </div>
            </div>
        </section>
    );
}
