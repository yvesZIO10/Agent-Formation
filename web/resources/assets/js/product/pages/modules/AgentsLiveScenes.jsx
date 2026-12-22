import { useEffect, useRef, useState } from 'react';
import { IconBell as Bell, IconCheck as Check, IconHandStop as Hand, IconPointer as MousePointer2, IconPlayerPlay as Play, IconRotate as RotateCcw, IconUser as UserRound } from '@tabler/icons-react';
import { __ } from '../../../base/translate';
import { cn } from '../../lib';
import { Button } from '../../ui/button';
import { Input } from '../../ui/input';
import { Badge } from '../../ui/misc';
import { Switch } from '../../ui/switch';
import { BracketBadge } from '../welcome/ConversePrimitives';
import { Orb, Reveal, ScrollStory, SeeInFilm, card, h2, mono, still, useSeen, wrap } from './FilmPage';

// The interactive scenes of the Agents Live page. Each one is the film's moment, drawn by the page in the same
// language (the orange orb is the agent, the rest is quiet), and each one can take the visitor back to the film.
const FILM = { problem: 0, register: 15.4, live: 20.0, hand: 24.6, replay: 31.4, demo: 35.4, day: 39.7 };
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
        <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
            <div className={cn(wrap, 'flex flex-col gap-12')}>
                <Reveal className="flex flex-col items-start gap-5 lg:flex-row lg:items-end lg:justify-between">
                    <div className="flex max-w-2xl flex-col gap-4">
                        <BracketBadge>{__('Today')}</BracketBadge>
                        <h2 className={h2}>{__('The same course, three times a day.')} <span className="text-[var(--ds-text-muted)]">{__('One trainer.')}</span></h2>
                        <p className="text-sm leading-7 text-[var(--ds-text-secondary)] sm:text-base">{page.problem.join(' ')}</p>
                    </div>
                    {/* the switch: the product's own */}
                    <label className="flex shrink-0 cursor-pointer items-center gap-3 text-sm font-medium">
                        <span className={cn('transition-colors', agent ? 'text-[var(--ds-text-muted)]' : 'text-[var(--ds-text-primary)]')}>{__('Without agent')}</span>
                        <Switch checked={agent} onCheckedChange={pick} aria-label={__('With Agents Live')} />
                        <span className={cn('transition-colors', agent ? 'text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]')}>{__('With Agents Live')}</span>
                    </label>
                </Reveal>

                <div ref={ref} className="grid gap-4 md:grid-cols-3">
                    {rooms.map((hour, i) => {
                        const live = agent || i === 0;
                        const status = agent ? __('Live · agent') : i === 0 ? __('In progress · trainer') : __('Waiting for a trainer');
                        return (
                            <Reveal key={hour} delay={i * 120}>
                                <div className={cn(card, 'relative flex h-full flex-col gap-6 overflow-hidden p-5 transition-colors duration-700', agent && 'border-[var(--ds-brand)]/40 dark:border-[var(--ds-brand)]/40')}>
                                    <div className="flex items-center justify-between">
                                        <span className="font-mono text-sm text-[var(--ds-text-primary)]">{hour}</span>
                                        <Badge variant={live ? 'default' : 'outline'} className={cn('gap-1.5 transition-colors duration-500', agent && 'bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]')}>
                                            {live && <span className={cn('size-1.5 rounded-full', agent ? 'animate-pulse bg-[var(--ds-brand)]' : 'bg-[var(--ds-text-secondary)]')} />}{status}
                                        </Badge>
                                    </div>
                                    {/* who stands in front of the room */}
                                    <div className="relative flex h-24 items-center justify-center">
                                        <span className={cn('absolute transition-all duration-700', agent ? 'scale-100 opacity-100' : 'scale-50 opacity-0')} style={{ transitionDelay: agent ? `${150 + i * 160}ms` : '0ms' }}>
                                            <Orb size={72} speaking={agent} />
                                        </span>
                                        <span className={cn('absolute flex flex-col items-center gap-1 transition-all duration-500', !agent && i === 0 ? 'opacity-100' : 'translate-y-3 opacity-0')}>
                                            <UserRound className="size-12 text-[var(--ds-text-primary)]" strokeWidth={1.5} aria-hidden />
                                            <span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{__('Trainer')}</span>
                                        </span>
                                        <span className={cn('absolute flex gap-3 transition-all duration-500', !agent && i > 0 ? 'opacity-100' : 'scale-75 opacity-0')}>
                                            {[0, 1, 2].map((k) => <span key={k} className="al-bob font-editorial text-4xl text-[var(--ds-text-muted)]" style={{ animationDelay: `${k * 0.25 + i * 0.1}s` }}>?</span>)}
                                        </span>
                                    </div>
                                    {/* the participants: they light up when someone hosts them */}
                                    <div className="grid grid-cols-6 gap-2">
                                        {[0, 1, 2, 3, 4, 5].map((k) => (
                                            <span key={k} className={cn('flex aspect-square items-center justify-center rounded-lg border transition-all duration-500', live ? 'border-[var(--ds-text-primary)]/15 bg-[var(--ds-surface-0)] text-[var(--ds-text-primary)]' : 'border-dashed border-[var(--ds-text-primary)]/15 text-[var(--ds-text-muted)]')} style={{ transitionDelay: `${(agent ? 300 + i * 160 : 0) + k * 45}ms` }}>
                                                <UserRound className="size-3.5" stroke={1.5} aria-hidden />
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
export function RegisterScene({ active }) {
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
                <span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{__('Registration · Accounting onboarding')}</span>
                <div className="flex items-end justify-between">
                    <div>
                        <p className="font-editorial text-xl">{__('Accounting onboarding')}</p>
                        <p className={cn(mono, 'mt-1 text-[var(--ds-text-muted)]')}>{__('Every day · 9 a.m. · live')}</p>
                    </div>
                    <div className="text-right">
                        <span key={count} className="al-flip block font-mono text-4xl font-semibold tabular-nums">{count}</span>
                        <span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{__('registered')}</span>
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
                    <span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{__('Calendar')}</span>
                    <div className="mt-3 grid grid-cols-7 gap-1.5">
                        {Array.from({ length: 21 }, (_, k) => (
                            <span key={k} className={cn('aspect-square rounded-md transition-all duration-500', k === 9 && done ? 'scale-110 bg-[var(--ds-brand)]' : 'bg-[var(--ds-text-primary)]/[0.06]')} style={{ transitionDelay: k === 9 ? '450ms' : '0ms' }} />
                        ))}
                    </div>
                    {/* the invitation flies into the calendar */}
                    {done && <span className="al-fly absolute left-1/2 top-1/2 rounded-lg bg-[var(--ds-brand)] px-2.5 py-1 text-[11px] font-medium text-white shadow-lg">{__('Invitation')}</span>}
                </div>
                {[__('Reminder · tomorrow, 9 a.m.'), __('Reminder · in 1 hour')].map((r, k) => (
                    <div key={r} className={cn(card, 'flex items-center gap-3 p-3 transition-all duration-500', reminders > k ? 'translate-y-0 opacity-100' : 'translate-y-3 opacity-0')}>
                        <span className="flex size-7 items-center justify-center rounded-full bg-[var(--ds-brand)] text-white"><Bell className="size-3.5" aria-hidden /></span>
                        <div className="min-w-0">
                            <p className="truncate text-sm font-medium">{r}</p>
                            <p className="truncate text-xs text-[var(--ds-text-muted)]">{__('Accounting onboarding · live')}{name ? ` · ${name}` : ''}</p>
                        </div>
                    </div>
                ))}
            </div>
        </div>
    );
}

/** live: the agent presents; raise your hand, you get in line, then the floor, then its answer */
const SEATS = ['AK', 'MS', 'FD', 'YB', null, 'NT', 'LC', 'OD', 'RB'];
export function LiveScene() {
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
            <div className="flex flex-col items-center justify-center gap-4 rounded-xl bg-[var(--ds-surface-0)] p-6">
                <span className={cn(mono, 'flex items-center gap-1.5 self-start text-[var(--ds-brand)]')}><span className="size-1.5 animate-pulse rounded-full bg-[var(--ds-brand)]" />{__('Live')}</span>
                <Orb size={88} speaking={speaks} dim={!speaks} />
                <p className="min-h-12 text-center text-sm leading-6 text-[var(--ds-text-secondary)]" aria-live="polite">{caption}</p>
            </div>
            <div className="flex flex-col gap-3">
                <div className="grid flex-1 grid-cols-3 gap-2">
                    {SEATS.map((s, i) => {
                        const you = s === null, floor = you && step === 'floor', up = you && (step === 'queued' || step === 'floor');
                        return (
                            <div key={i} className={cn('relative flex flex-col items-center justify-center rounded-xl border bg-[var(--ds-surface-0)]/60 py-3 transition-all duration-300', floor ? 'border-[var(--ds-brand)] shadow-[0_0_0_4px_rgba(250,93,25,0.15)]' : 'border-transparent')}>
                                {up && <span className={cn(mono, 'al-pop absolute -top-2.5 rounded-full border border-[var(--ds-brand)]/60 bg-[var(--ds-surface-1)] px-2 py-0.5 text-[var(--ds-brand)]')}>{step === 'floor' ? __('Has the floor') : __('Hand raised · no. 1')}</span>}
                                <span className="relative">
                                    <UserRound className={cn('size-7 transition-colors', you ? 'text-[var(--ds-brand)]' : 'text-[var(--ds-text-primary)]')} strokeWidth={1.5} aria-hidden />
                                    {up && <Hand className="al-wave absolute -right-3 -top-2 size-4 text-[var(--ds-brand)]" aria-hidden />}
                                </span>
                                <span className={cn(mono, 'mt-1', you ? 'text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]')}>{you ? __('You') : s}</span>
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
export function ReplayScene({ active }) {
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
            <div className="relative flex flex-1 items-center justify-center gap-6 overflow-hidden rounded-xl bg-[var(--ds-surface-0)] p-6">
                <span className={cn(mono, 'absolute left-4 top-4 rounded-full border border-[var(--ds-border-divider)] px-2 py-0.5 text-[var(--ds-text-secondary)]')}>{__('Replay')}</span>
                <Orb size={56} speaking={false} dim />
                <div key={k} className="al-pop flex flex-col">
                    <span className="font-mono text-xs text-[var(--ds-brand)]">0{k + 1}</span>
                    <span className="font-editorial text-2xl sm:text-3xl">{marks[k]}</span>
                </div>
            </div>
            <div className="relative h-1 rounded-full bg-[var(--ds-text-primary)]/10">
                <span className="absolute inset-y-0 left-0 rounded-full bg-[var(--ds-brand)] transition-all duration-500 ease-[cubic-bezier(.2,.7,.2,1)]" style={{ width: `${(k / (marks.length - 1)) * 100}%` }} />
                {marks.map((m, i) => <span key={m} className={cn('absolute top-1/2 size-2.5 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 transition-colors', i <= k ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]' : 'border-[var(--ds-text-primary)]/20 bg-[var(--ds-surface-1)]')} style={{ left: `${(i / (marks.length - 1)) * 100}%` }} />)}
            </div>
            <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                {marks.map((m, i) => (
                    <Button key={m} variant={i === k ? 'secondary' : 'ghost'} size="xs" onClick={() => { touched.current = true; setK(i); }} className={cn('justify-start', i === k && 'text-[var(--ds-brand)]')}>
                        <span className="font-mono opacity-60">0{i + 1}</span>{m}
                    </Button>
                ))}
            </div>
        </div>
    );
}

/** demo mode: in your software, the agent's pointer goes to the button, clicks, and your prospects watch */
export function DemoScene({ active }) {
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
            <div className="relative flex-1 overflow-hidden rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-0)] dark:border-white/[0.08]">
                <div className="flex h-8 items-center gap-2 border-b border-[var(--ds-border-divider)] px-3 dark:border-white/[0.08]">
                    <span className="size-2 rounded-full bg-[var(--ds-text-primary)]/20" /><span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{__('ERP · Credit notes')}</span>
                    <span className={cn(mono, 'ml-auto rounded-full bg-[var(--ds-brand)] px-2 py-0.5 text-white')}>{__('Demo mode')}</span>
                </div>
                <div className="grid grid-cols-[22%_1fr]">
                    <div className="flex flex-col gap-2 border-r border-[var(--ds-border-divider)] p-3 dark:border-white/[0.08]">{[60, 80, 50, 70, 55].map((w, i) => <span key={i} className={cn('h-1.5 rounded-full', i === 1 ? 'bg-[var(--ds-brand)]/60' : 'bg-[var(--ds-text-primary)]/10')} style={{ width: `${w}%` }} />)}</div>
                    <div className="flex flex-col gap-2.5 p-3">
                        <div className="flex items-center justify-between"><span className="h-2 w-24 rounded-full bg-[var(--ds-text-primary)]/20" /><span className={cn('rounded-md px-2 py-1 text-[10px] font-medium transition-all', beat >= 2 ? 'bg-[var(--ds-brand)] text-white' : 'bg-[var(--ds-text-primary)]/10 text-[var(--ds-text-secondary)]', beat === 3 && 'scale-95')}>{__('Create a credit note')}</span></div>
                        {[0, 1, 2, 3, 4].map((r) => <div key={r} className={cn('grid grid-cols-4 gap-3 rounded px-1 py-1 transition-colors', r === 2 && beat === 1 ? 'bg-[var(--ds-brand)]/10' : '')}>{[0, 1, 2, 3].map((c) => <span key={c} className="h-1.5 rounded-full bg-[var(--ds-text-primary)]/10" />)}</div>)}
                    </div>
                </div>
                {/* the agent's work, done */}
                <div className={cn('landing-dots absolute left-1/2 top-1/2 w-60 -translate-x-1/2 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-0)] p-1.5 transition-all duration-300 dark:border-white/[0.08] dark:bg-black/40', beat >= 4 ? 'scale-100 opacity-100' : 'scale-90 opacity-0')}>
                    <div className="border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-3 dark:border-white/[0.1]">
                        <p className="flex items-center gap-2 text-sm font-medium"><Check className="size-4 text-[var(--ds-brand)]" aria-hidden />{__('Credit note created')}</p>
                        <p className="mt-1 text-xs text-[var(--ds-text-muted)]">{__('The agent explains each field as it goes.')}</p>
                    </div>
                </div>
                <MousePointer2 className="absolute size-5 fill-[var(--ds-brand)] text-[var(--ds-brand)] drop-shadow transition-all duration-700 ease-[cubic-bezier(.3,.7,.2,1)]" style={{ left: at[0], top: at[1] }} aria-hidden />
                {beat === 3 && <span className="absolute size-8 -translate-x-1/2 -translate-y-1/2 animate-ping rounded-full bg-[var(--ds-brand)]/40" style={{ left: 'calc(84% + 4px)', top: 'calc(17% + 4px)' }} aria-hidden />}
            </div>
            <div className="flex items-center gap-3">
                <div className="flex -space-x-2">{[0, 1, 2, 3, 4].map((i) => <span key={i} className={cn('flex size-7 items-center justify-center rounded-full border-2 border-[var(--ds-surface-1)] bg-[var(--ds-surface-0)] transition-all duration-300', beat >= 1 + (i % 3) ? 'scale-100 opacity-100' : 'scale-50 opacity-0')} style={{ transitionDelay: `${i * 80}ms` }}><UserRound className="size-3.5" aria-hidden /></span>)}</div>
                <span className="text-xs text-[var(--ds-text-secondary)]">{__('5 prospects are watching')}</span>
                <Button variant="ghost" size="xs" onClick={() => setRun((r) => r + 1)} className="ml-auto"><RotateCcw aria-hidden />{__('Again')}</Button>
            </div>
        </div>
    );
}

/**
 * One session, from the invitation to the replay, told as the visitor scrolls (ScrollStory).
 */
export function SessionStory({ page, onSeek }) {
    const steps = [
        { at: FILM.register, title: page.steps[2].title, text: page.steps[2].text, Scene: RegisterScene },
        { at: FILM.hand, title: page.steps[3].title, text: page.steps[3].text, Scene: LiveScene },
        { at: FILM.replay, title: page.steps[4].title, text: page.steps[4].text, Scene: ReplayScene },
        { at: FILM.demo, title: __('Demo mode'), text: __('The agent shows your product on screen while it talks, and answers your prospects.'), Scene: DemoScene },
    ];
    return <ScrollStory badge={__('How it works')} title={__('A session, from the invitation to the replay.')} lead={__('Before it, you describe the session and approve the plan the agent proposes. Then:')} steps={steps} onSeek={onSeek} />;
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
        <section ref={ref} className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
            <div className={cn(wrap, 'grid grid-cols-1 items-center gap-12 lg:grid-cols-2')}>
                <Reveal className="flex flex-col gap-5">
                    <BracketBadge>{__('Day and night')}</BracketBadge>
                    <h2 className={h2}>{__('Morning, noon or midnight.')} <span className="text-[var(--ds-brand)]">{__('Every session has its host.')}</span></h2>
                    <p className="text-sm leading-7 text-[var(--ds-text-secondary)] sm:text-base">{__('Put your sessions at the hours that suit your people, even outside office hours: the agent hosts each one live, and the replay stays for the others.')}</p>
                    <ul className="flex flex-wrap gap-2">
                        {page.gives.map((give, i) => (
                            <li key={give} className="al-pop inline-flex items-center gap-2 rounded-full border border-[var(--ds-border-divider)] bg-[var(--ds-surface-0)] px-3.5 py-1.5 text-sm dark:border-white/[0.1]" style={{ animationDelay: `${i * 90}ms` }}>
                                <Check className="size-3.5 text-[var(--ds-brand)]" aria-hidden />{give}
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
                                    {on && (() => { const [sx, sy] = pos(k + 0.5, R - 30); return <circle cx={sx} cy={sy} r={k === h ? 9 : 6} fill="var(--ds-brand)" opacity={k === h ? 1 : 0.35} style={{ transition: 'all .3s' }} />; })()}
                                </g>
                            );
                        })}
                        <line x1={C} y1={C} x2={hx} y2={hy} stroke="var(--ds-brand)" strokeWidth="2" strokeLinecap="round" />
                        <circle cx={hx} cy={hy} r="4" fill="var(--ds-brand)" />
                        <text x={C} y={C - 14} textAnchor="middle" className="fill-current font-editorial text-[40px]">{h} h</text>
                        <text x={C} y={C + 14} textAnchor="middle" className="font-mono text-[9px] uppercase tracking-[0.1em]" fill={live ? 'var(--ds-brand)' : 'currentColor'} opacity={live ? 1 : 0.5}>{live ? __('Live · hosted by the agent') : `${__('Next session')} · ${next} h`}</text>
                        <text x={C} y={C + 30} textAnchor="middle" className="fill-current text-[10px]" opacity="0.6">{__('Accounting onboarding')}</text>
                    </svg>
                </Reveal>
            </div>
        </section>
    );
}
