import { useEffect, useRef, useState } from 'react';
import { Bell, CalendarClock, Check, Paperclip } from 'lucide-react';
import { __ } from '../../../base/translate';
import { cn } from '../../lib';
import { BracketBadge, CornerBrackets } from './ConversePrimitives';
import { AgentWindow, Bar, Chip, Wave, ink, paper } from './ProductionVignettes';

const HEADER = 56;

function AskDrawing() {
    return (
        <div className="grid gap-3">
            <p className="w-fit max-w-full rounded-2xl rounded-br-md bg-[#F1F0EB] px-4 py-3 text-[15px] font-medium leading-snug text-[#111111] dark:bg-white/[0.07] dark:text-[#F5F5F4]">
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
                    <Check className="size-3.5 text-[#FA5D19]" />
                    <Bar w={w} />
                </div>
            ))}
            <span className="mini-in mt-1 w-fit bg-[#FA5D19] px-4 py-2 font-mono text-[10px] font-medium uppercase tracking-[0.08em] text-white" style={{ animationDelay: '1500ms' }}>
                {__('Validate the scenario')}
            </span>
        </div>
    );
}

function EditDrawing() {
    const track = (label, children) => (
        <div className="flex items-center gap-3">
            <span className="w-20 shrink-0 font-mono text-[10px] uppercase tracking-[0.08em] text-[#66645E] dark:text-[#A1A1AA]">{label}</span>
            <div className="flex min-w-0 flex-1 items-center gap-1">{children}</div>
        </div>
    );
    return (
        <div className="relative grid gap-3">
            {track(__('Video'), <><span className="h-5 flex-[3] rounded-sm bg-[#FA5D19]" /><span className={cn('h-5 flex-[2] rounded-sm', ink)} /><span className={cn('h-5 flex-[4] rounded-sm', ink)} /></>)}
            {track(__('Voice'), <Wave bars={30} className="h-5" />)}
            {track(__('Subtitles'), <><span className={cn('h-2 flex-[2] rounded-full', ink)} /><span className={cn('h-2 flex-[3] rounded-full', ink)} /><span className={cn('h-2 flex-[2] rounded-full', ink)} /><span className="flex-[2]" /></>)}
            <div className="absolute inset-y-0 left-[92px] right-0"><span className="mini-progress block h-full border-r border-[#FA5D19]" /></div>
        </div>
    );
}

function PublishDrawing() {
    return (
        <div className="grid gap-4">
            <div className={cn('flex items-center gap-3 rounded-lg border p-3', paper)}>
                <span className="flex size-10 shrink-0 items-center justify-center rounded-md bg-[#111111] dark:bg-white/10"><span className="size-0 border-y-[5px] border-l-[8px] border-y-transparent border-l-[#FA5D19]" /></span>
                <div className="grid flex-1 gap-2"><Bar w="70%" /><Bar w="40%" /></div>
                <span className="font-mono text-[10px] uppercase tracking-[0.08em] text-[#FA5D19]">{__('Published')}</span>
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

function Stage({ Drawing }) {
    return (
        <div aria-hidden="true" className="landing-dots select-none rounded-xl border border-[#E5E4DF] bg-[#F8F7F4] p-4 sm:p-8 dark:border-white/[0.08] dark:bg-[#0B0B0C]">
            <div className="mini-in relative mx-auto max-w-md border border-[#E5E4DF] bg-white p-5 sm:p-7 dark:border-white/[0.1] dark:bg-[#121214]">
                <CornerBrackets />
                <Drawing />
            </div>
        </div>
    );
}

/**
 * Section 4 — How it works. On a wide page the section is pinned: the scroll walks through the five steps, the
 * drawing on the right follows. On a narrow one, the five steps simply follow each other.
 */
export function ConverseSteps() {
    const items = steps();
    const track = useRef(null);
    const [wide, setWide] = useState(() => window.matchMedia?.('(min-width: 1024px)').matches ?? false);
    const [index, setIndex] = useState(0);

    useEffect(() => {
        const media = window.matchMedia('(min-width: 1024px)');
        const onChange = () => setWide(media.matches);
        media.addEventListener('change', onChange);
        return () => media.removeEventListener('change', onChange);
    }, []);

    useEffect(() => {
        if (!wide) {
            return undefined;
        }
        let frame = 0;
        const place = () => {
            frame = 0;
            const box = track.current.getBoundingClientRect();
            const run = box.height - (window.innerHeight - HEADER);
            const progress = run > 0 ? Math.max(0, Math.min(0.999, (HEADER - box.top) / run)) : 0;
            setIndex(Math.floor(progress * items.length));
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
    }, [wide, items.length]);

    /** A click on a step scrolls to the part of the section that shows it. */
    const go = (i) => {
        const box = track.current.getBoundingClientRect();
        const run = box.height - (window.innerHeight - HEADER);
        window.scrollTo({ top: window.scrollY + box.top - HEADER + (run * (i + 0.5)) / items.length, behavior: 'smooth' });
    };

    const head = (
        <div className="flex flex-col gap-5">
            <BracketBadge>{__('How it works')}</BracketBadge>
            <h2 className="text-3xl font-semibold leading-[1.08] tracking-[-0.035em] text-[#111111] sm:text-5xl dark:text-[#F5F5F4]">
                {__('You decide in the chat.')}{' '}
                <span className="text-[#FA5D19]">{__('The agent does the rest.')}</span>
            </h2>
            <p className="max-w-xl text-sm leading-7 text-[#66645E] sm:text-base dark:text-[#A1A1AA]">
                {__('Nobody redoes the task in front of a recorder. You write what you want, you validate the scenario, and the agent replays exactly what was validated.')}
            </p>
        </div>
    );

    const number = (i) => <span className="font-mono text-[11px] text-[#FA5D19]">0{i + 1}</span>;

    return (
        <section className="bg-[#F8F7F4] text-[#111111] dark:bg-[#0A0A0B] dark:text-[#F5F5F4]" data-testid="landing-steps">
            {wide ? (
                <div ref={track} className="mx-auto max-w-6xl border-x border-[#E5E4DF] dark:border-white/[0.08]" style={{ height: `${items.length * 70 + 100}svh` }}>
                    <div className="sticky grid grid-cols-2 items-center gap-12 px-8" style={{ top: HEADER, height: `calc(100svh - ${HEADER}px)` }}>
                        <div className="flex flex-col gap-8">
                            {head}
                            <ol className="grid">
                                {items.map(({ title, text }, i) => {
                                    const on = i === index;
                                    return (
                                        <li key={title} className={cn('border-l-2 transition-colors duration-300', on ? 'border-[#FA5D19]' : 'border-[#E5E4DF] dark:border-white/[0.1]')}>
                                            <button type="button" onClick={() => go(i)} aria-current={on ? 'step' : undefined} className="grid w-full gap-1 whitespace-normal py-2.5 pl-5 text-left">
                                                <span className={cn('flex items-baseline gap-3 text-base font-semibold tracking-tight transition-colors duration-300', !on && 'text-[#66645E] dark:text-[#A1A1AA]')}>
                                                    {number(i)}{title}
                                                </span>
                                                <span className={cn('grid transition-[grid-template-rows,opacity] duration-300', on ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0')}>
                                                    <span className="overflow-hidden pl-8 text-sm leading-6 text-[#66645E] dark:text-[#A1A1AA]">{text}</span>
                                                </span>
                                            </button>
                                        </li>
                                    );
                                })}
                            </ol>
                        </div>
                        <Stage key={index} Drawing={items[index].Drawing} />
                    </div>
                </div>
            ) : (
                <div className="mx-auto grid max-w-6xl gap-10 border-x border-[#E5E4DF] px-4 py-16 sm:px-8 sm:py-24 dark:border-white/[0.08]">
                    {head}
                    <ol className="grid gap-10">
                        {items.map(({ title, text, Drawing }, i) => (
                            <li key={title} className="grid gap-4">
                                <div className="grid gap-1">
                                    <span className="flex items-baseline gap-3 text-lg font-semibold tracking-tight">{number(i)}{title}</span>
                                    <span className="text-sm leading-6 text-[#66645E] dark:text-[#A1A1AA]">{text}</span>
                                </div>
                                <Stage Drawing={Drawing} />
                            </li>
                        ))}
                    </ol>
                </div>
            )}
        </section>
    );
}
