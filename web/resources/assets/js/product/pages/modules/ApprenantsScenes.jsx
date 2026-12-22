import { useEffect, useRef, useState } from 'react';
import { IconAward as Award, IconBook as BookOpen, IconCheck as Check, IconClock as Clock, IconFileText as FileText, IconInbox as Inbox, IconMessageQuestion as MessageCircleQuestion, IconPlayerPlay as Play, IconRotate as RotateCcw, IconDeviceMobile as Smartphone, IconUser as UserRound, IconUsers as Users } from '@tabler/icons-react';
import { __ } from '../../../base/translate';
import { cn } from '../../lib';
import { Button } from '../../ui/button';
import { Badge } from '../../ui/misc';
import { scrollAreaClass } from '../../ui/scroll-area';
import { Switch } from '../../ui/switch';
import { BracketBadge, DottedFrameCard } from '../welcome/ConversePrimitives';
import { Orb, Reveal, ScrollStory, SeeInFilm, card, h2, mono, still, useSeen, wrap } from './FilmPage';

// The interactive scenes of the Learners page, each one a moment of its film (apprenants-film/ at the root of the
// repository). The learner is the film's: Awa, accounting, supplier invoices.
export const LEARNER_AT = { problem: 0, ask: 3.8, answer: 7.4, unknown: 12.0, phone: 16.1, certificate: 20.1 };

/** a video that jumps to the moment the answer comes from */
function MiniPlayer({ at, label, play }) {
    return (
        <div className="flex flex-col gap-2 rounded-xl bg-[var(--ds-surface-0)] p-3">
            <div className="flex h-20 flex-col justify-center gap-2 rounded-lg bg-[var(--ds-surface-1)] px-4 sm:h-24">
                {[70, 45, 85, 55].map((w, i) => <span key={i} className={cn('h-1.5 rounded-full', i === 2 ? 'bg-[var(--ds-brand)]/40' : 'bg-[var(--ds-text-primary)]/10')} style={{ width: `${w}%` }} />)}
            </div>
            <div className="relative h-1.5 rounded-full bg-[var(--ds-text-primary)]/10">
                <span className="absolute inset-y-0 left-0 rounded-full bg-[var(--ds-brand)] transition-all duration-1000 ease-[cubic-bezier(.3,.7,.2,1)]" style={{ width: play ? `${at}%` : '3%' }} />
                <span className="absolute top-1/2 size-3 -translate-x-1/2 -translate-y-1/2 rounded-full bg-[var(--ds-brand)] transition-all duration-1000 ease-[cubic-bezier(.3,.7,.2,1)]" style={{ left: play ? `${at}%` : '3%' }} />
            </div>
            <span className={cn(mono, play ? 'text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]')}>{play ? label : '00:00'}</span>
        </div>
    );
}

// ───────────────────────── 1. the answer exists; nobody finds it in time ─────────────────────────

export function AnswerSwitch({ page, onSeek }) {
    const ref = useRef(null), seen = useSeen(ref, { threshold: 0.45 });
    const [on, setOn] = useState(false);
    const touched = useRef(false);
    useEffect(() => {
        if (!seen || touched.current) return undefined;
        const id = window.setTimeout(() => { if (!touched.current) setOn(true); }, 2600);
        return () => window.clearTimeout(id);
    }, [seen]);
    const before = [
        [true, __('Do you know how to make a credit note on a paid invoice?')],
        [false, __('No idea, ask Paul.')],
        [true, __('Paul, are you there?')],
        [false, __('Paul is on leave until Monday.')],
    ];
    return (
        <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
            <div className={cn(wrap, 'flex flex-col gap-12')}>
                <Reveal className="flex flex-col items-start gap-5 lg:flex-row lg:items-end lg:justify-between">
                    <div className="flex max-w-2xl flex-col gap-4">
                        <BracketBadge>{__('Today')}</BracketBadge>
                        <h2 className={h2}>{__('The answer exists.')} <span className="text-[var(--ds-text-muted)]">{__('Nobody finds it in time.')}</span></h2>
                        <p className="text-sm leading-7 text-[var(--ds-text-secondary)] sm:text-base">{page.problem.join(' ')}</p>
                    </div>
                    <label className="flex shrink-0 cursor-pointer items-center gap-3 text-sm font-medium">
                        <span className={cn('transition-colors', on ? 'text-[var(--ds-text-muted)]' : 'text-[var(--ds-text-primary)]')}>{__('Asking around')}</span>
                        <Switch checked={on} onCheckedChange={(v) => { touched.current = true; setOn(v); }} aria-label={__('With the assistant')} />
                        <span className={cn('transition-colors', on ? 'text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]')}>{__('With the assistant')}</span>
                    </label>
                </Reveal>
                <div ref={ref} className="relative min-h-[300px]">
                    <div className={cn(card, 'mx-auto flex max-w-2xl flex-col gap-2.5 p-5 transition-all duration-700 ease-[cubic-bezier(.2,.7,.2,1)]', on ? 'pointer-events-none scale-95 opacity-0 blur-sm' : 'opacity-100')}>
                        {before.map(([mine, s], i) => (
                            <p key={s} className={cn('max-w-[80%] rounded-2xl px-4 py-2 text-sm transition-all duration-500', mine ? 'self-end bg-[var(--ds-fill-nav-active)]' : 'self-start bg-[var(--ds-text-primary)]/[0.04] text-[var(--ds-text-secondary)]', seen ? 'translate-y-0 opacity-100' : 'translate-y-2 opacity-0')} style={{ transitionDelay: `${i * 350}ms` }}>{s}</p>
                        ))}
                        <span className={cn(mono, 'flex items-center gap-1.5 self-center pt-2 text-[var(--ds-text-muted)]')}><Clock className="size-3" aria-hidden />{__('Still waiting, 2 days later')}</span>
                    </div>
                    <div className={cn('absolute inset-0 flex items-center justify-center transition-all duration-700 ease-[cubic-bezier(.2,.7,.2,1)]', on ? 'scale-100 opacity-100' : 'pointer-events-none scale-90 opacity-0')} aria-hidden={!on}>
                        <DottedFrameCard padding="sm" className="w-full max-w-2xl" innerClassName="flex flex-col gap-3 p-5">
                            <p className="self-end rounded-2xl bg-[var(--ds-fill-nav-active)] px-4 py-2 text-sm">{before[0][1]}</p>
                            <div className="flex items-start gap-3"><Orb size={28} speaking={false} /><p className="rounded-2xl bg-[var(--ds-brand)]/[0.08] px-4 py-2 text-sm">{__('Create a credit note from the paid invoice, then match it with the payment.')}</p></div>
                            <div className="flex flex-wrap items-center gap-2 pl-10">
                                <Badge variant="outline" className="gap-1"><BookOpen className="size-3" aria-hidden />{__('Supplier invoices · lesson 3')}</Badge>
                                <Badge className="gap-1 bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]"><Play className="size-3 fill-current" aria-hidden />01:24</Badge>
                                <span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{__('A few seconds later')}</span>
                            </div>
                        </DottedFrameCard>
                    </div>
                </div>
                <SeeInFilm at={LEARNER_AT.problem} onSeek={onSeek} />
            </div>
        </section>
    );
}

// ───────────────────────── 2. try the assistant ─────────────────────────

export function TryTheAssistant({ page, onSeek }) {
    const qs = [
        { q: __('How do I make a credit note on a paid invoice?'), a: __('Create a credit note from the paid invoice, then match it with the payment.'), src: __('Supplier invoices · lesson 3'), at: 47, label: '01:24 · ' + __('Create a credit note') },
        { q: __('Where do I enter the order number?'), a: __('In the header of the invoice, in the « Order » field, as shown in lesson 1.'), src: __('Supplier invoices · lesson 1'), at: 12, label: '00:18 · ' + __('Enter an invoice') },
        { q: __('How do I export to our payroll software?'), a: null },
    ];
    const ref = useRef(null), seen = useSeen(ref, { threshold: 0.4 });
    const [cur, setCur] = useState(null);
    const [phase, setPhase] = useState('idle'); // thinking → answering → done
    const [n, setN] = useState(0);
    const ask = (i) => { setCur(i); setN(0); setPhase('thinking'); };
    useEffect(() => { if (seen && cur === null) { const id = window.setTimeout(() => ask(0), 900); return () => window.clearTimeout(id); } return undefined; }, [seen]);
    const item = cur === null ? null : qs[cur];
    const convo = useRef(null); // the latest of the conversation stays in view
    const text = item ? (item.a ?? __('I cannot find this in your courses. I have sent your question to your creators.')) : '';
    useEffect(() => {
        if (phase === 'thinking') { const id = window.setTimeout(() => setPhase('answering'), still() ? 0 : 700); return () => window.clearTimeout(id); }
        if (phase === 'answering') {
            if (still()) { setN(text.length); setPhase('done'); return undefined; }
            const id = window.setInterval(() => setN((x) => { if (x + 1 >= text.length) { window.clearInterval(id); setPhase('done'); } return x + 1; }), 20);
            return () => window.clearInterval(id);
        }
        return undefined;
    }, [phase]);
    useEffect(() => { const c = convo.current; if (c) c.scrollTop = c.scrollHeight; }, [n, phase, cur]);
    const lead = page.features.find((f) => f.lead);
    return (
        <section ref={ref} id="assistant" className="scroll-mt-20 bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
            <div className={cn(wrap, 'grid grid-cols-1 items-center gap-12 lg:grid-cols-2')}>
                <Reveal className="flex flex-col gap-5">
                    <BracketBadge>{__('Try the assistant')}</BracketBadge>
                    <h2 className={h2}>{__('A question,')} <span className="text-[var(--ds-brand)]">{__('the answer and the moment of the video.')}</span></h2>
                    <p className="text-sm leading-7 text-[var(--ds-text-secondary)] sm:text-base">{lead?.text}</p>
                    <p className="flex items-start gap-2 text-sm leading-6 text-[var(--ds-text-secondary)]"><Inbox className="mt-0.5 size-4 shrink-0 text-[var(--ds-brand)]" aria-hidden />{page.features[1].text}</p>
                    <SeeInFilm at={LEARNER_AT.answer} onSeek={onSeek} />
                </Reveal>
                <Reveal delay={150}>
                    <div className={cn(card, 'flex h-[min(540px,calc(100svh-7rem))] min-h-[400px] flex-col gap-3 p-5')}>
                        <div className="flex items-center gap-3 border-b border-[var(--ds-border-divider)] pb-4 dark:border-white/[0.08]">
                            <Orb size={32} speaking={phase === 'answering'} />
                            <span className="font-medium">{__('Assistant')}</span>
                            <span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{__('answers from your courses')}</span>
                        </div>
                        {/* the conversation scrolls inside the card: the card never grows taller than the screen */}
                        <div ref={convo} className={scrollAreaClass({ className: 'flex min-h-0 flex-1 flex-col gap-3 pr-1' })}>
                        {item && <p key={`q${cur}`} className="al-pop self-end rounded-2xl bg-[var(--ds-fill-nav-active)] px-4 py-2.5 text-sm">{item.q}</p>}
                        {phase === 'thinking' && <span className="flex gap-1.5 px-2">{[0, 1, 2].map((i) => <span key={i} className="size-2 animate-bounce rounded-full bg-[var(--ds-text-muted)]" style={{ animationDelay: `${i * 0.12}s` }} />)}</span>}
                        {item && (phase === 'answering' || phase === 'done') && <p className="max-w-[90%] rounded-2xl bg-[var(--ds-brand)]/[0.08] px-4 py-2.5 text-sm">{text.slice(0, n)}</p>}
                        {item && phase === 'done' && (item.a ? (
                            <div key={`s${cur}`} className="al-pop flex flex-col gap-2">
                                <Badge variant="outline" className="gap-1 self-start"><BookOpen className="size-3" aria-hidden />{item.src}</Badge>
                                <MiniPlayer at={item.at} label={item.label} play />
                            </div>
                        ) : (
                            <div key={`u${cur}`} className="al-pop flex items-center gap-3 rounded-xl border border-[var(--ds-brand)]/40 bg-[var(--ds-brand)]/[0.05] p-3 text-sm">
                                <MessageCircleQuestion className="size-5 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                                <span className="flex-1">{__('In Inspiration, « Asked by your employees »: your creators can turn it into a tutorial.')}</span>
                            </div>
                        ))}
                        </div>
                        <div className="grid shrink-0 grid-cols-1 gap-2">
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

// ───────────────────────── 3. the learner's day, told as you scroll ─────────────────────────

function AskScene({ active }) {
    const q = __('How do I make a credit note on a paid invoice?');
    const [n, setN] = useState(0);
    const ran = useRef(false);
    useEffect(() => {
        if (!active || ran.current) return undefined;
        ran.current = true;
        if (still()) { setN(q.length); return undefined; }
        const id = window.setInterval(() => setN((x) => { if (x + 1 >= q.length) window.clearInterval(id); return x + 1; }), 30);
        return () => window.clearInterval(id);
    }, [active]);
    return (
        <div className={cn(card, 'flex w-full flex-col gap-4 p-5')}>
            <div className="flex items-center gap-3"><span className="flex size-9 items-center justify-center rounded-full bg-[var(--ds-text-primary)]/10"><UserRound className="size-4" aria-hidden /></span><span className="text-sm font-medium">Awa · {__('Accounting')}</span><span className={cn(mono, 'ml-auto text-[var(--ds-text-muted)]')}>15:00</span></div>
            <div className="rounded-xl border border-[var(--ds-brand)]/40 bg-[var(--ds-surface-0)] px-4 py-3 text-sm">{q.slice(0, n)}{n < q.length && <span className="ml-0.5 inline-block h-4 w-0.5 animate-pulse bg-[var(--ds-brand)] align-middle" />}</div>
            <p className="text-xs text-[var(--ds-text-muted)]">{__('In her own words: no keyword to guess, no folder to search.')}</p>
        </div>
    );
}

export function AnswerScene({ active }) {
    const [play, setPlay] = useState(false);
    useEffect(() => {
        if (!active) { setPlay(false); return undefined; }
        const id = window.setTimeout(() => setPlay(true), still() ? 0 : 900);
        return () => window.clearTimeout(id);
    }, [active]);
    return (
        <div className={cn(card, 'flex w-full flex-col gap-3 p-5')}>
            <div className="flex items-start gap-3"><Orb size={28} speaking={active && !play} /><p className="rounded-2xl bg-[var(--ds-brand)]/[0.08] px-4 py-2.5 text-sm">{__('Create a credit note from the paid invoice, then match it with the payment.')}</p></div>
            <Badge variant="outline" className="gap-1 self-start"><BookOpen className="size-3" aria-hidden />{__('Supplier invoices · lesson 3')}</Badge>
            <MiniPlayer at={47} label={'01:24 · ' + __('Create a credit note')} play={play} />
            <Button variant="ghost" size="xs" className="self-end" onClick={() => { setPlay(false); window.setTimeout(() => setPlay(true), 400); }}><RotateCcw aria-hidden />{__('Again')}</Button>
        </div>
    );
}

function CourseScene({ active }) {
    const ls = [__('Enter an invoice'), __('The accounts to use'), __('Create a credit note'), __('Match the order')];
    const [n, setN] = useState(1);
    useEffect(() => {
        if (!active) return undefined;
        if (still()) { setN(ls.length); return undefined; }
        setN(1);
        const id = window.setInterval(() => setN((x) => { if (x >= ls.length) { window.clearInterval(id); return x; } return x + 1; }), 800);
        return () => window.clearInterval(id);
    }, [active]);
    return (
        <DottedFrameCard padding="md" className="mx-auto w-full max-w-[332px]" innerClassName="flex w-full max-w-[300px] flex-col gap-3 rounded-[28px] p-4">
            <span className="mx-auto h-5 w-20 rounded-full bg-[var(--ds-text-primary)]/10" />
            <span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{__('My courses')}</span>
            <span className="font-editorial text-xl">{__('Supplier invoices')}</span>
            <div className="h-1.5 overflow-hidden rounded-full bg-[var(--ds-text-primary)]/10"><div className="h-full bg-[var(--ds-brand)] transition-all duration-500" style={{ width: `${(n / ls.length) * 80 + 10}%` }} /></div>
            {ls.map((l, i) => (
                <div key={l} className={cn('flex items-center gap-2.5 rounded-xl border px-3 py-2.5 text-sm transition-colors duration-300', i === n ? 'border-[var(--ds-brand)]/50' : 'border-transparent bg-[var(--ds-surface-0)]/60')}>
                    <span className={cn('flex size-5 items-center justify-center rounded-full', i < n ? 'bg-[var(--ds-brand)] text-white' : 'bg-[var(--ds-text-primary)]/10')}>{i < n && <Check className="size-3" aria-hidden />}</span>
                    <span className={cn(i <= n ? 'text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-muted)]')}>{l}</span>
                </div>
            ))}
            <span className={cn(mono, 'flex items-center gap-1.5 text-[var(--ds-text-muted)]')}><Smartphone className="size-3" aria-hidden />{__('Nothing to install')}</span>
        </DottedFrameCard>
    );
}

export function CertificateScene({ active }) {
    const [k, setK] = useState(0); // 0 quiz · 1 certificate · 2 manager
    useEffect(() => {
        if (!active) { setK(0); return undefined; }
        if (still()) { setK(2); return undefined; }
        const a = window.setTimeout(() => setK(1), 1100), b = window.setTimeout(() => setK(2), 2600);
        return () => { window.clearTimeout(a); window.clearTimeout(b); };
    }, [active]);
    return (
        <div className={cn(card, 'grid w-full gap-4 p-5 sm:grid-cols-2')}>
            <div className="flex flex-col items-center justify-center gap-2 rounded-xl bg-[var(--ds-surface-0)] p-5 text-center">
                {k === 0 ? (
                    <><span className="al-pop font-mono text-5xl font-semibold">90 %</span><Badge className="bg-[var(--ds-brand)] text-white">{__('Quiz passed')}</Badge></>
                ) : (
                    <div className="al-pop flex flex-col items-center gap-1.5"><Award className="size-7 text-[var(--ds-brand)]" strokeWidth={1.5} aria-hidden /><span className={cn(mono, 'text-[var(--ds-brand)]')}>{__('Certificate')}</span><span className="font-editorial text-2xl">Awa Diallo</span><span className="text-xs text-[var(--ds-text-secondary)]">{__('Supplier invoices')}</span><span className={cn(mono, 'mt-2 text-[var(--ds-text-muted)]')}>{__('Checkable online')}</span></div>
                )}
            </div>
            <div className={cn('flex flex-col gap-2 transition-all duration-500', k === 2 ? 'opacity-100' : 'translate-y-2 opacity-30')}>
                <span className={cn(mono, 'flex items-center gap-1.5 text-[var(--ds-text-muted)]')}><Users className="size-3" aria-hidden />{__('My team · manager')}</span>
                {[['Awa', k === 2 ? 100 : 80, k === 2], ['Moussa', 100, true], ['Fatou', 60, false], ['Kofi', 10, false]].map(([name, p, done]) => (
                    <div key={name} className={cn('flex items-center gap-2 rounded-lg px-2.5 py-2 text-xs', name === 'Awa' && k === 2 ? 'bg-[var(--ds-brand)]/10' : 'bg-[var(--ds-surface-0)]/60')}>
                        <span className="w-14 font-medium">{name}</span>
                        <span className="h-1.5 flex-1 overflow-hidden rounded-full bg-[var(--ds-text-primary)]/10"><span className="block h-full bg-[var(--ds-brand)] transition-all duration-700" style={{ width: `${p}%` }} /></span>
                        {done && <Check className="size-3.5 text-[var(--ds-brand)]" aria-hidden />}
                    </div>
                ))}
            </div>
        </div>
    );
}

export function LearnerStory({ page, onSeek }) {
    const story = [
        { at: LEARNER_AT.ask, ...page.steps[0], Scene: AskScene },
        { at: LEARNER_AT.answer, ...page.steps[1], Scene: AnswerScene },
        { at: LEARNER_AT.phone, ...page.steps[2], Scene: CourseScene },
        { at: LEARNER_AT.certificate, ...page.steps[3], Scene: CertificateScene },
    ];
    return <ScrollStory badge={__('How it works')} title={__('A learner, from the question to the certificate.')} steps={story} onSeek={onSeek} />;
}

// ───────────────────────── 4. their space, on a phone ─────────────────────────

export function PhoneSpace({ onSeek }) {
    const tabs = [['mine', __('Courses')], ['catalogue', __('Catalogue')], ['certs', __('Certificates')]];
    const [tab, setTab] = useState('catalogue');
    const cats = [__('All'), __('Accounting'), __('Sales team'), __('Safety')];
    const [cat, setCat] = useState(0);
    const courses = [[__('Supplier invoices'), 1, '45 min'], [__('Customer credit notes'), 1, '20 min'], [__('Quotes and orders'), 2, '30 min'], [__('The 3 safety reflexes'), 3, '10 min'], [__('Monthly closing'), 1, '1 h']];
    const shown = courses.filter(([, c]) => cat === 0 || c === cat);
    return (
        <section id="espace" className="scroll-mt-20 bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
            <div className={cn(wrap, 'grid grid-cols-1 items-center gap-12 lg:grid-cols-2')}>
                <Reveal className="flex flex-col gap-5">
                    <BracketBadge>{__('Their space')}</BracketBadge>
                    <h2 className={h2}>{__('On a computer or a phone.')} <span className="text-[var(--ds-brand)]">{__('Nothing to install.')}</span></h2>
                    <p className="text-sm leading-7 text-[var(--ds-text-secondary)] sm:text-base">{__('Their courses, the catalogue of the company and their certificates, in the browser.')}</p>
                    <SeeInFilm at={LEARNER_AT.phone} onSeek={onSeek} />
                </Reveal>
                <Reveal delay={150}>
                    <DottedFrameCard padding="md" className="mx-auto w-full max-w-[352px]" innerClassName="flex h-[min(600px,calc(100svh-7rem))] min-h-[440px] w-full max-w-[320px] flex-col gap-3 rounded-[28px] p-4">
                        <span className="mx-auto h-5 w-20 shrink-0 rounded-full bg-[var(--ds-text-primary)]/10" />
                        <div key={tab} className={scrollAreaClass({ className: 'al-pop flex min-h-0 flex-1 flex-col gap-2 pr-1' })}>
                            {tab === 'catalogue' && (<>
                                <div className="flex flex-wrap gap-1">{cats.map((c, i) => <Button key={c} variant={i === cat ? 'secondary' : 'ghost'} size="xs" onClick={() => setCat(i)} className={cn(i === cat && 'text-[var(--ds-brand)]')}>{c}</Button>)}</div>
                                {shown.map(([name, , len]) => (
                                    <div key={name} className="al-pop flex items-center gap-3 rounded-xl bg-[var(--ds-surface-0)]/60 p-2.5">
                                        <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-[var(--ds-text-primary)]/[0.06]"><Play className="size-4 text-[var(--ds-brand)]" aria-hidden /></span>
                                        <span className="min-w-0 flex-1"><span className="block truncate text-sm font-medium">{name}</span><span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{len}</span></span>
                                    </div>
                                ))}
                            </>)}
                            {tab === 'mine' && [[__('Supplier invoices'), 80], [__('The 3 safety reflexes'), 100], [__('Monthly closing'), 15]].map(([name, p]) => (
                                <div key={name} className="flex flex-col gap-1.5 rounded-xl bg-[var(--ds-surface-0)]/60 p-3">
                                    <span className="text-sm font-medium">{name}</span>
                                    <span className="h-1.5 overflow-hidden rounded-full bg-[var(--ds-text-primary)]/10"><span className="block h-full bg-[var(--ds-brand)]" style={{ width: `${p}%` }} /></span>
                                    <span className={cn(mono, p === 100 ? 'text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]')}>{p === 100 ? __('Finished') : `${p} %`}</span>
                                </div>
                            ))}
                            {tab === 'certs' && [[__('The 3 safety reflexes'), '12/11'], [__('Customer credit notes'), '02/12']].map(([name, d]) => (
                                <div key={name} className="flex items-center gap-3 rounded-xl border border-[var(--ds-brand)]/30 bg-[var(--ds-brand)]/[0.05] p-3">
                                    <Award className="size-5 shrink-0 text-[var(--ds-brand)]" aria-hidden />
                                    <span className="min-w-0 flex-1"><span className="block truncate text-sm font-medium">{name}</span><span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{d} · {__('Checkable online')}</span></span>
                                    <FileText className="size-4 text-[var(--ds-text-muted)]" aria-hidden />
                                </div>
                            ))}
                        </div>
                        <div className="grid shrink-0 grid-cols-3 gap-1 border-t border-[var(--ds-border-divider)] pt-2 dark:border-white/[0.08]">
                            {tabs.map(([k, label]) => <Button key={k} variant={tab === k ? 'secondary' : 'ghost'} size="xs" onClick={() => setTab(k)} className={cn('px-1', tab === k && 'text-[var(--ds-brand)]')}>{label}</Button>)}
                        </div>
                    </DottedFrameCard>
                </Reveal>
            </div>
        </section>
    );
}
