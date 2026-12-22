import { useEffect, useRef, useState } from 'react';
import { IconBell as Bell, IconCalendarTime as CalendarClock, IconCheck as Check, IconPaperclip as Paperclip } from '@tabler/icons-react';
import { __ } from '../../../base/translate';
import { cn } from '../../lib';
import { BracketBadge, CornerBrackets, DottedFrameCard } from './ConversePrimitives';
import { AgentWindow, Bar, Chip, Wave, ink, paper } from './ProductionVignettes';

function AskDrawing() {
    return (
        <div className="grid gap-3">
            <p className="w-fit max-w-full rounded-2xl rounded-br-md bg-[var(--ds-surface-2)] px-4 py-3 text-[15px] font-medium leading-snug text-[var(--ds-text-primary)] dark:bg-white/[0.07] dark:text-[var(--ds-text-primary)]">
                {__('Film how to enter a supplier invoice.')}
            </p>
            <div className="mini-in flex flex-wrap gap-1.5" style={{ animationDelay: '500ms' }}><Chip icon={Paperclip}>{__('Or drop a procedure')}</Chip></div>
        </div>
    );
}

function ScenarioDrawing() {
    return (
        <div className="grid gap-2">
            {['72%', '58%', '66%', '44%'].map((w, i) => (
                <div key={w} className={cn('mini-in flex h-9 items-center gap-3 rounded-md border px-3', paper)} style={{ animationDelay: `${200 + i * 300}ms` }}>
                    <Check className="size-3.5 text-[var(--ds-brand)]" />
                    <Bar w={w} />
                </div>
            ))}
            <span className="mini-in mt-1 w-fit bg-[var(--ds-brand)] px-4 py-2 font-mono text-[10px] font-medium uppercase tracking-[0.08em] text-white" style={{ animationDelay: '1500ms' }}>
                {__('Validate the scenario')}
            </span>
        </div>
    );
}

function EditDrawing() {
    const track = (label, children) => (
        <div className="flex items-center gap-3">
            <span className="w-20 shrink-0 font-mono text-[10px] uppercase tracking-[0.08em] text-[var(--ds-text-secondary)] dark:text-[var(--ds-text-secondary)]">{label}</span>
            <div className="flex min-w-0 flex-1 items-center gap-1">{children}</div>
        </div>
    );
    return (
        <div className="relative grid gap-3">
            {track(__('Video'), <><span className="h-5 flex-[3] rounded-sm bg-[var(--ds-brand)]" /><span className={cn('h-5 flex-[2] rounded-sm', ink)} /><span className={cn('h-5 flex-[4] rounded-sm', ink)} /></>)}
            {track(__('Voice'), <Wave bars={30} className="h-5" />)}
            {track(__('Subtitles'), <><span className={cn('h-2 flex-[2] rounded-full', ink)} /><span className={cn('h-2 flex-[3] rounded-full', ink)} /><span className={cn('h-2 flex-[2] rounded-full', ink)} /><span className="flex-[2]" /></>)}
            <div className="absolute inset-y-0 left-[92px] right-0"><span className="mini-progress block h-full border-r border-[var(--ds-brand)]" /></div>
        </div>
    );
}

function PublishDrawing() {
    return (
        <div className="grid gap-4">
            <div className={cn('flex items-center gap-3 rounded-lg border p-3', paper)}>
                <span className="flex size-10 shrink-0 items-center justify-center rounded-md bg-[var(--ds-text-primary)] dark:bg-white/10"><span className="size-0 border-y-[5px] border-l-[8px] border-y-transparent border-l-[var(--ds-brand)]" /></span>
                <div className="grid flex-1 gap-2"><Bar w="70%" /><Bar w="40%" /></div>
                <span className="font-mono text-[10px] uppercase tracking-[0.08em] text-[var(--ds-brand)]">{__('Published')}</span>
            </div>
            <div className="flex items-center gap-2">
                {[0, 1, 2, 3, 4].map((i) => (
                    <span key={i} className={cn('mini-in size-8 rounded-full', ink)} style={{ animationDelay: `${400 + i * 150}ms` }} />
                ))}
            </div>
            <div className="flex flex-wrap gap-1.5"><Chip icon={CalendarClock}>{__('Due date')}</Chip><Chip icon={Bell}>{__('Reminders')}</Chip></div>
        </div>
    );
}

const steps = () => [
    { title: __('Ask for it'), text: __('Write the task in the chat, or drop an existing procedure in Word or PDF.'), Drawing: AskDrawing },
    { title: __('Validate its scenario'), text: __('The steps, the test data and the voice-over text, to correct in one sentence.'), Drawing: ScenarioDrawing },
    { title: __('The agent rehearses, then films'), text: __('A rehearsal off camera, then one continuous take with natural gestures.'), Drawing: AgentWindow },
    { title: __('The editing does itself'), text: __('Zooms on the clicks, voice-over, subtitles, chapters and the written guide.'), Drawing: EditDrawing },
    { title: __('Publish and assign'), text: __('Put the video in a course, add the quiz, choose the teams and the due date.'), Drawing: PublishDrawing },
];

/** The drawing of a step, on its dotted stage. Its pieces wait, then enter once the thread has reached the step. */
function Stage({ Drawing, shown }) {
    return (
        <DottedFrameCard
            aria-hidden="true"
            padding="lg"
            className={cn('select-none transition-transform duration-500 ease-out hover:-translate-y-1', !shown && 'mini-wait')}
            innerClassName="mx-auto max-w-md p-5 sm:p-7"
        >
            <CornerBrackets accent={shown} />
            <Drawing />
        </DottedFrameCard>
    );
}

/**
 * Section 4 — How it works: a thread runs down the page and draws itself with the scroll. Each step it reaches
 * lights up and brings its drawing in, from one side then the other. Nothing is pinned: the page scrolls as usual.
 */
export function ConverseSteps() {
    const items = steps();
    const thread = useRef(null);
    const nodes = useRef([]);
    const still = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false;
    const [reached, setReached] = useState(() => (still() ? items.length : 0));

    useEffect(() => {
        const el = thread.current;
        if (!el || still()) {
            return undefined;
        }
        let frame = 0;
        const place = () => {
            frame = 0;
            const box = el.getBoundingClientRect();
            // The tip of the thread sits at 62 % of the window: what is above it has been reached.
            const tip = Math.max(0, Math.min(box.height, window.innerHeight * 0.62 - box.top));
            el.style.setProperty('--tip', `${tip}px`);
            const count = nodes.current.filter((node) => node && node.getBoundingClientRect().top - box.top <= tip).length;
            // A step once reached stays: going back up does not undo the page.
            setReached((before) => Math.max(before, count));
        };
        const onScroll = () => {
            frame = frame || window.requestAnimationFrame(place);
        };
        place();
        window.addEventListener('scroll', onScroll, { passive: true });
        window.addEventListener('resize', onScroll, { passive: true });
        return () => {
            window.removeEventListener('scroll', onScroll);
            window.removeEventListener('resize', onScroll);
            window.cancelAnimationFrame(frame);
        };
    }, []);

    const enter = 'transition-[opacity,transform] duration-700 ease-out motion-reduce:transition-none';

    return (
        <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]" id="comment-ca-marche" data-testid="landing-steps">
            <div className="mx-auto max-w-6xl px-4 py-16 sm:px-8 sm:py-24">
                <div className="mb-16 grid gap-8 lg:grid-cols-12 lg:items-end">
                    <div className="flex flex-col gap-5 lg:col-span-7">
                        <BracketBadge>{__('How it works')}</BracketBadge>
                        <h2 className="font-editorial text-3xl font-medium leading-[1.08] tracking-[-0.02em] text-[var(--ds-text-primary)] sm:text-5xl">
                            {__('You describe.')}{' '}
                            <span className="text-[var(--ds-brand)]">{__('The agent films, edits and writes.')}</span>
                        </h2>
                    </div>
                    <div className="lg:col-span-5 lg:text-right">
                        <p className="text-sm leading-7 text-[var(--ds-text-secondary)] sm:text-base dark:text-[var(--ds-text-secondary)]">
                            {__('Nobody redoes the task in front of a recorder. You write what you want, you validate the scenario, and the agent replays exactly what was validated.')}
                        </p>
                    </div>
                </div>

                <div ref={thread} className="relative">
                    {/* The thread: a rail, the part already drawn, and its glowing tip. */}
                    <div aria-hidden="true" className="pointer-events-none absolute inset-y-0 left-[5px] w-px bg-[var(--ds-border-divider)] lg:left-1/2 dark:bg-white/[0.1]">
                        <span className="absolute inset-x-0 top-0 bg-[var(--ds-brand)]" style={{ height: 'var(--tip, 0px)' }} />
                        <span className="absolute left-1/2 size-2.5 -translate-x-1/2 -translate-y-1/2 rounded-full bg-[var(--ds-brand)] shadow-[0_0_16px_4px_rgba(250,93,25,0.55)]" style={{ top: 'var(--tip, 0px)' }}>
                            <span className="mini-ring absolute inset-0 rounded-full border border-[var(--ds-brand)]" />
                        </span>
                    </div>

                    <ol className="grid gap-16 lg:gap-24">
                        {items.map(({ title, text, Drawing }, i) => {
                            const on = i < reached;
                            const flip = i % 2 === 1;
                            return (
                                <li
                                    key={title}
                                    aria-current={on && i === reached - 1 ? 'step' : undefined}
                                    className="relative grid items-center gap-6 pl-8 lg:grid-cols-2 lg:gap-24 lg:pl-0"
                                >
                                    <span
                                        ref={(el) => { nodes.current[i] = el; }}
                                        aria-hidden="true"
                                        className={cn(
                                            'absolute left-0 top-3 size-[11px] rotate-45 border transition-colors duration-500 lg:left-1/2 lg:top-1/2 lg:-translate-x-1/2',
                                            on ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]' : 'border-[var(--ds-border-strong)] bg-[var(--ds-surface-0)]',
                                        )}
                                    />
                                    <div className={cn('grid gap-3', enter, flip && 'lg:order-2', on ? 'translate-y-0 opacity-100' : 'translate-y-6 opacity-0')}>
                                        <span className={cn('font-editorial text-6xl italic leading-none transition-colors duration-700 sm:text-7xl', on ? 'text-[var(--ds-brand)]' : 'text-[var(--ds-text-primary)]/15 dark:text-white/15')}>
                                            0{i + 1}
                                        </span>
                                        <h3 className="text-2xl font-semibold tracking-tight text-[var(--ds-text-primary)] sm:text-3xl dark:text-[var(--ds-text-primary)]">{title}</h3>
                                        <p className="max-w-md text-sm leading-7 text-[var(--ds-text-secondary)] sm:text-base dark:text-[var(--ds-text-secondary)]">{text}</p>
                                    </div>
                                    <div className={cn(enter, 'delay-150', on ? 'translate-x-0 opacity-100' : cn('opacity-0', flip ? 'lg:-translate-x-10' : 'lg:translate-x-10'))}>
                                        <Stage Drawing={Drawing} shown={on} />
                                    </div>
                                </li>
                            );
                        })}
                    </ol>
                </div>
            </div>
        </section>
    );
}
