import { useEffect, useRef, useState } from 'react';
import { IconBellRinging as BellRing, IconCheck as Check, IconDoorExit as DoorOpen, IconHelmet as HardHat, IconChecklist as ListChecks, IconMicrophone as Mic, IconPencil as PenTool, IconRotate as RotateCcw, IconFileDescription as ScrollText, IconSparkles as Sparkles, IconScissors as Scissors } from '@tabler/icons-react';
import { __ } from '../../../base/translate';
import { cn } from '../../lib';
import { Button } from '../../ui/button';
import { Badge } from '../../ui/misc';
import { Switch } from '../../ui/switch';
import { BracketBadge, DottedFrameCard } from '../welcome/ConversePrimitives';
import { Orb, Reveal, ScrollStory, SeeInFilm, card, h2, mono, still, useSeen, wrap } from './FilmPage';

// The interactive scenes of the Capsules page (the film workshop), each one a moment of its film (capsules-film/ at
// the root of the repository), drawn by the page in the same language. The capsule is the film's: safety, 4 scenes.
export const CAPSULE_AT = { problem: 0, describe: 10.0, style: 12.2, script: 14.2, stages: 18.0, hybrid: 23.2, retouch: 26.2 };
const PICTOS = [HardHat, DoorOpen, BellRing, ListChecks];
const scenes = () => [__('The helmet'), __('The exit'), __('The alarm'), __('The recap')];
const STYLES = () => [
    { key: 'line', name: __('Line drawing'), box: 'bg-[#fafaf7]', icon: 'text-[#111]', stroke: 1.25 },
    { key: 'keynote', name: __('Keynote'), box: 'bg-[#171615]', icon: 'text-[var(--ds-brand)] drop-shadow-[0_0_12px_rgba(250,93,25,0.7)]', stroke: 2 },
    { key: 'water', name: __('Watercolour'), box: 'bg-[#f6f1ea] bg-[radial-gradient(circle_at_30%_40%,rgba(90,140,220,.35),transparent_45%),radial-gradient(circle_at_68%_60%,rgba(230,120,150,.3),transparent_45%),radial-gradient(circle_at_50%_25%,rgba(250,190,90,.3),transparent_40%)]', icon: 'text-[#4a5a7a]', stroke: 1.5 },
    { key: 'brand', name: __('Your style'), box: 'bg-[var(--ds-surface-1)]', icon: 'text-[var(--ds-text-primary)]', stroke: 1.75, brand: true },
];

/** one scene of a capsule, drawn in a style */
function Vignette({ k, style, className, big = false, redo = 0 }) {
    const Icon = k === 4 ? null : PICTOS[k % 4];
    return (
        <div className={cn('relative flex aspect-video items-center justify-center overflow-hidden rounded-lg transition-colors duration-500', style.box, className)}>
            {Icon && <Icon className={cn('transition-all duration-500', big ? 'size-16' : 'size-9', style.icon)} strokeWidth={style.stroke} aria-hidden />}
            {k === 4 && <span className={cn('flex items-center justify-center rounded-lg bg-[var(--ds-brand)] font-semibold text-white transition-all duration-500', redo ? 'size-14 text-2xl' : 'size-9 text-base')}>A</span>}
            {style.brand && <span className="absolute inset-x-0 bottom-0 h-[16%] bg-[var(--ds-brand)]" />}
            {style.brand && k !== 4 && <span className="absolute right-2 top-2 flex size-5 items-center justify-center rounded bg-[var(--ds-brand)] text-[10px] font-semibold text-white">A</span>}
        </div>
    );
}

// ───────────────────────── 1. the problem: the usual chain ─────────────────────────

/** Script, illustration, voice, editing, three weeks; switch Capsules on and it is one request, one script to approve. */
export function ChainSwitch({ page, onSeek }) {
    const roles = [
        { name: __('Script'), Icon: ScrollText },
        { name: __('Illustration'), Icon: PenTool },
        { name: __('Voice'), Icon: Mic },
        { name: __('Video editing'), Icon: Scissors },
    ];
    const ref = useRef(null), seen = useSeen(ref, { threshold: 0.45 });
    const [on, setOn] = useState(false);
    const touched = useRef(false);
    useEffect(() => {
        if (!seen || touched.current) return undefined;
        const id = window.setTimeout(() => { if (!touched.current) setOn(true); }, 2600);
        return () => window.clearTimeout(id);
    }, [seen]);
    return (
        <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
            <div className={cn(wrap, 'flex flex-col gap-12')}>
                <Reveal className="flex flex-col items-start gap-5 lg:flex-row lg:items-end lg:justify-between">
                    <div className="flex max-w-2xl flex-col gap-4">
                        <BracketBadge>{__('Today')}</BracketBadge>
                        <h2 className={h2}>{__('Four trades, three weeks.')} <span className="text-[var(--ds-text-muted)]">{__('For every message.')}</span></h2>
                        <p className="text-sm leading-7 text-[var(--ds-text-secondary)] sm:text-base">{page.problem.join(' ')}</p>
                    </div>
                    <label className="flex shrink-0 cursor-pointer items-center gap-3 text-sm font-medium">
                        <span className={cn('transition-colors', on ? 'text-[var(--ds-text-muted)]' : 'text-[var(--ds-text-primary)]')}>{__('The usual chain')}</span>
                        <Switch checked={on} onCheckedChange={(v) => { touched.current = true; setOn(v); }} aria-label={__('With Capsules')} />
                        <span className={cn('transition-colors', on ? 'text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]')}>{__('With Capsules')}</span>
                    </label>
                </Reveal>
                <div ref={ref} className="relative min-h-[260px]">
                    <div className={cn('flex flex-col gap-6 transition-all duration-700 ease-[cubic-bezier(.2,.7,.2,1)]', on ? 'pointer-events-none scale-95 opacity-0 blur-sm' : 'opacity-100')}>
                        <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                            {roles.map(({ name, Icon }, i) => (
                                <Reveal key={name} delay={i * 110}>
                                    <div className={cn(card, 'flex flex-col items-center gap-3 p-5')}>
                                        <Icon className="size-7 text-[var(--ds-text-secondary)]" strokeWidth={1.5} aria-hidden />
                                        <span className="text-sm font-medium">{name}</span>
                                        <span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{__('one person')}</span>
                                    </div>
                                </Reveal>
                            ))}
                        </div>
                        <div className="flex flex-col gap-2">
                            <div className="h-2 overflow-hidden rounded-full bg-[var(--ds-text-primary)]/10"><div className={cn('h-full bg-[var(--ds-text-muted)]', seen && !on && 'al-grow-slow')} /></div>
                            <div className="grid grid-cols-3 text-center">{[1, 2, 3].map((w) => <span key={w} className={cn(mono, 'text-[var(--ds-text-muted)]')}>{__('Week')} {w}</span>)}</div>
                        </div>
                    </div>
                    <div className={cn('absolute inset-0 flex items-center justify-center transition-all duration-700 ease-[cubic-bezier(.2,.7,.2,1)]', on ? 'scale-100 opacity-100' : 'pointer-events-none scale-90 opacity-0')} aria-hidden={!on}>
                        <DottedFrameCard padding="sm" className="w-full max-w-2xl" innerClassName="flex flex-col gap-4 p-5">
                            <div className="flex items-center gap-3"><Orb size={36} speaking={on} /><span className="font-medium">{__('One request to the agent')}</span></div>
                            <div className="grid grid-cols-3 gap-2">
                                {[__('You describe'), __('You approve the script'), __('The film arrives')].map((s, i) => (
                                    <div key={s} className={cn('flex flex-col items-center gap-2 rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-0)]/60 p-3 text-center text-xs font-medium transition-all duration-500 dark:border-white/[0.08]', on ? 'opacity-100' : 'opacity-0')} style={{ transitionDelay: `${300 + i * 160}ms` }}>
                                        <span className="flex size-7 items-center justify-center rounded-full bg-[var(--ds-brand)]/10 font-mono text-[var(--ds-brand)]">{i + 1}</span>{s}
                                    </div>
                                ))}
                            </div>
                            <p className="text-xs text-[var(--ds-text-muted)]">{__('Voice-over, subtitles and editing are done by the agent; you follow each stage.')}</p>
                        </DottedFrameCard>
                    </div>
                </div>
                <SeeInFilm at={CAPSULE_AT.problem} onSeek={onSeek} />
            </div>
        </section>
    );
}

// ───────────────────────── 2. the style: pick one, every scene follows ─────────────────────────

export function StylePicker({ page, onSeek }) {
    const styles = STYLES();
    const list = scenes();
    const [k, setK] = useState(3);
    const ref = useRef(null), seen = useSeen(ref, { live: true, threshold: 0.3 });
    const touched = useRef(false);
    useEffect(() => {
        if (!seen || touched.current || still()) return undefined;
        const id = window.setInterval(() => setK((x) => (x + 1) % styles.length), 2200);
        return () => window.clearInterval(id);
    }, [seen]);
    const pick = (i) => { touched.current = true; setK(i); };
    const st = styles[k];
    return (
        <section ref={ref} className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
            <div className={cn(wrap, 'grid grid-cols-1 items-center gap-12 lg:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]')}>
                <Reveal className="flex flex-col gap-5">
                    <BracketBadge>{__('Your style')}</BracketBadge>
                    <h2 className={h2}>{__('One style,')} <span className="text-[var(--ds-brand)]">{__('every film keeps it.')}</span></h2>
                    <p className="text-sm leading-7 text-[var(--ds-text-secondary)] sm:text-base">{__('Choose a style from the library, or have one made from your brand: every scene of every capsule follows it.')}</p>
                    <div className="grid grid-cols-2 gap-2">
                        {styles.map((s, i) => (
                            <div key={s.key} className={cn('flex flex-col gap-2 rounded-xl border p-2 transition-colors', i === k ? 'border-[var(--ds-brand)]/60' : 'border-[var(--ds-border-divider)] dark:border-white/[0.08]')}>
                                <Vignette k={0} style={s} />
                                <Button variant={i === k ? 'secondary' : 'ghost'} size="xs" onClick={() => pick(i)} className={cn('justify-start', i === k && 'text-[var(--ds-brand)]')}>
                                    {i === k && <Check aria-hidden />}{s.name}
                                </Button>
                            </div>
                        ))}
                    </div>
                    <SeeInFilm at={CAPSULE_AT.style} onSeek={onSeek} />
                </Reveal>
                <Reveal delay={150}>
                    <div className={cn(card, 'flex flex-col gap-4 p-5')}>
                        <div className="flex items-center justify-between">
                            <span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{__('Safety · 3 reflexes · 4 scenes')}</span>
                            <Badge className={cn(st.brand && 'bg-[var(--ds-brand)] text-white')}>{st.name}</Badge>
                        </div>
                        <div key={st.key} className="grid grid-cols-2 gap-3">
                            {list.map((name, i) => (
                                <div key={name} className="al-pop flex flex-col gap-2" style={{ animationDelay: `${i * 90}ms` }}>
                                    <Vignette k={i} style={st} big />
                                    <span className="text-sm font-medium">{i + 1} · {name}</span>
                                </div>
                            ))}
                        </div>
                        <ul className="flex flex-wrap gap-2 border-t border-[var(--ds-border-divider)] pt-4 dark:border-white/[0.08]">
                            {page.gives.map((give) => <li key={give} className="inline-flex items-center gap-1.5 text-xs text-[var(--ds-text-secondary)]"><Check className="size-3 text-[var(--ds-brand)]" aria-hidden />{give}</li>)}
                        </ul>
                    </div>
                </Reveal>
            </div>
        </section>
    );
}

// ───────────────────────── 3. a capsule, told as you scroll ─────────────────────────

/** describe: the request, and the agent asks what it is missing */
function DescribeScene({ active }) {
    const ask = __('A 45-second capsule on the 3 safety reflexes.');
    const [n, setN] = useState(0);
    const [stage, setStage] = useState(0); // 0 typing · 1 question · 2 answered
    const ran = useRef(false);
    useEffect(() => {
        if (!active || ran.current) return undefined;
        ran.current = true;
        if (still()) { setN(ask.length); setStage(1); return undefined; }
        const id = window.setInterval(() => setN((x) => { if (x + 1 >= ask.length) { window.clearInterval(id); window.setTimeout(() => setStage(1), 600); } return x + 1; }), 28);
        return () => window.clearInterval(id);
    }, [active]);
    const answers = [__('The newcomers'), __('All the staff')];
    const [picked, setPicked] = useState(null);
    return (
        <div className={cn(card, 'flex w-full flex-col gap-4 p-5')}>
            <p className="self-end rounded-2xl bg-[var(--ds-fill-nav-active)] px-4 py-2.5 text-sm">{ask.slice(0, n)}{n < ask.length && <span className="ml-0.5 inline-block h-4 w-0.5 animate-pulse bg-[var(--ds-brand)] align-middle" />}</p>
            {stage >= 1 && (
                <div className="al-pop flex items-start gap-3">
                    <Orb size={28} speaking={stage === 1} />
                    <div className="flex flex-col gap-2 rounded-2xl bg-[var(--ds-brand)]/[0.08] px-4 py-2.5 text-sm">
                        {__('For which audience? I will adapt the tone.')}
                        <div className="flex flex-wrap gap-2">
                            {answers.map((a, i) => <Button key={a} variant={picked === i ? 'secondary' : 'outline'} size="xs" disabled={picked !== null} onClick={() => { setPicked(i); setStage(2); }}>{a}</Button>)}
                        </div>
                    </div>
                </div>
            )}
            {stage === 2 && <p className="al-pop flex items-center gap-2 text-sm text-[var(--ds-text-secondary)]"><Sparkles className="size-4 text-[var(--ds-brand)]" aria-hidden />{__('Noted. The script is on its way.')}</p>}
        </div>
    );
}

/** approve: four scenes in your style; ask for a change, or approve */
export function ScriptScene({ active }) {
    const st = STYLES()[3], list = scenes();
    const [state, setState] = useState('read'); // read → approved
    useEffect(() => { if (!active) setState('read'); }, [active]);
    return (
        <div className={cn(card, 'flex w-full flex-col gap-4 p-5')}>
            <div className="flex items-center justify-between">
                <span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{__('Script · 4 scenes')}</span>
                <Badge className={cn(state === 'approved' && 'bg-[var(--ds-brand)] text-white')}>{state === 'approved' ? __('Script validated') : __('To approve')}</Badge>
            </div>
            <div className="grid grid-cols-2 gap-3">
                {list.map((name, i) => (
                    <div key={name} className={cn('flex flex-col gap-1.5 transition-all duration-500', active ? 'translate-y-0 opacity-100' : 'translate-y-3 opacity-0')} style={{ transitionDelay: `${i * 120}ms` }}>
                        <Vignette k={i} style={st} />
                        <span className="text-xs font-medium">{i + 1} · {name}</span>
                    </div>
                ))}
            </div>
            <div className="flex flex-wrap items-center gap-2">
                <span className="mr-auto text-xs text-[var(--ds-text-muted)]">{__('The film is made afterwards, stage by stage.')}</span>
                <Button variant="brand" size="sm" disabled={state === 'approved'} onClick={() => setState('approved')}>{state === 'approved' ? <><Check aria-hidden />{__('Script approved')}</> : __('Approve the script')}</Button>
            </div>
        </div>
    );
}

/** the stages: each one ticks while the film fills in; screens and animation on one timeline */
function StagesScene({ active }) {
    const stages = [__('Script'), __('Voice'), __('Drawing'), __('Checking the images'), __('Render'), __('Music and mixing'), __('Delivery')];
    const [n, setN] = useState(1);
    const [run, setRun] = useState(0);
    useEffect(() => {
        if (!active) return undefined;
        if (still()) { setN(stages.length); return undefined; }
        setN(1);
        const id = window.setInterval(() => setN((x) => { if (x >= stages.length) { window.clearInterval(id); return x; } return x + 1; }), 650);
        return () => window.clearInterval(id);
    }, [active, run]);
    const st = STYLES()[3];
    const parts = [['anim', 22], ['screen', 20], ['anim', 18], ['screen', 22], ['anim', 18]];
    return (
        <div className={cn(card, 'grid w-full gap-5 p-5 sm:grid-cols-[minmax(0,0.8fr)_minmax(0,1.2fr)]')}>
            <ol className="flex flex-col gap-2.5">
                {stages.map((s, i) => (
                    <li key={s} className="flex items-center gap-2.5 text-sm">
                        <span className={cn('flex size-5 items-center justify-center rounded-full transition-colors duration-300', i < n ? 'bg-[var(--ds-brand)] text-white' : i === n ? 'bg-[var(--ds-brand)]/20' : 'bg-[var(--ds-text-primary)]/10')}>{i < n && <Check className="size-3" aria-hidden />}</span>
                        <span className={cn(i < n ? 'text-[var(--ds-text-primary)]' : i === n ? 'font-medium text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]')}>{s}</span>
                    </li>
                ))}
            </ol>
            <div className="flex flex-col gap-3">
                <Vignette k={Math.min(3, Math.max(0, n - 3))} style={st} big />
                <div className="h-1.5 overflow-hidden rounded-full bg-[var(--ds-text-primary)]/10"><div className="h-full bg-[var(--ds-brand)] transition-all duration-500" style={{ width: `${(n / stages.length) * 100}%` }} /></div>
                <div className="flex gap-1">
                    {parts.map(([kind, w], i) => <span key={i} className={cn('flex h-7 items-center rounded-md px-1.5 font-mono text-[9px] uppercase tracking-wider', kind === 'anim' ? 'bg-[var(--ds-brand)]/20 text-[var(--ds-brand)]' : 'bg-[var(--ds-text-primary)]/10 text-[var(--ds-text-secondary)]')} style={{ width: `${w}%` }}>{kind === 'anim' ? __('Anim') : __('Screen')}</span>)}
                </div>
                <div className="flex items-center justify-between">
                    <span className={cn(mono, n >= stages.length ? 'text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]')}>{n >= stages.length ? __('Delivered') : __('In progress')}</span>
                    <Button variant="ghost" size="xs" onClick={() => setRun((r) => r + 1)}><RotateCcw aria-hidden />{__('Again')}</Button>
                </div>
            </div>
        </div>
    );
}

/** a retouch: only the scene asked for is made again */
function RetouchScene({ active }) {
    const st = STYLES()[3];
    const [phase, setPhase] = useState('idle'); // idle → redoing → done
    useEffect(() => { if (!active) setPhase('idle'); }, [active]);
    useEffect(() => {
        if (phase !== 'redoing') return undefined;
        const id = window.setTimeout(() => setPhase('done'), still() ? 0 : 1600);
        return () => window.clearTimeout(id);
    }, [phase]);
    return (
        <div className={cn(card, 'flex w-full flex-col gap-4 p-5')}>
            <p className="self-end rounded-2xl bg-[var(--ds-fill-nav-active)] px-4 py-2.5 text-sm">{__('Make the logo bigger in the last scene.')}</p>
            <div className="grid grid-cols-5 gap-2">
                {[0, 1, 2, 3, 4].map((i) => {
                    const last = i === 4;
                    return (
                        <div key={i} className="flex flex-col gap-1.5">
                            <div className={cn('relative rounded-lg transition-all duration-500', last && phase === 'done' && 'ring-2 ring-[var(--ds-brand)]', !last && phase !== 'idle' && 'opacity-50')}>
                                <Vignette k={i} style={st} redo={last && phase === 'done' ? 1 : 0} />
                                {last && phase === 'redoing' && <span className="al-sweep absolute inset-0 rounded-lg bg-gradient-to-r from-transparent via-[var(--ds-brand)]/40 to-transparent" />}
                            </div>
                            <span className={cn(mono, last ? 'text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]')}>{last ? (phase === 'done' ? __('Redone') : phase === 'redoing' ? __('In progress') : `${__('Scene')} 5`) : phase === 'idle' ? `${__('Scene')} ${i + 1}` : __('Scene kept')}</span>
                        </div>
                    );
                })}
            </div>
            <div className="flex flex-wrap items-center gap-2">
                {phase === 'done' && <Badge className="bg-[var(--ds-brand)] text-white">{__('Retouch · 1 scene out of 5')}</Badge>}
                <Button variant={phase === 'done' ? 'ghost' : 'brand'} size="sm" className="ml-auto" disabled={phase === 'redoing'} onClick={() => setPhase(phase === 'done' ? 'idle' : 'redoing')}>
                    {phase === 'done' ? <><RotateCcw aria-hidden />{__('Again')}</> : __('Ask for the retouch')}
                </Button>
            </div>
        </div>
    );
}

export function CapsuleStory({ page, onSeek }) {
    const story = [
        { at: CAPSULE_AT.describe, ...page.steps[0], Scene: DescribeScene },
        { at: CAPSULE_AT.script, ...page.steps[1], Scene: ScriptScene },
        { at: CAPSULE_AT.stages, ...page.steps[2], Scene: StagesScene },
        { at: CAPSULE_AT.retouch, ...page.steps[3], Scene: RetouchScene },
    ];
    return <ScrollStory badge={__('How it works')} title={__('A capsule, from the request to the retouch.')} steps={story} onSeek={onSeek} />;
}
