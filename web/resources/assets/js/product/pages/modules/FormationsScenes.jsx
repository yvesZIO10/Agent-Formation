import { useEffect, useRef, useState } from 'react';
import { IconAward as Award, IconBellRinging as BellRing, IconCheck as Check, IconFileText as FileText, IconFolder as Folder, IconGitBranch as GitBranch, IconSchool as GraduationCap, IconStack2 as Layers, IconScreenShare as MonitorPlay, IconPlayerPlay as Play, IconRefresh as RefreshCw, IconRotate as RotateCcw, IconShieldCheck as ShieldCheck, IconShoppingBag as ShoppingBag, IconClockHour4 as Timer, IconUsers as Users } from '@tabler/icons-react';
import { __ } from '../../../base/translate';
import { cn } from '../../lib';
import { Button } from '../../ui/button';
import { Input } from '../../ui/input';
import { Badge } from '../../ui/misc';
import { Switch } from '../../ui/switch';
import { BracketBadge, DottedFrameCard } from '../welcome/ConversePrimitives';
import { Orb, Reveal, ScrollStory, SeeInFilm, card, h2, mono, still, useSeen, wrap } from './FilmPage';

// The interactive scenes of the Courses page, each one a moment of its film (formations-film/ at the root of the
// repository). The course is the film's: supplier invoices, two modules, a quiz, the accounting team.
export const COURSE_AT = { problem: 0, course: 4.4, assign: 9.8, tracking: 13.5, certificate: 17.3, update: 22.6 };
const lessons = () => [
    { module: __('Module 1 · Entering'), items: [[__('Video'), __('Enter an invoice')], [__('Reading'), __('The accounts to use')]] },
    { module: __('Module 2 · Checking'), items: [[__('Video'), __('Match the order')], [__('Video'), __('Approve the payment')]] },
];
const learners = () => [
    { name: 'Awa', p: 100, s: 'done' }, { name: 'Moussa', p: 100, s: 'done' }, { name: 'Fatou', p: 62, s: 'progress' },
    { name: 'Yao', p: 35, s: 'progress' }, { name: 'Kofi', p: 8, s: 'late' }, { name: 'Mariam', p: 0, s: 'late' },
];
const stateLabel = () => ({ done: __('Finished'), progress: __('In progress'), late: __('Late') });

// ───────────────────────── 1. scattered tutorials, or a course ─────────────────────────

export function ScatterSwitch({ page, onSeek }) {
    const ref = useRef(null), seen = useSeen(ref, { threshold: 0.45 });
    const [on, setOn] = useState(false);
    const touched = useRef(false);
    useEffect(() => {
        if (!seen || touched.current) return undefined;
        const id = window.setTimeout(() => { if (!touched.current) setOn(true); }, 2400);
        return () => window.clearTimeout(id);
    }, [seen]);
    const folders = ['TUTOS_2023', 'PARTAGE / COMPTA', 'À TRIER'];
    return (
        <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
            <div className={cn(wrap, 'flex flex-col gap-12')}>
                <Reveal className="flex flex-col items-start gap-5 lg:flex-row lg:items-end lg:justify-between">
                    <div className="flex max-w-2xl flex-col gap-4">
                        <BracketBadge>{__('Today')}</BracketBadge>
                        <h2 className={h2}>{__('Your tutorials exist.')} <span className="text-[var(--ds-text-muted)]">{__('Who has really been trained?')}</span></h2>
                        <p className="text-sm leading-7 text-[var(--ds-text-secondary)] sm:text-base">{page.problem.join(' ')}</p>
                    </div>
                    <label className="flex shrink-0 cursor-pointer items-center gap-3 text-sm font-medium">
                        <span className={cn('transition-colors', on ? 'text-[var(--ds-text-muted)]' : 'text-[var(--ds-text-primary)]')}>{__('In folders')}</span>
                        <Switch checked={on} onCheckedChange={(v) => { touched.current = true; setOn(v); }} aria-label={__('As a course')} />
                        <span className={cn('transition-colors', on ? 'text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]')}>{__('As a course')}</span>
                    </label>
                </Reveal>
                <div ref={ref} className="relative min-h-[320px]">
                    <div className={cn('grid gap-4 sm:grid-cols-3 transition-all duration-700 ease-[cubic-bezier(.2,.7,.2,1)]', on ? 'pointer-events-none scale-95 opacity-0 blur-sm' : 'opacity-100')}>
                        {folders.map((f, i) => (
                            <Reveal key={f} delay={i * 100}>
                                <div className={cn(card, 'flex flex-col gap-3 p-4')} style={{ rotate: `${[-1.2, 0.8, -0.4][i]}deg` }}>
                                    <span className="flex items-center gap-2"><Folder className="size-4 text-[var(--ds-text-muted)]" aria-hidden /><span className="font-mono text-xs">{f}</span></span>
                                    <div className="grid grid-cols-2 gap-2">{[0, 1, 2].map((k) => <span key={k} className="flex aspect-video items-center justify-center rounded-md bg-[var(--ds-text-primary)]/[0.06]"><Play className="size-4 text-[var(--ds-text-muted)]" aria-hidden /></span>)}</div>
                                    <span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{__('Watched by…?')}</span>
                                </div>
                            </Reveal>
                        ))}
                    </div>
                    <div className={cn('absolute inset-0 flex items-center justify-center transition-all duration-700 ease-[cubic-bezier(.2,.7,.2,1)]', on ? 'scale-100 opacity-100' : 'pointer-events-none scale-90 opacity-0')} aria-hidden={!on}>
                        <DottedFrameCard padding="sm" className="w-full max-w-3xl" innerClassName="grid gap-5 p-5 sm:grid-cols-2">
                            <div className="flex flex-col gap-3">
                                <span className="font-editorial text-xl">{__('Supplier invoices')}</span>
                                {lessons().map((m, i) => (
                                    <div key={m.module} className={cn('flex flex-col gap-1.5 transition-all duration-500', on ? 'opacity-100' : 'opacity-0')} style={{ transitionDelay: `${200 + i * 150}ms` }}>
                                        <span className={cn(mono, 'text-[var(--ds-brand)]')}>{m.module}</span>
                                        {m.items.map(([, name]) => <span key={name} className="flex items-center gap-2 text-sm"><Play className="size-3 fill-current text-[var(--ds-brand)]" aria-hidden />{name}</span>)}
                                    </div>
                                ))}
                                <Badge variant="outline" className="self-start">{__('Final quiz · pass at 80 %')}</Badge>
                            </div>
                            <div className="flex flex-col gap-2">
                                <span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{__('Accounting · 6 people')}</span>
                                {learners().slice(0, 4).map((l, i) => (
                                    <div key={l.name} className={cn('flex items-center gap-2 text-xs transition-all duration-500', on ? 'opacity-100' : 'opacity-0')} style={{ transitionDelay: `${400 + i * 100}ms` }}>
                                        <span className="w-14">{l.name}</span>
                                        <span className="h-1.5 flex-1 overflow-hidden rounded-full bg-[var(--ds-text-primary)]/10"><span className="block h-full bg-[var(--ds-brand)] transition-all duration-700" style={{ width: on ? `${l.p}%` : 0, transitionDelay: `${500 + i * 100}ms` }} /></span>
                                    </div>
                                ))}
                            </div>
                        </DottedFrameCard>
                    </div>
                </div>
                <SeeInFilm at={COURSE_AT.problem} onSeek={onSeek} />
            </div>
        </section>
    );
}

// ───────────────────────── 2. a course, told as you scroll ─────────────────────────

export function DescribeScene({ active }) {
    const ask = __('A course on entering supplier invoices in our ERP, for the accounting team.');
    const [n, setN] = useState(0);
    const ran = useRef(false);
    useEffect(() => {
        if (!active || ran.current) return undefined;
        ran.current = true;
        if (still()) { setN(ask.length); return undefined; }
        const id = window.setInterval(() => setN((x) => { if (x + 1 >= ask.length) window.clearInterval(id); return x + 1; }), 22);
        return () => window.clearInterval(id);
    }, [active]);
    const done = n >= ask.length;
    return (
        <div className={cn(card, 'flex w-full flex-col gap-4 p-5')}>
            <p className="self-end rounded-2xl bg-[var(--ds-fill-nav-active)] px-4 py-2.5 text-sm">{ask.slice(0, n)}{!done && <span className="ml-0.5 inline-block h-4 w-0.5 animate-pulse bg-[var(--ds-brand)] align-middle" />}</p>
            <div className={cn('flex items-center gap-2 self-end rounded-lg border border-[var(--ds-border-divider)] px-3 py-2 transition-all duration-500 dark:border-white/[0.08]', done ? 'opacity-100' : 'translate-y-2 opacity-0')}>
                <FileText className="size-4 text-[var(--ds-brand)]" aria-hidden /><span className="font-mono text-xs">procedure_factures.pdf</span>
            </div>
            {done && <div className="al-pop flex items-center gap-3 text-sm text-[var(--ds-text-secondary)]"><Orb size={28} speaking={false} />{__('The agent reads the procedure and proposes an outline.')}</div>}
        </div>
    );
}

export function OutlineScene({ active }) {
    const [added, setAdded] = useState(false);
    const [ok, setOk] = useState(false);
    useEffect(() => { if (!active) { setAdded(false); setOk(false); } }, [active]);
    const mods = lessons();
    return (
        <div className={cn(card, 'flex w-full flex-col gap-4 p-5')}>
            <div className="flex items-center justify-between"><span className="font-editorial text-xl">{__('Supplier invoices')}</span><Badge className={cn(ok && 'bg-[var(--ds-brand)] text-white')}>{ok ? __('Outline validated') : __('Outline to validate')}</Badge></div>
            {mods.map((m, i) => (
                <div key={m.module} className={cn('flex flex-col gap-1.5 transition-all duration-500', active ? 'opacity-100' : 'translate-y-2 opacity-0')} style={{ transitionDelay: `${i * 150}ms` }}>
                    <span className={cn(mono, 'text-[var(--ds-brand)]')}>{m.module}</span>
                    {m.items.map(([kind, name]) => <span key={name} className="flex items-center justify-between rounded-lg bg-[var(--ds-surface-0)]/60 px-3 py-2 text-sm"><span>{name}</span><span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{kind}</span></span>)}
                    {i === 1 && added && <span className="al-pop flex items-center justify-between rounded-lg border border-[var(--ds-brand)]/50 bg-[var(--ds-brand)]/[0.06] px-3 py-2 text-sm"><span>{__('Cancel a wrong invoice')}</span><span className={cn(mono, 'text-[var(--ds-brand)]')}>{__('Video')}</span></span>}
                </div>
            ))}
            <div className="flex flex-wrap gap-2">
                <Button variant="outline" size="sm" disabled={added || ok} onClick={() => setAdded(true)}>{__('Add: how to cancel an invoice')}</Button>
                <Button variant="brand" size="sm" className="ml-auto" disabled={ok} onClick={() => setOk(true)}>{ok ? <><Check aria-hidden />{__('Validated')}</> : __('Validate the outline')}</Button>
            </div>
        </div>
    );
}

export function BuildScene({ active }) {
    const items = [...lessons().flatMap((m) => m.items), [__('Quiz'), __('Final quiz')]];
    const [n, setN] = useState(0);
    const [run, setRun] = useState(0);
    useEffect(() => {
        if (!active) return undefined;
        if (still()) { setN(items.length); return undefined; }
        setN(0);
        const id = window.setInterval(() => setN((x) => { if (x >= items.length) { window.clearInterval(id); return x; } return x + 1; }), 700);
        return () => window.clearInterval(id);
    }, [active, run]);
    return (
        <div className={cn(card, 'flex w-full flex-col gap-3 p-5')}>
            <div className="flex items-center gap-3"><Orb size={28} speaking={n < items.length} /><span className="text-sm font-medium">{n < items.length ? __('The agent builds the course, module by module.') : __('The course is ready to publish.')}</span></div>
            {items.map(([kind, name], i) => (
                <div key={name} className="flex items-center gap-3 rounded-lg bg-[var(--ds-surface-0)]/60 px-3 py-2 text-sm">
                    <span className={cn('flex size-5 items-center justify-center rounded-full transition-colors duration-300', i < n ? 'bg-[var(--ds-brand)] text-white' : i === n ? 'animate-pulse bg-[var(--ds-brand)]/25' : 'bg-[var(--ds-text-primary)]/10')}>{i < n && <Check className="size-3" aria-hidden />}</span>
                    <span className={cn('flex-1', i < n ? 'text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-muted)]')}>{name}</span>
                    <span className={cn(mono, i < n ? 'text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]')}>{i < n ? (kind === __('Video') ? __('Filmed') : __('Written')) : kind}</span>
                </div>
            ))}
            <Button variant="ghost" size="xs" className="self-end" onClick={() => setRun((r) => r + 1)}><RotateCcw aria-hidden />{__('Again')}</Button>
        </div>
    );
}

export function FollowScene({ active }) {
    const all = learners(), labels = stateLabel();
    const [filter, setFilter] = useState('all');
    useEffect(() => { if (!active) setFilter('all'); }, [active]);
    const shown = all.filter((l) => filter === 'all' || l.s === filter);
    const filters = [['all', __('All of them')], ['done', labels.done], ['progress', labels.progress], ['late', labels.late]];
    return (
        <div className={cn(card, 'flex w-full flex-col gap-3 p-5')}>
            <div className="flex flex-wrap items-center gap-2">
                <span className="mr-auto flex items-center gap-2 text-sm font-medium"><Users className="size-4 text-[var(--ds-text-muted)]" aria-hidden />{__('Accounting')}</span>
                <Badge variant="outline">{__('Due date · Friday 18 December')}</Badge>
            </div>
            <div className="grid grid-cols-4 gap-1">
                {filters.map(([k, label]) => <Button key={k} variant={filter === k ? 'secondary' : 'ghost'} size="xs" onClick={() => setFilter(k)} className={cn(filter === k && 'text-[var(--ds-brand)]')}>{label}</Button>)}
            </div>
            <div className="flex min-h-[220px] flex-col gap-2">
                {shown.map((l) => (
                    <div key={l.name} className="al-pop flex items-center gap-3 rounded-lg bg-[var(--ds-surface-0)]/60 px-3 py-2 text-sm">
                        <span className="w-16 font-medium">{l.name}</span>
                        <span className="h-1.5 flex-1 overflow-hidden rounded-full bg-[var(--ds-text-primary)]/10"><span className={cn('block h-full', l.s === 'late' ? 'bg-[var(--ds-text-muted)]' : 'bg-[var(--ds-brand)]')} style={{ width: `${l.p}%` }} /></span>
                        <span className={cn(mono, 'w-20 text-right', l.s === 'done' ? 'text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]')}>{labels[l.s]}</span>
                    </div>
                ))}
            </div>
            <p className="flex items-center gap-2 text-xs text-[var(--ds-text-muted)]"><BellRing className="size-3.5 text-[var(--ds-brand)]" aria-hidden />{__('Reminders go out on their own before the due date, at the rhythm you set.')}</p>
        </div>
    );
}

export function CourseStory({ page, onSeek }) {
    const story = [
        { at: COURSE_AT.course, ...page.steps[0], Scene: DescribeScene },
        { at: COURSE_AT.course, ...page.steps[1], Scene: OutlineScene },
        { at: COURSE_AT.course, ...page.steps[2], Scene: BuildScene },
        { at: COURSE_AT.tracking, ...page.steps[3], Scene: FollowScene },
    ];
    return <ScrollStory badge={__('How it works')} title={__('A course, from the request to the tracking.')} steps={story} onSeek={onSeek} />;
}

// ───────────────────────── 3. updated by chapter ─────────────────────────

/** simulate a new version of the software: the agent replays the chapters, two have changed, they wait for you */
export function UpdateByChapter({ page, onSeek }) {
    const chaps = [__('Open the purchasing module'), __('Enter the header'), __('Enter the lines'), __('Match the order'), __('Approve the invoice')];
    const touched = [1, 3];
    const [phase, setPhase] = useState('idle'); // idle → scanning → filming → waiting → validated
    const [k, setK] = useState(0);
    useEffect(() => {
        if (phase === 'scanning') {
            if (still()) { setK(chaps.length); setPhase('waiting'); return undefined; }
            const id = window.setInterval(() => setK((x) => { if (x + 1 >= chaps.length) { window.clearInterval(id); window.setTimeout(() => setPhase('filming'), 400); } return x + 1; }), 380);
            return () => window.clearInterval(id);
        }
        if (phase === 'filming') { const id = window.setTimeout(() => setPhase('waiting'), 1800); return () => window.clearTimeout(id); }
        return undefined;
    }, [phase]);
    const lead = page.features.find((f) => f.lead);
    return (
        <section id="mise-a-jour" className="scroll-mt-20 bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
            <div className={cn(wrap, 'grid grid-cols-1 items-center gap-12 lg:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]')}>
                <Reveal className="flex flex-col gap-5">
                    <BracketBadge>{__('Updated by chapter')}</BracketBadge>
                    <h2 className={h2}>{__('Your software changes.')} <span className="text-[var(--ds-brand)]">{__('Only what changed is filmed again.')}</span></h2>
                    <p className="text-sm leading-7 text-[var(--ds-text-secondary)] sm:text-base">{lead?.text} {__('Your teams keep the previous video until you validate.')}</p>
                    <SeeInFilm at={COURSE_AT.update} onSeek={onSeek} />
                </Reveal>
                <Reveal delay={150}>
                    <div className={cn(card, 'flex flex-col gap-3 p-5')}>
                        <div className="flex items-center gap-2">
                            <span className="mr-auto text-sm font-medium">{__('Supplier invoices · 5 chapters')}</span>
                            {phase === 'idle'
                                ? <Button variant="brand" size="sm" onClick={() => { setK(0); setPhase('scanning'); }}><RefreshCw aria-hidden />{__('Simulate a new version')}</Button>
                                : <Badge className="bg-[var(--ds-brand)] text-white">{__('New version')}</Badge>}
                        </div>
                        {chaps.map((c, i) => {
                            const scanned = phase !== 'idle' && i < k, hit = touched.includes(i);
                            const st = !scanned ? (phase === 'scanning' && i === k ? __('Replaying…') : '') : !hit ? __('Unchanged') : phase === 'filming' ? __('Filmed again…') : phase === 'validated' ? __('Validated') : phase === 'waiting' ? __('Waits for your approval') : __('Screen changed');
                            return (
                                <div key={c} className={cn('flex items-center gap-3 rounded-lg border px-3 py-2.5 text-sm transition-colors duration-300', scanned && hit ? 'border-[var(--ds-brand)]/50 bg-[var(--ds-brand)]/[0.05]' : 'border-transparent bg-[var(--ds-surface-0)]/60')}>
                                    <span className={cn('font-mono text-xs', scanned && hit ? 'text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]')}>{i + 1}</span>
                                    <span className="flex-1">{c}</span>
                                    <span className={cn(mono, scanned && hit ? 'text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]')}>{st}</span>
                                </div>
                            );
                        })}
                        <div className="flex flex-wrap items-center gap-2 pt-1">
                            <span className="mr-auto text-xs text-[var(--ds-text-muted)]">{phase === 'validated' ? __('Your teams now see the new video.') : __('Your teams keep the previous video until you validate.')}</span>
                            {phase === 'waiting' && <Button variant="brand" size="sm" onClick={() => setPhase('validated')}>{__('Validate 2 chapters')}</Button>}
                            {phase === 'validated' && <Button variant="ghost" size="xs" onClick={() => { setPhase('idle'); setK(0); }}><RotateCcw aria-hidden />{__('Again')}</Button>}
                        </div>
                    </div>
                </Reveal>
            </div>
        </section>
    );
}

// ───────────────────────── 4. a certificate anyone can check ─────────────────────────

export function CheckCertificate({ onSeek }) {
    const CODE = 'DBX-7Q4K-2M9P';
    const [code, setCode] = useState(CODE);
    const [res, setRes] = useState(null); // null | 'ok' | 'unknown'
    const check = (e) => { e.preventDefault(); setRes(code.trim().toUpperCase() === CODE ? 'ok' : 'unknown'); };
    return (
        <section id="attestation" className="scroll-mt-20 bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
            <div className={cn(wrap, 'grid grid-cols-1 items-center gap-12 lg:grid-cols-2')}>
                <Reveal delay={150} className="order-2 lg:order-1">
                    <div className={cn(card, 'relative flex flex-col items-center gap-2 overflow-hidden p-8 text-center')}>
                        <span className="pointer-events-none absolute inset-3 rounded-xl border border-[var(--ds-brand)]/40" />
                        <Award className="size-8 text-[var(--ds-brand)]" strokeWidth={1.5} aria-hidden />
                        <span className={cn(mono, 'text-[var(--ds-brand)]')}>{__('Certificate')}</span>
                        <span className="font-editorial text-4xl">Awa Diallo</span>
                        <span className="text-sm text-[var(--ds-text-secondary)]">{__('has followed and passed')}</span>
                        <span className="font-medium">{__('Supplier invoices')}</span>
                        <span className={cn(mono, 'mt-4 text-[var(--ds-text-muted)]')}>{__('Code')} · {CODE}</span>
                    </div>
                </Reveal>
                <Reveal className="order-1 flex flex-col gap-5 lg:order-2">
                    <BracketBadge>{__('Certificates')}</BracketBadge>
                    <h2 className={h2}>{__('A certificate,')} <span className="text-[var(--ds-brand)]">{__('that anyone can check.')}</span></h2>
                    <p className="text-sm leading-7 text-[var(--ds-text-secondary)] sm:text-base">{__('The quiz is passed, the certificate is delivered with its code. Your client, an auditor or a recruiter checks it online.')}</p>
                    <form onSubmit={check} className="flex gap-2">
                        <Input value={code} onChange={(e) => { setCode(e.target.value); setRes(null); }} aria-label={__('Certificate code')} className="font-mono" />
                        <Button type="submit" variant="brand"><ShieldCheck aria-hidden />{__('Check')}</Button>
                    </form>
                    {res === 'ok' && <p className="al-pop flex items-center gap-2 text-sm font-medium text-[var(--ds-brand)]"><Check className="size-4" aria-hidden />{__('Valid certificate · Awa Diallo · Supplier invoices')}</p>}
                    {res === 'unknown' && <p className="al-pop text-sm text-[var(--ds-text-secondary)]">{__('No certificate has this code.')}</p>}
                    <SeeInFilm at={COURSE_AT.certificate} onSeek={onSeek} />
                </Reveal>
            </div>
        </section>
    );
}

// ───────────────────────── 5. everything else it does ─────────────────────────

const ICONS = [RefreshCw, Layers, Timer, Award, Users, ShoppingBag, GitBranch, MonitorPlay];
export function FeatureGrid({ page, icons = ICONS }) {
    return (
        <section id="fonctionnalites" className="scroll-mt-20 bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
            <div className={cn(wrap, 'flex flex-col gap-10')}>
                <Reveal className="flex max-w-2xl flex-col gap-4">
                    <BracketBadge>{__('Features')}</BracketBadge>
                    <h2 className={h2}>{page.featuresTitle ?? __('Everything it does.')}</h2>
                </Reveal>
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    {page.features.map(({ title, text, lead }, i) => {
                        const Icon = icons[i % icons.length];
                        return (
                            <Reveal key={title} delay={(i % 3) * 80} className={cn(lead && 'sm:col-span-2')}>
                                <DottedFrameCard
                                    as="article"
                                    padding="sm"
                                    className="group flex h-full transition-transform duration-300 hover:-translate-y-1"
                                    innerClassName={cn('flex flex-1 flex-col gap-3 p-5 transition-colors duration-200', lead ? 'border-[var(--ds-brand)]/40 bg-[var(--ds-brand)]/[0.05]' : 'group-hover:border-[var(--ds-border)]')}
                                >
                                    <span className="flex size-10 items-center justify-center rounded-xl bg-[var(--ds-brand)]/10 text-[var(--ds-brand)] transition-transform duration-300 group-hover:scale-110 group-hover:rotate-[-6deg]"><Icon className="size-5" stroke={1.5} aria-hidden /></span>
                                    <h3 className="text-base font-semibold tracking-tight">{title}</h3>
                                    <p className="text-sm leading-6 text-[var(--ds-text-secondary)]">{text}</p>
                                </DottedFrameCard>
                            </Reveal>
                        );
                    })}
                </div>
                <ul className="flex flex-wrap gap-2">
                    {page.gives.map((give) => <li key={give} className="inline-flex items-center gap-2 rounded-full border border-[var(--ds-border-divider)] bg-[var(--ds-surface-0)] px-3.5 py-1.5 text-sm dark:border-white/[0.1]"><GraduationCap className="size-3.5 text-[var(--ds-brand)]" aria-hidden />{give}</li>)}
                </ul>
            </div>
        </section>
    );
}
