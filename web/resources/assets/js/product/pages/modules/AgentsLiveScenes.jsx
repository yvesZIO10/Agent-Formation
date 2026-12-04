import { useEffect, useRef, useState } from 'react';
import { Bell, Check, Hand, MousePointer2, Play, RotateCcw, UserRound } from 'lucide-react';
import { __ } from '../../../base/translate';
import { cn } from '../../lib';
import { Button } from '../../ui/button';
import { Input } from '../../ui/input';
import { Badge } from '../../ui/misc';
import { Switch } from '../../ui/switch';
import { BracketBadge } from '../welcome/ConversePrimitives';

// The interactive scenes of the Agents Live page. Each one is the film's moment, drawn by the page in the same
// language (the orange orb is the agent, the rest is quiet), and each one can take the visitor back to the film.
const FILM = { problem: 0, register: 15.4, live: 20.0, hand: 24.6, replay: 31.4, demo: 35.4, day: 39.7 };
const still = () => window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false;
const wrap = 'mx-auto max-w-6xl px-4 py-16 sm:px-8 sm:py-24';
const h2 = 'font-editorial text-3xl font-medium leading-[1.08] tracking-[-0.02em] text-label-1 sm:text-5xl';
const card = 'rounded-2xl border border-hairline bg-surface dark:border-white/[0.1]';
const mono = 'font-mono text-[10px] uppercase tracking-[0.1em]';

/** true once the element has been seen (and, with `live`, while it is on screen) */
function useSeen(ref, { live = false, threshold = 0.3 } = {}) {
    const [seen, setSeen] = useState(false);
    useEffect(() => {
        const io = new IntersectionObserver(([e]) => {
            if (e.isIntersecting) { setSeen(true); if (!live) io.disconnect(); } else if (live) setSeen(false);
        }, { threshold });
        io.observe(ref.current);
        return () => io.disconnect();
    }, [live, threshold]);
    return seen;
}

/** rises into place the first time it is seen */
export function Reveal({ children, delay = 0, className }) {
    const ref = useRef(null), seen = useSeen(ref, { threshold: 0.15 });
    return (
        <div ref={ref} className={cn('transition-all duration-700 ease-[cubic-bezier(.2,.7,.2,1)] motion-reduce:transition-none', seen ? 'translate-y-0 opacity-100' : 'translate-y-8 opacity-0 motion-reduce:translate-y-0 motion-reduce:opacity-100', className)} style={{ transitionDelay: `${delay}ms` }}>
            {children}
        </div>
    );
}

function SeeInFilm({ at, onSeek, label }) {
    return (
        <Button variant="ghost" size="sm" onClick={() => onSeek(at)} className="-ml-3 self-start">
            <Play className="fill-current text-[#FA5D19]" aria-hidden />{label ?? __('See this moment in the film')}
        </Button>
    );
}

/** the agent: an orange orb that breathes while it speaks */
function Orb({ size = 64, speaking = true, dim = false }) {
    return (
        <span className={cn('relative inline-flex shrink-0 items-center justify-center rounded-full bg-[#FA5D19] transition-opacity duration-500', dim && 'opacity-40')} style={{ width: size, height: size }}>
            {speaking && <span className="absolute inset-0 animate-ping rounded-full bg-[#FA5D19]/30 motion-reduce:hidden" aria-hidden />}
            <span className="flex items-end gap-[3px]" aria-hidden>
                {[0, 1, 2, 3, 4].map((i) => (
                    <span key={i} className={cn('w-[3px] rounded-full bg-white', speaking && 'al-bar')} style={{ height: speaking ? size * (0.14 + (i % 3) * 0.08) : 3, animationDelay: `${i * 0.11}s` }} />
                ))}
            </span>
        </span>
    );
}

// ───────────────────────── 1. the problem, and the switch ─────────────────────────

/**
 * The same course three times a day. Without the agent, one room has its trainer and the others wait; switch the
 * agent on and every room goes live. It switches itself once, the first time it is seen; then it is the visitor's.
 */
export function ProblemSwitch({ page, onSeek }) {
    const ref = useRef(null), seen = useSeen(ref, { threshold: 0.45 });
    const [agent, setAgent] = useState(false);
    const touched = useRef(false);
    useEffect(() => {
        if (!seen || touched.current) return undefined;
        const id = window.setTimeout(() => { if (!touched.current) setAgent(true); }, 1800);
        return () => window.clearTimeout(id);
    }, [seen]);
    const pick = (v) => { touched.current = true; setAgent(v); };
    const rooms = ['09:00', '14:00', '22:00'];

    return (
        <section className="bg-surface text-label-1">
            <div className={cn(wrap, 'flex flex-col gap-12')}>
                <Reveal className="flex flex-col items-start gap-5 lg:flex-row lg:items-end lg:justify-between">
                    <div className="flex max-w-2xl flex-col gap-4">
                        <BracketBadge>{__('Today')}</BracketBadge>
                        <h2 className={h2}>{__('The same course, three times a day.')} <span className="text-label-3">{__('One trainer.')}</span></h2>
                        <p className="text-sm leading-7 text-label-2 sm:text-base">{page.problem.join(' ')}</p>
                    </div>
                    {/* the switch: the product's own */}
                    <label className="flex shrink-0 cursor-pointer items-center gap-3 text-sm font-medium">
                        <span className={cn('transition-colors', agent ? 'text-label-3' : 'text-label-1')}>{__('Without agent')}</span>
                        <Switch checked={agent} onCheckedChange={pick} aria-label={__('With Agents Live')} />
                        <span className={cn('transition-colors', agent ? 'text-[#FA5D19]' : 'text-label-3')}>{__('With Agents Live')}</span>
                    </label>
                </Reveal>

                <div ref={ref} className="grid gap-4 md:grid-cols-3">
                    {rooms.map((hour, i) => {
                        const live = agent || i === 0;
                        const status = agent ? __('Live · agent') : i === 0 ? __('In progress · trainer') : __('Waiting for a trainer');
                        return (
                            <Reveal key={hour} delay={i * 120}>
                                <div className={cn(card, 'relative flex h-full flex-col gap-6 overflow-hidden p-5 transition-colors duration-700', agent && 'border-[#FA5D19]/40 dark:border-[#FA5D19]/40')}>
                                    <div className="flex items-center justify-between">
                                        <span className="font-mono text-sm text-label-1">{hour}</span>
                                        <Badge variant={live ? 'default' : 'outline'} className={cn('gap-1.5 transition-colors duration-500', agent && 'bg-[#FA5D19]/10 text-[#FA5D19]')}>
                                            {live && <span className={cn('size-1.5 rounded-full', agent ? 'animate-pulse bg-[#FA5D19]' : 'bg-label-2')} />}{status}
                                        </Badge>
                                    </div>
                                    {/* who stands in front of the room */}
                                    <div className="relative flex h-24 items-center justify-center">
                                        <span className={cn('absolute transition-all duration-700', agent ? 'scale-100 opacity-100' : 'scale-50 opacity-0')} style={{ transitionDelay: agent ? `${150 + i * 160}ms` : '0ms' }}>
                                            <Orb size={72} speaking={agent} />
                                        </span>
                                        <span className={cn('absolute flex flex-col items-center gap-1 transition-all duration-500', !agent && i === 0 ? 'opacity-100' : 'translate-y-3 opacity-0')}>
                                            <UserRound className="size-12 text-label-1" strokeWidth={1.5} aria-hidden />
                                            <span className={cn(mono, 'text-label-3')}>{__('Trainer')}</span>
                                        </span>
                                        <span className={cn('absolute flex gap-3 transition-all duration-500', !agent && i > 0 ? 'opacity-100' : 'scale-75 opacity-0')}>
                                            {[0, 1, 2].map((k) => <span key={k} className="al-bob font-editorial text-4xl text-label-3" style={{ animationDelay: `${k * 0.25 + i * 0.1}s` }}>?</span>)}
                                        </span>
                                    </div>
                                    {/* the participants: they light up when someone hosts them */}
                                    <div className="grid grid-cols-6 gap-2">
                                        {[0, 1, 2, 3, 4, 5].map((k) => (
                                            <span key={k} className={cn('flex aspect-square items-center justify-center rounded-lg border transition-all duration-500', live ? 'border-label-1/15 bg-ground text-label-1' : 'border-dashed border-label-1/15 text-label-3')} style={{ transitionDelay: `${(agent ? 300 + i * 160 : 0) + k * 45}ms` }}>
                                                <UserRound className="size-3.5" strokeWidth={1.75} aria-hidden />
                                            </span>
                                        ))}
                                    </div>
                                </div>
                            </Reveal>
                        );
                    })}
                </div>
                <SeeInFilm at={FILM.problem} onSeek={onSeek} />
            </div>
        </section>
    );
}

// ───────────────────────── 2. one session, told as you scroll ─────────────────────────

/** registering: a name typed, the counter climbs, the invitation lands in the calendar, the reminders follow */
function RegisterScene({ active }) {
    const [name, setName] = useState('');
    const [count, setCount] = useState(47);
    const [done, setDone] = useState(false);
    const [reminders, setReminders] = useState(0);
    const touched = useRef(false), timers = useRef([]);
    const later = (fn, ms) => timers.current.push(window.setTimeout(fn, ms));
    useEffect(() => () => timers.current.forEach(window.clearTimeout), []);
    const submit = (who) => {
        if (done || !who.trim()) return;
        setDone(true); setCount((c) => c + 1);
        later(() => setReminders(1), 900); later(() => setReminders(2), 1600);
    };
    const reset = () => { timers.current.forEach(window.clearTimeout); timers.current = []; setName(''); setDone(false); setReminders(0); setCount(47); };
    // it types by itself the first time, until the visitor takes over
    useEffect(() => {
        if (!active || touched.current || done || still()) return undefined;
        const word = 'Awa'; let i = 0;
        const id = window.setInterval(() => {
            i += 1; setName(word.slice(0, i));
            if (i === word.length) { window.clearInterval(id); later(() => submit(word), 450); }
        }, 220);
        return () => window.clearInterval(id);
    }, [active]);

    return (
        <div className="grid w-full gap-4 sm:grid-cols-[minmax(0,1.1fr)_minmax(0,1fr)]">
            <div className={cn(card, 'flex min-h-[260px] flex-col gap-4 p-5')}>
                <span className={cn(mono, 'text-label-3')}>{__('Registration · Accounting onboarding')}</span>
                <div className="flex items-end justify-between">
                    <div>
                        <p className="font-editorial text-xl">{__('Accounting onboarding')}</p>
                        <p className={cn(mono, 'mt-1 text-label-3')}>{__('Every day · 9 a.m. · live')}</p>
                    </div>
                    <div className="text-right">
                        <span key={count} className="al-flip block font-mono text-4xl font-semibold tabular-nums">{count}</span>
                        <span className={cn(mono, 'text-label-3')}>{__('registered')}</span>
                    </div>
                </div>
                <form className="mt-auto flex gap-2" onSubmit={(e) => { e.preventDefault(); touched.current = true; submit(name); }}>
                    <Input
                        value={name}
                        onChange={(e) => { touched.current = true; setName(e.target.value); }}
                        disabled={done}
                        placeholder={__('Your first name')}
                        aria-label={__('Your first name')}
                        className="min-w-0 flex-1"
                    />
                    {done
                        ? <Button type="button" variant="outline" onClick={reset}><RotateCcw aria-hidden />{__('Again')}</Button>
                        : <Button type="submit" variant="brand">{__('Register')}</Button>}
                </form>
            </div>
            <div className="flex flex-col gap-3">
                <div className={cn(card, 'relative p-4')}>
                    <span className={cn(mono, 'text-label-3')}>{__('Calendar')}</span>
                    <div className="mt-3 grid grid-cols-7 gap-1.5">
                        {Array.from({ length: 21 }, (_, k) => (
                            <span key={k} className={cn('aspect-square rounded-md transition-all duration-500', k === 9 && done ? 'scale-110 bg-[#FA5D19]' : 'bg-label-1/[0.06]')} style={{ transitionDelay: k === 9 ? '450ms' : '0ms' }} />
                        ))}
                    </div>
                    {/* the invitation flies into the calendar */}
                    {done && <span className="al-fly absolute left-1/2 top-1/2 rounded-lg bg-[#FA5D19] px-2.5 py-1 text-[11px] font-medium text-white shadow-lg">{__('Invitation')}</span>}
                </div>
                {[__('Reminder · tomorrow, 9 a.m.'), __('Reminder · in 1 hour')].map((r, k) => (
                    <div key={r} className={cn(card, 'flex items-center gap-3 p-3 transition-all duration-500', reminders > k ? 'translate-y-0 opacity-100' : 'translate-y-3 opacity-0')}>
                        <span className="flex size-7 items-center justify-center rounded-full bg-[#FA5D19] text-white"><Bell className="size-3.5" aria-hidden /></span>
                        <div className="min-w-0">
                            <p className="truncate text-sm font-medium">{r}</p>
                            <p className="truncate text-xs text-label-3">{__('Accounting onboarding · live')}{name ? ` · ${name}` : ''}</p>
                        </div>
                    </div>
                ))}
            </div>
        </div>
    );
}

/** live: the agent presents; raise your hand, you get in line, then the floor, then its answer */
const SEATS = ['AK', 'MS', 'FD', 'YB', null, 'NT', 'LC', 'OD', 'RB'];
function LiveScene() {
    const [step, setStep] = useState('idle'); // idle → queued → floor → answer → idle
    useEffect(() => {
        if (step === 'idle') return undefined;
        const next = { queued: ['floor', 1400], floor: ['answer', 2800], answer: ['idle', 3200] }[step];
        const id = window.setTimeout(() => setStep(next[0]), next[1]);
        return () => window.clearTimeout(id);
    }, [step]);
    const speaks = step !== 'floor';
    const caption = {
        idle: __('The agent is presenting the session.'),
        queued: __('Your hand is up: number 1 in the queue.'),
        floor: __('The agent gives you the floor and listens.'),
        answer: __('The agent answers you, then goes on.'),
    }[step];
    return (
        <div className={cn(card, 'grid h-full gap-4 p-4 sm:grid-cols-[minmax(0,0.9fr)_minmax(0,1.3fr)]')}>
            <div className="flex flex-col items-center justify-center gap-4 rounded-xl bg-ground p-6">
                <span className={cn(mono, 'flex items-center gap-1.5 self-start text-[#FA5D19]')}><span className="size-1.5 animate-pulse rounded-full bg-[#FA5D19]" />{__('Live')}</span>
                <Orb size={88} speaking={speaks} dim={!speaks} />
                <p className="min-h-12 text-center text-sm leading-6 text-label-2" aria-live="polite">{caption}</p>
            </div>
            <div className="flex flex-col gap-3">
                <div className="grid flex-1 grid-cols-3 gap-2">
                    {SEATS.map((s, i) => {
                        const you = s === null, floor = you && step === 'floor', up = you && (step === 'queued' || step === 'floor');
                        return (
                            <div key={i} className={cn('relative flex flex-col items-center justify-center rounded-xl border bg-ground/60 py-3 transition-all duration-300', floor ? 'border-[#FA5D19] shadow-[0_0_0_4px_rgba(250,93,25,0.15)]' : 'border-transparent')}>
                                {up && <span className={cn(mono, 'al-pop absolute -top-2.5 rounded-full border border-[#FA5D19]/60 bg-surface px-2 py-0.5 text-[#FA5D19]')}>{step === 'floor' ? __('Has the floor') : __('Hand raised · no. 1')}</span>}
                                <span className="relative">
                                    <UserRound className={cn('size-7 transition-colors', you ? 'text-[#FA5D19]' : 'text-label-1')} strokeWidth={1.5} aria-hidden />
                                    {up && <Hand className="al-wave absolute -right-3 -top-2 size-4 text-[#FA5D19]" aria-hidden />}
                                </span>
                                <span className={cn(mono, 'mt-1', you ? 'text-[#FA5D19]' : 'text-label-3')}>{you ? __('You') : s}</span>
                            </div>
                        );
                    })}
                </div>
                <Button variant="brand" size="lg" onClick={() => setStep('queued')} disabled={step !== 'idle'}>
                    <Hand aria-hidden />{__('Raise your hand')}
                </Button>
            </div>
        </div>
    );
}

/** the replay, by chapter: click one, the head jumps; left alone, it plays on */
function ReplayScene({ active }) {
    const marks = [__('Opening'), __('Entering an invoice'), __('Credit notes'), __('Your questions')];
    const [k, setK] = useState(0);
    const touched = useRef(false);
    useEffect(() => {
        if (!active || touched.current || still()) return undefined;
        const id = window.setInterval(() => setK((x) => (x + 1) % marks.length), 1700);
        return () => window.clearInterval(id);
    }, [active]);
    return (
        <div className={cn(card, 'flex h-full flex-col gap-4 p-4')}>
            <div className="relative flex flex-1 items-center justify-center gap-6 overflow-hidden rounded-xl bg-ground p-6">
                <span className={cn(mono, 'absolute left-4 top-4 rounded-full border border-hairline px-2 py-0.5 text-label-2')}>{__('Replay')}</span>
                <Orb size={56} speaking={false} dim />
                <div key={k} className="al-pop flex flex-col">
                    <span className="font-mono text-xs text-[#FA5D19]">0{k + 1}</span>
                    <span className="font-editorial text-2xl sm:text-3xl">{marks[k]}</span>
                </div>
            </div>
            <div className="relative h-1 rounded-full bg-label-1/10">
                <span className="absolute inset-y-0 left-0 rounded-full bg-[#FA5D19] transition-all duration-500 ease-[cubic-bezier(.2,.7,.2,1)]" style={{ width: `${(k / (marks.length - 1)) * 100}%` }} />
                {marks.map((m, i) => <span key={m} className={cn('absolute top-1/2 size-2.5 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 transition-colors', i <= k ? 'border-[#FA5D19] bg-[#FA5D19]' : 'border-label-1/20 bg-surface')} style={{ left: `${(i / (marks.length - 1)) * 100}%` }} />)}
            </div>
            <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                {marks.map((m, i) => (
                    <Button key={m} variant={i === k ? 'secondary' : 'ghost'} size="xs" onClick={() => { touched.current = true; setK(i); }} className={cn('justify-start', i === k && 'text-[#FA5D19]')}>
                        <span className="font-mono opacity-60">0{i + 1}</span>{m}
                    </Button>
                ))}
            </div>
        </div>
    );
}

/** demo mode: in your software, the agent's pointer goes to the button, clicks, and your prospects watch */
function DemoScene({ active }) {
    const [beat, setBeat] = useState(0); // 0 start · 1 on the row · 2 on the button · 3 click · 4 done
    const [run, setRun] = useState(0);
    useEffect(() => {
        if (!active) return undefined;
        if (still()) { setBeat(4); return undefined; }
        setBeat(0);
        const ids = [[1, 500], [2, 1500], [3, 2300], [4, 2700]].map(([b, ms]) => window.setTimeout(() => setBeat(b), ms));
        return () => ids.forEach(window.clearTimeout);
    }, [active, run]);
    const at = [['18%', '78%'], ['46%', '52%'], ['84%', '17%'], ['84%', '17%'], ['60%', '62%']][beat];
    return (
        <div className={cn(card, 'flex h-full flex-col gap-3 p-4')}>
            <div className="relative flex-1 overflow-hidden rounded-xl border border-hairline bg-ground dark:border-white/[0.08]">
                <div className="flex h-8 items-center gap-2 border-b border-hairline px-3 dark:border-white/[0.08]">
                    <span className="size-2 rounded-full bg-label-1/20" /><span className={cn(mono, 'text-label-3')}>{__('ERP · Credit notes')}</span>
                    <span className={cn(mono, 'ml-auto rounded-full bg-[#FA5D19] px-2 py-0.5 text-white')}>{__('Demo mode')}</span>
                </div>
                <div className="grid grid-cols-[22%_1fr]">
                    <div className="flex flex-col gap-2 border-r border-hairline p-3 dark:border-white/[0.08]">{[60, 80, 50, 70, 55].map((w, i) => <span key={i} className={cn('h-1.5 rounded-full', i === 1 ? 'bg-[#FA5D19]/60' : 'bg-label-1/10')} style={{ width: `${w}%` }} />)}</div>
                    <div className="flex flex-col gap-2.5 p-3">
                        <div className="flex items-center justify-between"><span className="h-2 w-24 rounded-full bg-label-1/20" /><span className={cn('rounded-md px-2 py-1 text-[10px] font-medium transition-all', beat >= 2 ? 'bg-[#FA5D19] text-white' : 'bg-label-1/10 text-label-2', beat === 3 && 'scale-95')}>{__('Create a credit note')}</span></div>
                        {[0, 1, 2, 3, 4].map((r) => <div key={r} className={cn('grid grid-cols-4 gap-3 rounded px-1 py-1 transition-colors', r === 2 && beat === 1 ? 'bg-[#FA5D19]/10' : '')}>{[0, 1, 2, 3].map((c) => <span key={c} className="h-1.5 rounded-full bg-label-1/10" />)}</div>)}
                    </div>
                </div>
                {/* the agent's work, done */}
                <div className={cn('absolute left-1/2 top-1/2 w-56 -translate-x-1/2 rounded-xl border border-hairline bg-surface p-3 shadow-xl transition-all duration-300 dark:border-white/[0.1]', beat >= 4 ? 'scale-100 opacity-100' : 'scale-90 opacity-0')}>
                    <p className="flex items-center gap-2 text-sm font-medium"><Check className="size-4 text-[#FA5D19]" aria-hidden />{__('Credit note created')}</p>
                    <p className="mt-1 text-xs text-label-3">{__('The agent explains each field as it goes.')}</p>
                </div>
                <MousePointer2 className="absolute size-5 fill-[#FA5D19] text-[#FA5D19] drop-shadow transition-all duration-700 ease-[cubic-bezier(.3,.7,.2,1)]" style={{ left: at[0], top: at[1] }} aria-hidden />
                {beat === 3 && <span className="absolute size-8 -translate-x-1/2 -translate-y-1/2 animate-ping rounded-full bg-[#FA5D19]/40" style={{ left: 'calc(84% + 4px)', top: 'calc(17% + 4px)' }} aria-hidden />}
            </div>
            <div className="flex items-center gap-3">
                <div className="flex -space-x-2">{[0, 1, 2, 3, 4].map((i) => <span key={i} className={cn('flex size-7 items-center justify-center rounded-full border-2 border-surface bg-ground transition-all duration-300', beat >= 1 + (i % 3) ? 'scale-100 opacity-100' : 'scale-50 opacity-0')} style={{ transitionDelay: `${i * 80}ms` }}><UserRound className="size-3.5" aria-hidden /></span>)}</div>
                <span className="text-xs text-label-2">{__('5 prospects are watching')}</span>
                <Button variant="ghost" size="xs" onClick={() => setRun((r) => r + 1)} className="ml-auto"><RotateCcw aria-hidden />{__('Again')}</Button>
            </div>
        </div>
    );
}

/**
 * One session, from the invitation to the replay, told as the visitor scrolls: the words on the left, the scene on
 * the right, pinned, changing with the step being read. On a phone, each scene sits under its words.
 */
export function SessionStory({ page, onSeek }) {
    const steps = [
        { at: FILM.register, title: page.steps[2].title, text: page.steps[2].text, Scene: RegisterScene },
        { at: FILM.hand, title: page.steps[3].title, text: page.steps[3].text, Scene: LiveScene },
        { at: FILM.replay, title: page.steps[4].title, text: page.steps[4].text, Scene: ReplayScene },
        { at: FILM.demo, title: __('Demo mode'), text: __('The agent shows your product on screen while it talks, and answers your prospects.'), Scene: DemoScene },
    ];
    const [active, setActive] = useState(0);
    const refs = useRef([]);
    useEffect(() => {
        const io = new IntersectionObserver((es) => es.forEach((e) => { if (e.isIntersecting) setActive(Number(e.target.dataset.step)); }), { rootMargin: '-45% 0px -45% 0px' });
        refs.current.forEach((el) => el && io.observe(el));
        return () => io.disconnect();
    }, []);
    const wide = typeof window !== 'undefined' && window.matchMedia?.('(min-width: 1024px)').matches;

    return (
        <section className="bg-surface text-label-1">
            <div className={cn(wrap, 'flex flex-col gap-6')}>
                <Reveal className="flex max-w-2xl flex-col gap-4">
                    <BracketBadge>{__('How it works')}</BracketBadge>
                    <h2 className={h2}>{__('A session, from the invitation to the replay.')}</h2>
                    <p className="text-sm leading-7 text-label-2 sm:text-base">{__('Before it, you describe the session and approve the plan the agent proposes. Then:')}</p>
                </Reveal>
                <div className="grid gap-10 lg:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]">
                    <ol className="flex flex-col">
                        {steps.map(({ at, title, text, Scene }, i) => (
                            <li key={title} ref={(el) => { refs.current[i] = el; }} data-step={i} className="flex flex-col gap-4 py-8 lg:min-h-[62vh] lg:justify-center lg:py-0">
                                <div className={cn('flex flex-col gap-3 transition-opacity duration-500 lg:border-l-2 lg:pl-6', active === i ? 'lg:border-[#FA5D19] lg:opacity-100' : 'lg:border-hairline lg:opacity-40')}>
                                    <span className="font-mono text-sm text-[#FA5D19]">0{i + 1}</span>
                                    <h3 className="font-editorial text-2xl sm:text-3xl">{title}</h3>
                                    <p className="max-w-md text-sm leading-7 text-label-2 sm:text-base">{text}</p>
                                    <SeeInFilm at={at} onSeek={onSeek} />
                                </div>
                                {!wide && <div className="min-h-[300px] lg:hidden"><Scene active={active === i} /></div>}
                            </li>
                        ))}
                    </ol>
                    {wide && (
                        <div className="hidden lg:block">
                            <div className="sticky top-28 h-[min(520px,64vh)]">
                                {steps.map(({ title, Scene }, i) => (
                                    <div key={title} className={cn('absolute inset-0 flex items-center transition-all duration-700 ease-[cubic-bezier(.2,.7,.2,1)]', active === i ? 'translate-y-0 scale-100 opacity-100' : i < active ? 'pointer-events-none -translate-y-6 scale-[0.97] opacity-0' : 'pointer-events-none translate-y-6 scale-[0.97] opacity-0')} aria-hidden={active !== i}>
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

// ───────────────────────── 3. day and night ─────────────────────────

/**
 * Twenty-four hours on a dial. The hand turns by itself; point at an hour and it stops there: a session at that
 * hour is live, hosted by the agent; otherwise the next one is shown.
 */
const SESSIONS = [1, 7, 9, 12, 14, 17, 20, 22];
export function DayDial({ page, onSeek }) {
    const ref = useRef(null), dial = useRef(null), seen = useSeen(ref, { live: true, threshold: 0.2 });
    const [hour, setHour] = useState(9);
    const [held, setHeld] = useState(false);
    useEffect(() => {
        if (!seen || held || still()) return undefined;
        let raf, last = performance.now();
        const tick = (now) => { setHour((h) => (h + (now - last) / 450) % 24); last = now; raf = requestAnimationFrame(tick); };
        raf = requestAnimationFrame(tick);
        return () => cancelAnimationFrame(raf);
    }, [seen, held]);
    const point = (e) => {
        const r = dial.current.getBoundingClientRect();
        const a = Math.atan2(e.clientY - (r.top + r.height / 2), e.clientX - (r.left + r.width / 2));
        setHour((((a * 180) / Math.PI + 90 + 360) % 360) / 15);
    };
    const h = Math.floor(hour) % 24;
    const live = SESSIONS.includes(h);
    const next = SESSIONS.find((s) => s > h) ?? SESSIONS[0];
    const R = 130, C = 160;
    const pos = (hh, r) => { const a = ((hh * 15 - 90) * Math.PI) / 180; return [C + r * Math.cos(a), C + r * Math.sin(a)]; };
    const [hx, hy] = pos(hour, R - 18);

    return (
        <section ref={ref} className="bg-surface text-label-1">
            <div className={cn(wrap, 'grid items-center gap-12 lg:grid-cols-2')}>
                <Reveal className="flex flex-col gap-5">
                    <BracketBadge>{__('Day and night')}</BracketBadge>
                    <h2 className={h2}>{__('Morning, noon or midnight.')} <span className="text-[#FA5D19]">{__('Every session has its host.')}</span></h2>
                    <p className="text-sm leading-7 text-label-2 sm:text-base">{__('Put your sessions at the hours that suit your people, even outside office hours: the agent hosts each one live, and the replay stays for the others.')}</p>
                    <ul className="flex flex-wrap gap-2">
                        {page.gives.map((give, i) => (
                            <li key={give} className="al-pop inline-flex items-center gap-2 rounded-full border border-hairline bg-ground px-3.5 py-1.5 text-sm dark:border-white/[0.1]" style={{ animationDelay: `${i * 90}ms` }}>
                                <Check className="size-3.5 text-[#FA5D19]" aria-hidden />{give}
                            </li>
                        ))}
                    </ul>
                    <SeeInFilm at={FILM.day} onSeek={onSeek} />
                </Reveal>
                <Reveal delay={150} className="flex justify-center">
                    <svg
                        ref={dial}
                        viewBox="0 0 320 320"
                        className="w-full max-w-[420px] cursor-crosshair touch-none select-none"
                        onPointerEnter={() => setHeld(true)}
                        onPointerMove={point}
                        onPointerDown={point}
                        onPointerLeave={() => setHeld(false)}
                        role="img"
                        aria-label={__('Sessions over 24 hours')}
                    >
                        <circle cx={C} cy={C} r={R + 12} fill="none" stroke="currentColor" strokeOpacity="0.08" strokeWidth="1" />
                        {Array.from({ length: 24 }, (_, k) => {
                            const [x1, y1] = pos(k, R - 4), [x2, y2] = pos(k, R + 4), [tx, ty] = pos(k, R + 26);
                            const on = SESSIONS.includes(k);
                            return (
                                <g key={k}>
                                    <line x1={x1} y1={y1} x2={x2} y2={y2} stroke="currentColor" strokeOpacity={k % 6 === 0 ? 0.5 : 0.18} strokeWidth={k % 6 === 0 ? 2 : 1} />
                                    {k % 3 === 0 && <text x={tx} y={ty} textAnchor="middle" dominantBaseline="middle" className="fill-current font-mono text-[9px]" opacity={0.45}>{String(k).padStart(2, '0')}</text>}
                                    {on && (() => { const [sx, sy] = pos(k + 0.5, R - 30); return <circle cx={sx} cy={sy} r={k === h ? 9 : 6} fill="#FA5D19" opacity={k === h ? 1 : 0.35} style={{ transition: 'all .3s' }} />; })()}
                                </g>
                            );
                        })}
                        <line x1={C} y1={C} x2={hx} y2={hy} stroke="#FA5D19" strokeWidth="2" strokeLinecap="round" />
                        <circle cx={hx} cy={hy} r="4" fill="#FA5D19" />
                        <text x={C} y={C - 14} textAnchor="middle" className="fill-current font-editorial text-[40px]">{h} h</text>
                        <text x={C} y={C + 14} textAnchor="middle" className="font-mono text-[9px] uppercase tracking-[0.1em]" fill={live ? '#FA5D19' : 'currentColor'} opacity={live ? 1 : 0.5}>{live ? __('Live · hosted by the agent') : `${__('Next session')} · ${next} h`}</text>
                        <text x={C} y={C + 30} textAnchor="middle" className="fill-current text-[10px]" opacity="0.6">{__('Accounting onboarding')}</text>
                    </svg>
                </Reveal>
            </div>
        </section>
    );
}
