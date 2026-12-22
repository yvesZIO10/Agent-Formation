import { useRef, useState } from 'react';
import { IconArrowUpRight as ArrowUpRight, IconCalendarTime as CalendarClock, IconCheck as Check, IconFileText as FileText, IconMail as Mail, IconMessageCircle as MessageCircle, IconRadio as Radio, IconSend as Send, IconSparkles as Sparkles } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { Field } from '../common';
import { api, boot, cn, useSubmit } from '../lib';
import { Button } from '../ui/button';
import { Label, Textarea } from '../ui/input';
import { Alert } from '../ui/misc';
import { PublicFrame } from '../ui/public-frame';
import { landingCta, landingFrame } from './welcome';
import { BracketBadge, BracketIcon, DottedFrameCard, HatchDivider } from './welcome/ConversePrimitives';
import { ConverseFaq } from './welcome/ConverseFaq';
import { LandingFooter } from './welcome/LandingFooter';
import { Orb, Reveal, card, h2, mono, useSeen, wrap } from './modules/FilmPage';

/** ?sujet=… of the links that lead here (the pilot, the quote of the pricing page) chooses the topic. */
const TOPIC_OF = { demo: 'demo', devis: 'quote', pilote: 'pilot' };

const topics = () => [
    { value: 'demo', label: __('A demo'), icon: Radio },
    { value: 'quote', label: __('A quote'), icon: FileText },
    { value: 'pilot', label: __('The pilot programme'), icon: Sparkles },
    { value: 'other', label: __('Something else'), icon: MessageCircle },
];

const teams = () => [
    { value: '1-10', label: __('1 to 10 people') },
    { value: '11-50', label: __('11 to 50 people') },
    { value: '51-200', label: __('51 to 200 people') },
    { value: '200+', label: __('More than 200 people') },
];

/** What happens once the visitor has written: the same promise as the final call of the landing, nothing more. */
const nextSteps = () => [
    { title: __('You write to us'), text: __('Your software, your teams, by when: a few lines are enough.') },
    { title: __('We answer you by e-mail'), text: __('At the address you gave, with a demo, a quote or a place in the pilot programme.') },
    { title: __('We film your first tutorial together'), text: __('See the agent at work in a live demo, then we film your first tutorial together, on your software.') },
];

/** The ways to reach the team, each shown only once set in Settings › General. */
function ways() {
    const demo = landingCta();
    const whatsapp = boot.contact?.whatsapp?.replace(/[^\d]/g, '');
    return [
        demo.demo && { icon: Radio, title: __('The live demo'), text: __('Our agent presents DemoBox to you, by voice, right now.'), action: __('Open the demo'), href: demo.href, demo: demo.demo, live: true },
        whatsapp && { icon: MessageCircle, title: 'WhatsApp', text: boot.contact.whatsapp, action: __('Write on WhatsApp'), href: `https://wa.me/${whatsapp}`, external: true },
        boot.contact?.booking && { icon: CalendarClock, title: __('An appointment'), text: __('With the founder, at the time you choose.'), action: __('Choose a time'), href: boot.contact.booking, external: true },
        boot.contact?.email && { icon: Mail, title: __('E-mail'), text: boot.contact.email, action: __('Write an e-mail'), href: `mailto:${boot.contact.email}` },
    ].filter(Boolean);
}

/** A choice among a few, one click and no list to open: the product's Button, outline until chosen. */
function Pills({ label, options, value, onChange }) {
    return (
        <div className="grid gap-2.5">
            <p className="text-sm font-medium text-[var(--ds-text-primary)]">{label}</p>
            <div role="radiogroup" aria-label={label} className="flex flex-wrap gap-2">
                {options.map((o) => (
                    <Button
                        key={o.value}
                        type="button"
                        size="sm"
                        variant={o.value === value ? 'secondary' : 'outline'}
                        role="radio"
                        aria-checked={o.value === value}
                        onClick={() => onChange(o.value)}
                    >
                        {o.icon && <o.icon aria-hidden />}
                        {o.label}
                        {o.value === value && <Check aria-hidden />}
                    </Button>
                ))}
            </div>
        </div>
    );
}

/** The form, drawn as a message window: what is asked first, then who is writing, then the message. */
function ContactForm() {
    const [topic, setTopic] = useState(() => TOPIC_OF[new URLSearchParams(window.location.search).get('sujet')] ?? 'demo');
    const [team, setTeam] = useState('');
    const [sent, setSent] = useState(false);
    const submission = useSubmit(async (values) => {
        await api('POST', '/api/contact', { ...values, topic, team });
        setSent(true);
    });

    return (
        <DottedFrameCard padding="md" innerClassName="overflow-hidden">
            <div className="flex items-center gap-3 border-b border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]/60 px-5 py-3 dark:border-white/[0.08]">
                <span className="flex gap-1.5" aria-hidden>
                    <span className="size-2.5 rounded-full bg-[var(--ds-text-muted)]/30" />
                    <span className="size-2.5 rounded-full bg-[var(--ds-text-muted)]/30" />
                    <span className="size-2.5 rounded-full bg-[var(--ds-brand)]/70" />
                </span>
                <span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{__('New message')} · {boot.site_name}</span>
            </div>

            {sent ? (
                <div className="grid justify-items-center gap-5 px-6 py-16 text-center sm:px-10" role="status">
                    <div className="relative">
                        <Orb size={72} speaking={false} />
                        <span className="absolute -bottom-1 -right-1 flex size-7 items-center justify-center rounded-full bg-[var(--ds-brand)] text-white shadow-[var(--ds-shadow-popover)]">
                            <Check className="size-4" aria-hidden />
                        </span>
                    </div>
                    <h2 className="font-editorial text-3xl font-medium tracking-[-0.02em] text-[var(--ds-text-primary)]">{__('Message received.')}</h2>
                    <p className="max-w-sm text-sm leading-6 text-[var(--ds-text-secondary)]">{__('We answer you by e-mail, at the address you gave.')}</p>
                </div>
            ) : (
                <form onSubmit={submission.submit} className="relative grid gap-6 p-6 sm:p-8">
                    <Pills label={__('You would like')} options={topics()} value={topic} onChange={setTopic} />
                    <div className="grid grid-cols-1 gap-5 sm:grid-cols-2">
                        <Field label={__('Your name')} name="name" required maxLength={120} autoComplete="name" />
                        <Field label={__('Company')} name="company" maxLength={160} autoComplete="organization" />
                        <Field label={__('Work e-mail')} name="email" type="email" required maxLength={190} autoComplete="email" />
                        <Field label={__('Phone')} name="phone" type="tel" maxLength={40} autoComplete="tel" />
                    </div>
                    <Pills label={__('Size of the team to train')} options={teams()} value={team} onChange={setTeam} />
                    <Field label={__('Software to train on')} name="software" maxLength={160} placeholder={__('Sage, Odoo, an ERP of your own…')} />
                    <div className="grid gap-2">
                        <Label htmlFor="message">{__('Your message')}</Label>
                        <Textarea id="message" name="message" rows={4} maxLength={3000} placeholder={__('What your teams need to learn, and by when.')} />
                    </div>
                    {/* left empty by people, filled by robots: the server drops those messages */}
                    <input type="text" name="website" tabIndex={-1} autoComplete="off" aria-hidden="true" className="absolute -left-[9999px] size-px opacity-0" />
                    {submission.message && <Alert variant="destructive">{submission.message}</Alert>}
                    <div className="flex flex-wrap items-center justify-between gap-3 border-t border-[var(--ds-border-divider)] pt-5 dark:border-white/[0.08]">
                        <p className="text-xs text-[var(--ds-text-muted)]">{__('Used only to answer you.')}</p>
                        <Button type="submit" variant="brand" busy={submission.busy}><Send aria-hidden />{__('Send')}</Button>
                    </div>
                </form>
            )}
        </DottedFrameCard>
    );
}

/** The three steps after the message, lit one after the other as they come into view. */
function NextSteps() {
    const ref = useRef(null);
    const seen = useSeen(ref);
    const steps = nextSteps();
    return (
        <div ref={ref} className="grid gap-4">
            <p className={cn(mono, 'text-[var(--ds-text-muted)]')}>{__('What happens next')}</p>
            <ol className="relative grid gap-5">
                {/* the line that fills as the steps light up */}
                <span className="absolute bottom-4 left-[15px] top-4 w-px bg-[var(--ds-border-divider)] dark:bg-white/[0.1]" aria-hidden />
                <span
                    className="absolute left-[15px] top-4 w-px origin-top bg-[var(--ds-brand)] transition-transform duration-[1400ms] ease-out"
                    style={{ bottom: '1rem', transform: `scaleY(${seen ? 1 : 0})` }}
                    aria-hidden
                />
                {steps.map((s, i) => (
                    <li
                        key={s.title}
                        className="relative flex gap-4 transition-all duration-500"
                        style={{ opacity: seen ? 1 : 0.35, transitionDelay: `${seen ? i * 450 : 0}ms` }}
                    >
                        <span className={cn(
                            'relative z-[1] flex size-8 shrink-0 items-center justify-center rounded-full border font-mono text-xs transition-colors duration-500',
                            seen ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)] text-white' : 'border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] text-[var(--ds-text-muted)]',
                        )} style={{ transitionDelay: `${seen ? i * 450 : 0}ms` }}>
                            0{i + 1}
                        </span>
                        <div className="grid gap-0.5 pt-1">
                            <p className="text-sm font-semibold tracking-tight text-[var(--ds-text-primary)]">{s.title}</p>
                            <p className="text-sm leading-6 text-[var(--ds-text-secondary)]">{s.text}</p>
                        </div>
                    </li>
                ))}
            </ol>
        </div>
    );
}

/** « Contact »: the form and what follows it, the other ways to reach the team, then the questions people ask. */
export function ContactPage() {
    const cta = landingCta();
    const list = ways();
    return (
        <PublicFrame fullBleed showBasket={false} signOutRedirect="/" footer={<LandingFooter />} {...landingFrame(cta)}>
            <section className="relative overflow-hidden bg-[var(--ds-surface-0)] text-[var(--ds-text-primary)]">
                {/* a soft glow behind the window, as on the product pages */}
                <div className="pointer-events-none absolute -right-40 top-10 size-[520px] rounded-full bg-[var(--ds-brand)]/[0.07] blur-3xl" aria-hidden />
                <div className="relative mx-auto grid max-w-6xl gap-12 px-4 py-14 sm:px-8 sm:py-20 lg:grid-cols-12">
                    <Reveal className="flex flex-col gap-8 lg:col-span-5 lg:pt-4">
                        <div className="flex flex-col gap-6">
                            <BracketBadge>{__('Contact')}</BracketBadge>
                            <h1 className="font-editorial text-4xl font-normal leading-[1.06] tracking-[-0.015em] sm:text-5xl lg:text-[56px]">
                                {__('Let\'s talk about')}{' '}
                                <span className="italic text-[var(--ds-brand)]">{__('your software.')}</span>
                            </h1>
                            <p className="text-base leading-7 text-[var(--ds-text-secondary)]">
                                {__('Tell us which software your teams use and who needs to learn it: we come back to you with a demo, a quote or a place in the pilot programme.')}
                            </p>
                        </div>
                        <NextSteps />
                    </Reveal>
                    <Reveal delay={120} className="lg:col-span-7">
                        <ContactForm />
                    </Reveal>
                </div>
            </section>

            {list.length > 0 && (
                <>
                    <HatchDivider />
                    <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
                        <div className={cn(wrap, 'flex flex-col gap-10')}>
                            <Reveal className="flex max-w-2xl flex-col gap-5">
                                <BracketBadge>{__('Other ways')}</BracketBadge>
                                <h2 className={h2}>{__('Rather talk now?')}</h2>
                            </Reveal>
                            <div className={cn('grid grid-cols-1 gap-4 sm:grid-cols-2', list.length > 2 && 'lg:grid-cols-4')}>
                                {list.map((w, i) => (
                                    <Reveal key={w.title} delay={i * 80}>
                                        <DottedFrameCard
                                            as="a"
                                            href={w.href}
                                            data-demo-trigger={w.demo}
                                            {...(w.external ? { target: '_blank', rel: 'noopener noreferrer' } : {})}
                                            padding="sm"
                                            className="group flex h-full transition-transform duration-200 hover:-translate-y-0.5"
                                            innerClassName="flex flex-1 flex-col gap-4 p-5 transition-colors duration-200 group-hover:border-[var(--ds-brand)]/50"
                                        >
                                            {w.live ? <Orb size={44} /> : <BracketIcon><w.icon className="size-5" /></BracketIcon>}
                                            <div className="grid min-w-0 gap-1">
                                                <p className="text-base font-semibold tracking-tight text-[var(--ds-text-primary)]">{w.title}</p>
                                                <p className="break-words text-sm leading-6 text-[var(--ds-text-secondary)]">{w.text}</p>
                                            </div>
                                            <span className="mt-auto inline-flex items-center gap-1.5 text-sm font-medium text-[var(--ds-brand)]">
                                                {w.action}<ArrowUpRight className="size-4 transition-transform group-hover:-translate-y-0.5 group-hover:translate-x-0.5" aria-hidden />
                                            </span>
                                        </DottedFrameCard>
                                    </Reveal>
                                ))}
                            </div>
                        </div>
                    </section>
                </>
            )}

            <HatchDivider />
            <ConverseFaq />
        </PublicFrame>
    );
}
