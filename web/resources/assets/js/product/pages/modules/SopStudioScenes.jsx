import { useEffect, useRef, useState } from 'react';
import { IconCheck as Check, IconFileText as FileText, IconGitBranch as GitBranch, IconSchool as GraduationCap, IconMessage as MessageSquare, IconPointer as MousePointer2, IconPlayerPlay as Play, IconRotate as RotateCcw, IconUpload as Upload, IconUser as UserRound } from '@tabler/icons-react';
import { __ } from '../../../base/translate';
import { cn } from '../../lib';
import { Button } from '../../ui/button';
import { Badge } from '../../ui/misc';
import { Switch } from '../../ui/switch';
import { BracketBadge, DottedFrameCard } from '../welcome/ConversePrimitives';
import { Orb, Reveal, ScrollStory, SeeInFilm, card, h2, mono, still, useSeen, wrap } from './FilmPage';

// The interactive scenes of the SOP Studio page, each one a moment of its film (sop-studio-film/ at the root of the
// repository), drawn by the page in the same language. The procedure is the film's: credit notes, five steps.
export const SOP_AT = { problem: 0, drop: 8.3, steps: 10.0, together: 13.4, publish: 17.7, produce: 21.4, assistant: 27.1 };
const steps = () => [
    { name: __('Receive the request'), role: __('@Sales') },
    { name: __('Check the invoice'), role: __('@Accountant') },
    { name: __('Enter the credit note'), role: __('@Accountant') },
    { name: __('Approve the credit note'), role: __('@Manager') },
    { name: __('Notify the customer'), role: __('@Sales') },
];
const roleChip = 'inline-flex shrink-0 items-center rounded-full bg-[var(--ds-brand)]/10 px-2.5 py-0.5 text-xs font-medium text-[var(--ds-brand)]';

/** one step of the procedure: its number, its name, who does it */
function Step({ i, name, role, show = true, roleShown = true, focus = false, extra = null, delay = 0, dense = false }) {
    return (
        <div className={cn('flex items-center gap-3 rounded-xl border bg-[var(--ds-surface-0)]/60 transition-all duration-500 ease-[cubic-bezier(.2,.7,.2,1)]', dense ? 'px-3 py-2' : 'px-4 py-3', focus ? 'border-[var(--ds-brand)]/60 shadow-[0_0_0_4px_rgba(250,93,25,0.1)]' : 'border-[var(--ds-border-divider)] dark:border-white/[0.08]', show ? 'translate-y-0 opacity-100' : 'translate-y-3 opacity-0')} style={{ transitionDelay: `${delay}ms` }}>
            <span className="flex size-7 shrink-0 items-center justify-center rounded-full bg-[var(--ds-brand)]/10 font-mono text-xs font-semibold text-[var(--ds-brand)]">{i + 1}</span>
            <span className="min-w-0 flex-1 truncate text-sm font-medium">{name}{extra}</span>
            <span className={cn(roleChip, 'transition-all duration-300', roleShown ? 'scale-100 opacity-100' : 'scale-75 opacity-0')} style={{ transitionDelay: `${delay + 120}ms` }}>{role}</span>
        </div>
    );
}

// ───────────────────────── 1. the problem: which version is the right one? ─────────────────────────

/**
 * Four files of the same procedure; click one to learn what is wrong with it. Switch SOP Studio on and they fold
 * into the one procedure, published, read by every team. It switches itself once, the first time it is seen.
 */
export function VersionsSwitch({ page, onSeek }) {
    const files = [
        { name: 'AVOIRS.docx', flaw: __('Written in 2021, never updated.') },
        { name: 'AVOIRS_v2.docx', flaw: __('The approval threshold is missing.') },
        { name: 'AVOIRS_FINAL.docx', flaw: __('Who approved it? Nobody knows.') },
        { name: 'AVOIRS_FINAL_2.pdf', flaw: __('Sent by e-mail, read by a few.') },
    ];
    const ref = useRef(null), seen = useSeen(ref, { threshold: 0.45 });
    const [on, setOn] = useState(false);
    const [picked, setPicked] = useState(null);
    const touched = useRef(false);
    useEffect(() => {
        if (!seen || touched.current) return undefined;
        const id = window.setTimeout(() => { if (!touched.current) setOn(true); }, 2400);
        return () => window.clearTimeout(id);
    }, [seen]);
    const flip = (v) => { touched.current = true; setOn(v); };

    return (
        <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
            <div className={cn(wrap, 'flex flex-col gap-12')}>
                <Reveal className="flex flex-col items-start gap-5 lg:flex-row lg:items-end lg:justify-between">
                    <div className="flex max-w-2xl flex-col gap-4">
                        <BracketBadge>{__('Today')}</BracketBadge>
                        <h2 className={h2}>{__('Four versions.')} <span className="text-[var(--ds-text-muted)]">{__('Which one is right?')}</span></h2>
                        <p className="text-sm leading-7 text-[var(--ds-text-secondary)] sm:text-base">{page.problem.join(' ')}</p>
                    </div>
                    <label className="flex shrink-0 cursor-pointer items-center gap-3 text-sm font-medium">
                        <span className={cn('transition-colors', on ? 'text-[var(--ds-text-muted)]' : 'text-[var(--ds-text-primary)]')}>{__('Scattered files')}</span>
                        <Switch checked={on} onCheckedChange={flip} aria-label={__('With SOP Studio')} />
                        <span className={cn('transition-colors', on ? 'text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]')}>{__('With SOP Studio')}</span>
                    </label>
                </Reveal>

                <div ref={ref} className="relative min-h-[300px]">
                    {/* the scattered files: click one */}
                    <div className={cn('grid gap-3 sm:grid-cols-2 lg:grid-cols-4 transition-all duration-700 ease-[cubic-bezier(.2,.7,.2,1)]', on ? 'pointer-events-none scale-95 opacity-0 blur-sm' : 'scale-100 opacity-100')}>
                        {files.map((f, i) => (
                            <Reveal key={f.name} delay={i * 90}>
                                <div className={cn(card, 'flex flex-col gap-3 p-4 transition-colors', picked === i && 'border-[var(--ds-brand)]/60 dark:border-[var(--ds-brand)]/60')} style={{ rotate: `${[-1.5, 1, -0.5, 1.8][i]}deg` }}>
                                    <span className="flex items-center gap-2"><FileText className="size-4 text-[var(--ds-text-muted)]" aria-hidden /><span className="truncate font-mono text-xs">{f.name}</span></span>
                                    <span className="grid gap-1.5">{[90, 75, 85, 55].map((w, k) => <span key={k} className="h-1.5 rounded-full bg-[var(--ds-text-primary)]/10" style={{ width: `${w}%` }} />)}</span>
                                    {picked === i
                                        ? <span className="al-pop min-h-7 text-xs leading-5 text-[var(--ds-brand)]">{f.flaw}</span>
                                        : <Button variant="ghost" size="xs" className="self-start" onClick={() => { touched.current = true; setPicked(i); }}>{__('Open it?')}</Button>}
                                </div>
                            </Reveal>
                        ))}
                    </div>
                    {/* the one procedure */}
                    <div className={cn('absolute inset-0 flex items-center justify-center transition-all duration-700 ease-[cubic-bezier(.2,.7,.2,1)]', on ? 'scale-100 opacity-100' : 'pointer-events-none scale-90 opacity-0')} aria-hidden={!on}>
                        <DottedFrameCard padding="sm" className="w-full max-w-xl" innerClassName="flex flex-col gap-4 p-5">
                            <div className="flex items-center justify-between gap-3">
                                <span className="font-editorial text-2xl">{__('Customer credit notes')}</span>
                                <Badge className="bg-[var(--ds-brand)] text-white">{__('v2 · Published')}</Badge>
                            </div>
                            <div className="grid gap-2">{steps().slice(0, 3).map((s, i) => <Step key={s.name} i={i} {...s} dense show={on} delay={200 + i * 90} />)}</div>
                            <div className="flex flex-wrap items-center gap-2">
                                {[__('Accounting'), __('Sales team'), __('Management')].map((tm, i) => (
                                    <Badge key={tm} variant="outline" className={cn('gap-1.5 transition-all duration-500', on ? 'opacity-100' : 'opacity-0')} style={{ transitionDelay: `${600 + i * 120}ms` }}><Check className="size-3 text-[var(--ds-brand)]" aria-hidden />{tm}</Badge>
                                ))}
                                <span className="text-xs text-[var(--ds-text-muted)]">{__('read the same version')}</span>
                            </div>
                        </DottedFrameCard>
                    </div>
                </div>
                <SeeInFilm at={SOP_AT.problem} onSeek={onSeek} />
            </div>
        </section>
    );
}

// ───────────────────────── 2. the procedure's life, told as you scroll ─────────────────────────

/** import: a file goes in, its steps and their roles come out */
export function ImportScene({ active }) {
    const [phase, setPhase] = useState('idle'); // idle → reading → done
    const touched = useRef(false), timers = useRef([]);
    const later = (fn, ms) => timers.current.push(window.setTimeout(fn, ms));
    useEffect(() => () => timers.current.forEach(window.clearTimeout), []);
    const go = () => { if (phase !== 'idle') return; setPhase('reading'); later(() => setPhase('done'), still() ? 0 : 1100); };
    useEffect(() => { if (active && !touched.current && phase === 'idle') later(go, 700); }, [active]);
    const reset = () => { timers.current.forEach(window.clearTimeout); timers.current = []; touched.current = true; setPhase('idle'); };
    const list = steps();
    return (
        <div className={cn(card, 'flex w-full flex-col gap-4 p-5')}>
            <div className="flex items-center gap-3">
                <span className="flex items-center gap-2 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-surface-0)] px-3 py-2 dark:border-white/[0.08]"><FileText className="size-4 text-[var(--ds-brand)]" aria-hidden /><span className="font-mono text-xs">AVOIRS_FINAL_2.pdf</span></span>
                {phase === 'idle' && <Button variant="brand" size="sm" onClick={() => { touched.current = true; go(); }}><Upload aria-hidden />{__('Import')}</Button>}
                {phase === 'done' && <Button variant="ghost" size="xs" onClick={reset} className="ml-auto"><RotateCcw aria-hidden />{__('Again')}</Button>}
            </div>
            {phase === 'reading' && (
                <div className="flex flex-col gap-2 py-6">
                    <span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{__('Reading the document…')}</span>
                    <div className="h-1.5 overflow-hidden rounded-full bg-[var(--ds-text-primary)]/10"><div className="al-grow h-full bg-[var(--ds-brand)]" /></div>
                </div>
            )}
            {phase !== 'reading' && (
                <div className={cn('grid gap-2', phase === 'idle' && 'rounded-xl border-2 border-dashed border-[var(--ds-brand)]/40 p-6')}>
                    {phase === 'idle'
                        ? <p className="text-center text-sm text-[var(--ds-text-muted)]">{__('A Word or PDF document keeps its titles and its lists.')}</p>
                        : list.map((s, i) => <Step key={s.name} i={i} {...s} delay={i * 140} roleShown={phase === 'done'} />)}
                </div>
            )}
        </div>
    );
}

/** together: Awa comments on step 4; resolve it and the step is corrected, live */
export function TogetherScene({ active }) {
    const [state, setState] = useState('open'); // open → typing → resolved
    const [typed, setTyped] = useState(0);
    const touched = useRef(false);
    const add = __('above 500,000 FCFA');
    useEffect(() => {
        if (state !== 'typing') return undefined;
        if (still()) { setTyped(add.length); setState('resolved'); return undefined; }
        const id = window.setInterval(() => setTyped((n) => { if (n + 1 >= add.length) { window.clearInterval(id); window.setTimeout(() => setState('resolved'), 350); } return n + 1; }), 45);
        return () => window.clearInterval(id);
    }, [state]);
    useEffect(() => {
        if (!active || touched.current || state !== 'open') return undefined;
        const id = window.setTimeout(() => setState('typing'), 2600);
        return () => window.clearTimeout(id);
    }, [active]);
    const reset = () => { touched.current = true; setTyped(0); setState('open'); };
    const list = steps();
    return (
        <div className={cn(card, 'relative flex w-full flex-col gap-3 p-5')}>
            <div className="flex items-center justify-between">
                <span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{__('Customer credit notes · draft')}</span>
                <span className="flex -space-x-2">
                    <span className="flex size-7 items-center justify-center rounded-full border-2 border-[var(--ds-surface-1)] bg-[var(--ds-brand)] text-[11px] font-semibold text-white">{__('You')[0]}</span>
                    <span className="flex size-7 items-center justify-center rounded-full border-2 border-[var(--ds-surface-1)] bg-[var(--ds-text-secondary)] text-[11px] font-semibold text-[var(--ds-surface-1)]">A</span>
                </span>
            </div>
            {list.map((s, i) => (
                <Step key={s.name} i={i} {...s} dense focus={i === 3 && state !== 'resolved'} extra={i === 3 && typed > 0 ? <span className="ml-1.5 text-[var(--ds-brand)]">{add.slice(0, typed)}</span> : null} />
            ))}
            {/* Awa's comment */}
            <DottedFrameCard padding="sm" className={cn('absolute right-4 top-[46%] w-64 p-1.5 sm:p-1.5 transition-all duration-500', state === 'resolved' ? 'translate-x-4 opacity-0' : 'translate-x-0 opacity-100')} innerClassName="p-3">
                <p className="flex items-center gap-2 text-xs font-semibold text-[var(--ds-text-secondary)]"><MessageSquare className="size-3.5" aria-hidden />Awa</p>
                <p className="mt-1 text-sm">{__('The approval threshold is missing?')}</p>
                <Button variant="outline" size="xs" className="mt-2" disabled={state !== 'open'} onClick={() => { touched.current = true; setState('typing'); }}><Check aria-hidden />{__('Correct and resolve')}</Button>
            </DottedFrameCard>
            <div className="flex items-center gap-2">
                <Badge variant={state === 'resolved' ? 'default' : 'outline'} className={cn(state === 'resolved' && 'bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]')}>{state === 'resolved' ? __('Comment resolved') : __('1 open comment')}</Badge>
                {state === 'resolved' && <Button variant="ghost" size="xs" onClick={reset} className="ml-auto"><RotateCcw aria-hidden />{__('Again')}</Button>}
            </div>
        </div>
    );
}

/** publish: v1 → v2, every team gets the same; see what changed */
export function PublishScene({ active }) {
    const [published, setPublished] = useState(false);
    const [diff, setDiff] = useState(false);
    const touched = useRef(false);
    useEffect(() => {
        if (!active || touched.current || published) return undefined;
        const id = window.setTimeout(() => setPublished(true), 1800);
        return () => window.clearTimeout(id);
    }, [active]);
    return (
        <div className={cn(card, 'flex w-full flex-col gap-5 p-5')}>
            <div className="flex items-center gap-3">
                <span className="font-editorial text-xl">{__('Customer credit notes')}</span>
                <Badge className={cn('transition-colors', published && 'bg-[var(--ds-brand)] text-white')}>{published ? __('v2 · Published') : __('Draft')}</Badge>
                <Button variant="brand" size="sm" className="ml-auto" disabled={published} onClick={() => { touched.current = true; setPublished(true); }}>{__('Publish')}</Button>
            </div>
            {/* the versions */}
            <div className="flex items-center gap-3">
                <span className="flex items-center gap-2 text-sm text-[var(--ds-text-muted)]"><span className="size-2.5 rounded-full bg-[var(--ds-text-muted)]" />v1</span>
                <span className="relative h-0.5 flex-1 rounded-full bg-[var(--ds-text-primary)]/10"><span className="absolute inset-y-0 left-0 rounded-full bg-[var(--ds-brand)] transition-all duration-700" style={{ width: published ? '100%' : '0%' }} /></span>
                <span className={cn('flex items-center gap-2 text-sm font-medium transition-colors', published ? 'text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]')}><span className={cn('size-3 rounded-full transition-all duration-500', published ? 'scale-100 bg-[var(--ds-brand)]' : 'scale-50 bg-[var(--ds-text-muted)]')} />v2</span>
            </div>
            {/* what changed */}
            {diff ? (
                <div className="al-pop grid gap-1.5 rounded-xl bg-[var(--ds-surface-0)] p-4 font-mono text-xs">
                    <span className="text-[var(--ds-text-muted)] line-through">4. {__('Approve the credit note')}</span>
                    <span className="text-[var(--ds-brand)]">+ 4. {__('Approve the credit note')} {__('above 500,000 FCFA')}</span>
                </div>
            ) : (
                <div className="grid grid-cols-3 gap-2">
                    {[__('Accounting'), __('Sales team'), __('Management')].map((tm, i) => (
                        <div key={tm} className={cn('flex flex-col items-center gap-2 rounded-xl border p-3 transition-all duration-500', published ? 'border-[var(--ds-brand)]/40' : 'border-[var(--ds-border-divider)] dark:border-white/[0.08]')} style={{ transitionDelay: `${300 + i * 150}ms` }}>
                            <span className="flex -space-x-1.5">{[0, 1, 2].map((k) => <UserRound key={k} className={cn('size-4 transition-colors', published ? 'text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-muted)]')} aria-hidden />)}</span>
                            <span className="text-xs font-medium">{tm}</span>
                            <Badge variant="outline" className={cn('transition-all duration-500', published ? 'scale-100 opacity-100' : 'scale-75 opacity-0')} style={{ transitionDelay: `${400 + i * 150}ms` }}>v2</Badge>
                        </div>
                    ))}
                </div>
            )}
            <Button variant="ghost" size="xs" className="self-start" disabled={!published} onClick={() => setDiff((d) => !d)}><GitBranch aria-hidden />{diff ? __('Back to the teams') : __('See what changed')}</Button>
        </div>
    );
}

/** produce: one procedure, four things made from it */
function ProduceScene({ active }) {
    const kinds = [
        { key: 'pdf', label: __('PDF guide'), Icon: FileText },
        { key: 'flow', label: __('Steps flowchart'), Icon: GitBranch },
        { key: 'film', label: __('Filmed tutorial'), Icon: Play },
        { key: 'course', label: __('Course and quiz'), Icon: GraduationCap },
    ];
    const [k, setK] = useState(0);
    const touched = useRef(false);
    useEffect(() => {
        if (!active || touched.current || still()) return undefined;
        const id = window.setInterval(() => setK((x) => (x + 1) % kinds.length), 2300);
        return () => window.clearInterval(id);
    }, [active]);
    const list = steps();
    return (
        <div className={cn(card, 'flex w-full flex-col gap-4 p-4')}>
            <div className="grid grid-cols-2 gap-1 sm:grid-cols-4">
                {kinds.map(({ key, label, Icon }, i) => (
                    <Button key={key} variant={i === k ? 'secondary' : 'ghost'} size="sm" onClick={() => { touched.current = true; setK(i); }} className={cn(i === k && 'text-[var(--ds-brand)]')}><Icon aria-hidden />{label}</Button>
                ))}
            </div>
            <div key={k} className="al-pop landing-dots flex h-[300px] items-center justify-center rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-0)] p-5 dark:border-white/[0.08] dark:bg-black/20">
                {k === 0 && (
                    <div className="flex h-full w-56 flex-col gap-3 border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-3 dark:border-white/[0.1]">
                        <div className="rounded-md bg-[var(--ds-brand)] p-3 text-white"><p className={cn(mono, 'opacity-80')}>{__('PDF guide')}</p><p className="font-editorial text-lg">{__('Customer credit notes')}</p></div>
                        {list.map((s, i) => <span key={s.name} className="al-pop flex items-center gap-2 text-[11px]" style={{ animationDelay: `${i * 90}ms` }}><span className="font-mono text-[var(--ds-brand)]">{i + 1}</span>{s.name}</span>)}
                        <span className={cn(mono, 'mt-auto text-[var(--ds-text-muted)]')}>v2 · {__('5 steps')}</span>
                    </div>
                )}
                {k === 1 && (
                    <div className="flex flex-col items-center">
                        {list.map((s, i) => (
                            <div key={s.name} className="al-pop flex flex-col items-center" style={{ animationDelay: `${i * 130}ms` }}>
                                {i > 0 && <span className="h-4 w-px bg-[var(--ds-text-muted)]" />}
                                <span className={cn('rounded-lg border px-4 py-1.5 text-xs font-medium', i === 3 ? 'rotate-0 border-[var(--ds-brand)] bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]' : 'border-[var(--ds-text-muted)]/40 bg-[var(--ds-surface-1)]')}>{i === 3 ? `${s.name} ?` : s.name}</span>
                            </div>
                        ))}
                    </div>
                )}
                {k === 2 && (
                    <div className="relative flex h-full w-full max-w-sm flex-col gap-2 overflow-hidden rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-3 dark:border-white/[0.08]">
                        {[70, 45, 85, 60, 75].map((w, i) => <span key={i} className={cn('h-2 rounded-full', i === 2 ? 'bg-[var(--ds-brand)]/30' : 'bg-[var(--ds-text-primary)]/10')} style={{ width: `${w}%` }} />)}
                        <MousePointer2 className="al-tour absolute size-5 fill-[var(--ds-brand)] text-[var(--ds-brand)]" aria-hidden />
                        <span className="mt-auto flex items-center gap-2"><span className="flex size-8 items-center justify-center rounded-full bg-[var(--ds-brand)] text-white"><Play className="size-3.5 fill-current" aria-hidden /></span><span className="h-1 flex-1 overflow-hidden rounded-full bg-[var(--ds-text-primary)]/10"><span className="al-grow block h-full bg-[var(--ds-brand)]" /></span></span>
                    </div>
                )}
                {k === 3 && (
                    <div className="flex w-full max-w-sm flex-col gap-2">
                        {[__('Module 1 · The request'), __('Module 2 · Entering and approving'), __('Module 3 · Notifying the customer')].map((m, i) => (
                            <div key={m} className="al-pop flex items-center gap-3 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-3 text-sm dark:border-white/[0.08]" style={{ animationDelay: `${i * 120}ms` }}><span className="font-mono text-xs text-[var(--ds-brand)]">0{i + 1}</span>{m}</div>
                        ))}
                        <div className="al-pop flex items-center justify-between rounded-lg border border-[var(--ds-brand)]/40 bg-[var(--ds-brand)]/[0.06] p-3 text-sm" style={{ animationDelay: '400ms' }}><span>{__('Quiz')}</span><Badge className="bg-[var(--ds-brand)] text-white">{__('pass at 80 %')}</Badge></div>
                    </div>
                )}
            </div>
        </div>
    );
}

export function SopStory({ page, onSeek }) {
    const story = [
        { at: SOP_AT.drop, ...page.steps[0], Scene: ImportScene },
        { at: SOP_AT.together, ...page.steps[1], Scene: TogetherScene },
        { at: SOP_AT.publish, ...page.steps[2], Scene: PublishScene },
        { at: SOP_AT.produce, ...page.steps[3], Scene: ProduceScene },
    ];
    return <ScrollStory badge={__('How it works')} title={__('A procedure, from the file to the teams.')} steps={story} onSeek={onSeek} />;
}

// ───────────────────────── 3. the assistant answers, with the exact step ─────────────────────────

/** ask one of the questions: the assistant answers from the procedure, and shows the step it read */
export function AskTheProcedure({ page, onSeek }) {
    const list = steps();
    const qs = [
        { q: __('Who approves a credit note above 500,000 FCFA?'), a: __('The manager, at step 4 of the procedure.'), step: 3 },
        { q: __('What comes after entering the credit note?'), a: __('Its approval, by the manager: step 4.'), step: 3 },
        { q: __('Who tells the customer?'), a: __('The sales person, at step 5, once the credit note is approved.'), step: 4 },
    ];
    const ref = useRef(null), seen = useSeen(ref, { threshold: 0.4 });
    const [cur, setCur] = useState(null);
    const [phase, setPhase] = useState('idle'); // idle → thinking → answering → done
    const [n, setN] = useState(0);
    const ask = (i) => { setCur(i); setN(0); setPhase('thinking'); };
    useEffect(() => { if (seen && cur === null) { const id = window.setTimeout(() => ask(0), 900); return () => window.clearTimeout(id); } return undefined; }, [seen]);
    useEffect(() => {
        if (phase === 'thinking') { const id = window.setTimeout(() => setPhase('answering'), still() ? 0 : 750); return () => window.clearTimeout(id); }
        if (phase === 'answering') {
            const full = qs[cur].a.length;
            if (still()) { setN(full); setPhase('done'); return undefined; }
            const id = window.setInterval(() => setN((x) => { if (x + 1 >= full) { window.clearInterval(id); setPhase('done'); } return x + 1; }), 22);
            return () => window.clearInterval(id);
        }
        return undefined;
    }, [phase]);
    const item = cur === null ? null : qs[cur], src = item ? list[item.step] : null;

    return (
        <section ref={ref} className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
            <div className={cn(wrap, 'grid grid-cols-1 items-center gap-12 lg:grid-cols-2')}>
                <Reveal className="flex flex-col gap-5">
                    <BracketBadge>{__('The assistant')}</BracketBadge>
                    <h2 className={h2}>{__('A question?')} <span className="text-[var(--ds-brand)]">{__('The answer, with the exact step.')}</span></h2>
                    <p className="text-sm leading-7 text-[var(--ds-text-secondary)] sm:text-base">{__('Once published, the procedure is read by your employees\' assistant: it answers from it, and shows the step it comes from.')}</p>
                    <ul className="flex flex-wrap gap-2">
                        {page.gives.map((give, i) => (
                            <li key={give} className="al-pop inline-flex items-center gap-2 rounded-full border border-[var(--ds-border-divider)] bg-[var(--ds-surface-0)] px-3.5 py-1.5 text-sm dark:border-white/[0.1]" style={{ animationDelay: `${i * 90}ms` }}>
                                <Check className="size-3.5 text-[var(--ds-brand)]" aria-hidden />{give}
                            </li>
                        ))}
                    </ul>
                    <SeeInFilm at={SOP_AT.assistant} onSeek={onSeek} />
                </Reveal>
                <Reveal delay={150}>
                    <div className={cn(card, 'flex min-h-[460px] flex-col gap-4 p-5')}>
                        <div className="flex items-center gap-3 border-b border-[var(--ds-border-divider)] pb-4 dark:border-white/[0.08]">
                            <Orb size={32} speaking={phase === 'answering'} />
                            <span className="font-medium">{__('Assistant')}</span>
                            <span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{__('answers from your procedures')}</span>
                        </div>
                        {item && <p key={`q${cur}`} className="al-pop self-end rounded-2xl bg-[var(--ds-fill-nav-active)] px-4 py-2.5 text-sm">{item.q}</p>}
                        {phase === 'thinking' && <span className="flex gap-1.5 px-2">{[0, 1, 2].map((i) => <span key={i} className="size-2 animate-bounce rounded-full bg-[var(--ds-text-muted)]" style={{ animationDelay: `${i * 0.12}s` }} />)}</span>}
                        {item && (phase === 'answering' || phase === 'done') && <p className="max-w-[90%] rounded-2xl bg-[var(--ds-brand)]/[0.08] px-4 py-2.5 text-sm">{item.a.slice(0, n)}</p>}
                        {item && phase === 'done' && (
                            <div key={`s${cur}`} className="al-pop flex flex-col gap-2">
                                <span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{__('Answer source')}</span>
                                <div className="flex items-center gap-3 rounded-xl border border-[var(--ds-brand)]/50 bg-[var(--ds-surface-0)]/60 p-3 shadow-[0_0_0_4px_rgba(250,93,25,0.08)]">
                                    <span className="flex size-8 items-center justify-center rounded-full bg-[var(--ds-brand)]/10 font-mono text-sm font-semibold text-[var(--ds-brand)]">{item.step + 1}</span>
                                    <span className="min-w-0 flex-1"><span className="block text-sm font-medium">{src.name}</span><span className="block text-xs text-[var(--ds-text-muted)]">{__('Customer credit notes')} · v2</span></span>
                                    <span className={roleChip}>{src.role}</span>
                                </div>
                            </div>
                        )}
                        <div className="mt-auto grid grid-cols-1 gap-2">
                            {qs.map((x, i) => (
                                <Button key={x.q} variant={i === cur ? 'secondary' : 'outline'} size="sm" className="justify-start" disabled={phase === 'thinking' || phase === 'answering'} onClick={() => ask(i)}>
                                    <span className="truncate">{x.q}</span>
                                </Button>
                            ))}
                        </div>
                    </div>
                </Reveal>
            </div>
        </section>
    );
}
