import { useEffect, useRef, useState } from 'react';
import { IconArrowRight as ArrowRight, IconCheck as Check, IconCreditCard as CreditCard, IconFileText as FileText, IconMinus as Minus } from '@tabler/icons-react';
import { __ } from '../../base/translate';
import { price } from '../admin/lib';
import { boot, cn } from '../lib';
import { Button } from '../ui/button';
import { Badge } from '../ui/misc';
import { PublicFrame } from '../ui/public-frame';
import { landingCta, landingFrame } from './welcome';
import { BracketAction, BracketBadge, BracketIcon, CtaButton, DottedFrameCard, HatchDivider } from './welcome/ConversePrimitives';
import { ConverseFaq } from './welcome/ConverseFaq';
import { ConverseFinalCta } from './welcome/ConverseFinalCta';
import { ConversePricing } from './welcome/ConversePricing';
import { LandingFooter } from './welcome/LandingFooter';
import { usePricing } from './welcome/pricing-data';
import { Reveal, card, h2, mono, still, useSeen, wrap } from './modules/FilmPage';

/** What the platform does, said as it does it (Billing: seats, cancellation at the end of the period, receipts). */
const questions = () => [
    {
        q: __('Can we change the number of seats?'),
        a: __('Yes, whenever you want, from the Subscription page of your space: a seat added is paid at the prorata and usable at once; a seat removed goes at the renewal.'),
    },
    {
        q: __('How do we stop?'),
        a: __('From the Subscription page. Nothing is renewed any more, and your space stays open until the end of the period already paid.'),
    },
    {
        q: __('Do we get a receipt?'),
        a: __('Each payment has its receipt, in the Subscription page of your space, ready to print for your accounts.'),
    },
    {
        q: __('Our company pays by purchase order: how do we do?'),
        a: __('Ask for a quote with the number of seats you need: we send it to you, ready for your purchasing department.'),
    },
    {
        q: __('How do unified credits work?'),
        a: __('Each Creator seat feeds the company’s shared monthly credit pool covering AI chat, learner assistant, voice-overs, live voice sessions, capsules and MCP calls. Learner seats grant platform access without separate credits; you can top up anytime or set a default learner cap and per-member 30-day caps.'),
    },
    {
        q: __('In which currency?'),
        a: __('In CFA francs, paid with Paystack.'),
    },
];

/** Exact 3-tier capability matrix aligned with server-side `PlanEntitlements`. */
const tierMatrix = () => [
    { label: __('Cloud Capture (web apps, no install)'), std: __('5 / month'), pro: true, ent: true },
    { label: __('Interactive clickable simulations (Mirror)'), std: true, pro: true, ent: true },
    { label: __('Isolated sandbox environments'), std: false, pro: true, ent: true },
    { label: __('Delta recertification & 1-click audit dossier'), std: false, pro: true, ent: true },
    { label: __('Formal approval workflow & periodic review'), std: false, pro: false, ent: true },
    { label: __('SSO (SAML 2.0 / OIDC)'), std: false, pro: true, ent: true },
    { label: __('Automatic SCIM 2.0 provisioning'), std: false, pro: false, ent: true },
    { label: __('Automatic PII blurring on captures'), std: false, pro: false, ent: true },
    { label: __('MCP Server (OAuth 2.1 + PKCE)'), std: false, pro: __('Read-only'), ent: __('Read & drafts') },
    { label: __('In-The-Flow Copilot (Chrome / Edge extension)'), std: false, pro: true, ent: true },
    { label: __('Desktop Copilot (Windows Alt+Space)'), std: false, pro: false, ent: true },
    { label: __('AI Oral Roleplay with weighted rubric'), std: false, pro: true, ent: __('+ Compliance') },
];

/** The two ways to pay, each told in three steps that the platform really takes. */
const ways = () => [
    {
        icon: CreditCard,
        title: __('Online, with Paystack'),
        text: __('You choose your seats in your space and you pay online. The subscription renews itself, and you change it whenever you want.'),
        steps: [__('Your seats'), __('Online payment'), __('Your receipt')],
        action: !boot.signed_in && boot.signup ? { label: __('Register your company'), href: '/signup' } : null,
    },
    {
        icon: FileText,
        title: __('With a quote'),
        text: __('Your company goes through a purchase order? Tell us how many seats: we send you a quote for your purchasing department.'),
        steps: [__('Your seats'), __('Our quote'), __('Your purchase order')],
        action: { label: __('Ask for a quote'), href: '/contact?sujet=devis' },
    },
];

/** A number that climbs to its value the first time it is seen (at once when motion is reduced). */
function useCount(target, on) {
    const [value, setValue] = useState(0);
    useEffect(() => {
        if (!on) return undefined;
        if (still()) { setValue(target); return undefined; }
        let frame;
        const start = performance.now();
        const tick = (now) => {
            const t = Math.min(1, (now - start) / 1100);
            setValue(Math.round(target * (1 - (1 - t) ** 3)));
            if (t < 1) frame = requestAnimationFrame(tick);
        };
        frame = requestAnimationFrame(tick);
        return () => cancelAnimationFrame(frame);
    }, [target, on]);
    return value;
}

/** An example month, drawn as a receipt with the real prices of the administration: 2 who create, 25 who learn. */
function Ticket() {
    const ref = useRef(null);
    const seen = useSeen(ref);
    const pricing = usePricing();
    const plan = pricing?.plans?.monthly ?? pricing?.plans?.yearly ?? null;
    const yearly = plan !== null && plan === pricing?.plans?.yearly && !pricing?.plans?.monthly;
    const lines = plan ? [
        { n: 2, label: __('Creator seat'), amount: 2 * plan.creator },
        { n: 25, label: __('Learner seat'), amount: 25 * plan.learner },
    ] : [];
    const total = lines.reduce((s, l) => s + l.amount, 0);
    const shown = useCount(total, seen && plan !== null);

    return (
        <div ref={ref} className="relative mx-auto w-full max-w-md">
            <DottedFrameCard
                padding="md"
                className={cn('transition-all duration-700', seen ? 'translate-y-0 opacity-100' : 'translate-y-4 opacity-0')}
                innerClassName="overflow-hidden"
            >
                <div className="flex items-center justify-between border-b border-dashed border-[var(--ds-border-divider)] px-6 py-4 dark:border-white/[0.12]">
                    <span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{__('Example')} · {yearly ? __('Your year') : __('Your month')}</span>
                    <span className={cn(mono, 'text-[var(--ds-brand)]')}>{boot.site_name}</span>
                </div>
                <div className="grid gap-3 px-6 py-5">
                    {plan ? lines.map((l, i) => (
                        <div
                            key={l.label}
                            className="flex items-baseline justify-between gap-3 text-sm transition-all duration-500"
                            style={{ opacity: seen ? 1 : 0, transform: seen ? 'none' : 'translateX(-8px)', transitionDelay: `${200 + i * 180}ms` }}
                        >
                            <span className="text-[var(--ds-text-secondary)]"><span className="font-mono text-[var(--ds-text-primary)]">{l.n} ×</span> {l.label}</span>
                            <span className="font-medium tabular-nums text-[var(--ds-text-primary)]">{price(l.amount)}</span>
                        </div>
                    )) : (
                        <p className="text-sm text-[var(--ds-text-secondary)]">{pricing ? __('On quote') : '—'}</p>
                    )}
                </div>
                <div className="flex items-end justify-between gap-4 border-t border-dashed border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]/50 px-6 py-5 dark:border-white/[0.12]">
                    <span className="whitespace-nowrap text-sm text-[var(--ds-text-secondary)]">{yearly ? __('per year') : __('per month')}</span>
                    <span className="font-editorial text-3xl tabular-nums tracking-[-0.02em] text-[var(--ds-text-primary)] sm:text-4xl" aria-live="polite">{plan ? price(shown) : '—'}</span>
                </div>
                <p className="px-6 pb-5 pt-3 text-xs text-[var(--ds-text-muted)]">
                    {__('Shared company credit pool included with each Creator seat, rechargeable on demand.')}
                </p>
            </DottedFrameCard>
        </div>
    );
}

function TierCell({ value }) {
    if (value === true) {
        return <Check className="mx-auto size-4 text-[var(--ds-brand)]" aria-label={__('Included')} />;
    }
    if (value === false) {
        return <Minus className="mx-auto size-4 text-[var(--ds-text-muted)]/72" aria-label={__('Not included')} />;
    }
    return <span className="inline-block text-xs font-medium text-[var(--ds-text-primary)]">{value}</span>;
}

function TiersComparison() {
    const rows = tierMatrix();
    const [mobileTier, setMobileTier] = useState('pro');
    const tiers = [
        { key: 'std', label: 'Standard' },
        { key: 'pro', label: 'Pro' },
        { key: 'ent', label: __('Enterprise') },
    ];
    return (
        <section className="bg-[var(--ds-surface-2)]/40 text-[var(--ds-text-primary)]" data-testid="tarifs-tiers-matrix">
            <div className={cn(wrap, 'flex flex-col gap-10')}>
                <Reveal className="flex max-w-2xl flex-col gap-5">
                    <BracketBadge>{__('Tiers')}</BracketBadge>
                    <h2 className={h2}>
                        {__('Standard, Pro or Enterprise:')}{' '}
                        <span className="text-[var(--ds-brand)]">{__('grow at your pace.')}</span>
                    </h2>
                    <p className="text-sm leading-7 text-[var(--ds-text-secondary)] sm:text-base">
                        {__('Every plan includes filmed tutorials, courses, verifiable certificates and unified credits. Pro and Enterprise unlock advanced governance, Copilot, MCP and AI Oral Roleplay.')}
                    </p>
                </Reveal>

                {/* Mobile (< md): clean tier switcher + full capability list without horizontal clipping */}
                <div className="grid gap-4 md:hidden" data-testid="tarifs-tiers-mobile">
                    <div className="grid grid-cols-3 gap-2">
                        {tiers.map((t) => (
                            <Button
                                key={t.key}
                                type="button"
                                size="sm"
                                variant={mobileTier === t.key ? 'default' : 'outline'}
                                onClick={() => setMobileTier(t.key)}
                            >
                                {t.label}
                            </Button>
                        ))}
                    </div>
                    <ul className={cn(card, 'divide-y divide-[var(--ds-border-divider)] dark:divide-white/[0.08]')}>
                        {rows.map((row) => {
                            const val = row[mobileTier];
                            return (
                                <li key={row.label} className="flex items-center justify-between gap-3 px-4 py-3 text-sm">
                                    <span className="min-w-0 flex-1 text-[var(--ds-text-primary)]">{row.label}</span>
                                    <span className="shrink-0">
                                        {val === true ? (
                                            <Badge variant="success">{__('Included')}</Badge>
                                        ) : val === false ? (
                                            <Minus className="size-4 text-[var(--ds-text-muted)]/72" aria-label={__('Not included')} />
                                        ) : (
                                            <Badge variant="outline">{val}</Badge>
                                        )}
                                    </span>
                                </li>
                            );
                        })}
                    </ul>
                </div>

                {/* Desktop (>= md): full 4-column comparison matrix */}
                <div className={cn(card, 'hidden overflow-hidden md:block')}>
                    <table className="w-full border-collapse text-left">
                        <thead>
                            <tr className="border-b border-[var(--ds-border-divider)] dark:border-white/[0.08]">
                                <th className="w-[46%] px-5 py-4 text-xs font-semibold uppercase tracking-wide text-[var(--ds-text-muted)]">{__('Capabilities')}</th>
                                <th className="w-[18%] border-l border-[var(--ds-border-divider)] px-4 py-4 text-center text-sm font-semibold text-[var(--ds-text-primary)] dark:border-white/[0.08]">Standard</th>
                                <th className="w-[18%] border-l border-[var(--ds-brand)]/25 bg-[var(--ds-brand)]/[0.05] px-4 py-4 text-center text-sm font-semibold text-[var(--ds-brand)]">Pro</th>
                                <th className="w-[18%] border-l border-[var(--ds-border-divider)] px-4 py-4 text-center text-sm font-semibold text-[var(--ds-text-primary)] dark:border-white/[0.08]">{__('Enterprise')}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row) => (
                                <tr key={row.label} className="border-b border-[var(--ds-border-divider)] last:border-b-0 dark:border-white/[0.08]">
                                    <td className="px-5 py-3.5 text-sm text-[var(--ds-text-primary)]">{row.label}</td>
                                    <td className="border-l border-[var(--ds-border-divider)] px-4 py-3.5 text-center dark:border-white/[0.08]"><TierCell value={row.std} /></td>
                                    <td className="border-l border-[var(--ds-brand)]/20 bg-[var(--ds-brand)]/[0.03] px-4 py-3.5 text-center"><TierCell value={row.pro} /></td>
                                    <td className="border-l border-[var(--ds-border-divider)] px-4 py-3.5 text-center dark:border-white/[0.08]"><TierCell value={row.ent} /></td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </section>
    );
}

/** « Pricing »: an example month, the calculator with the real prices of the plans, how to pay, the billing questions. */
export function TarifsPage() {
    const cta = landingCta();
    return (
        <PublicFrame fullBleed showBasket={false} signOutRedirect="/" footer={<LandingFooter />} {...landingFrame(cta)}>
            <section className="overflow-clip bg-[var(--ds-surface-0)] text-[var(--ds-text-primary)]">
                <div className="mx-auto grid max-w-6xl items-center gap-12 px-4 py-14 sm:px-8 sm:py-20 lg:grid-cols-12">
                    <Reveal className="flex flex-col gap-6 lg:col-span-6">
                        <BracketBadge>{__('Pricing')}</BracketBadge>
                        <h1 className="font-editorial text-4xl font-normal leading-[1.06] tracking-[-0.015em] sm:text-5xl lg:text-[56px]">
                            {__('A clear price,')}{' '}
                            <span className="italic text-[var(--ds-brand)]">{__('by the seat.')}</span>
                        </h1>
                        <p className="text-base leading-7 text-[var(--ds-text-secondary)]">
                            {__('You pay for those who create the courses and, at a small price, for those who follow them. Nothing else to buy, nothing to install for your learners.')}
                        </p>
                        <div className="flex flex-wrap items-center gap-3">
                            <CtaButton cta={cta} />
                            <BracketAction href="/contact?sujet=devis">{__('Ask for a quote')}</BracketAction>
                        </div>
                    </Reveal>
                    <div className="lg:col-span-6">
                        <Ticket />
                    </div>
                </div>
            </section>

            <HatchDivider />
            <ConversePricing primaryCta={cta} detailed />

            <HatchDivider />
            <TiersComparison />

            <HatchDivider />
            <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
                <div className={cn(wrap, 'flex flex-col gap-10')}>
                    <Reveal className="flex max-w-2xl flex-col gap-5">
                        <BracketBadge>{__('Paying')}</BracketBadge>
                        <h2 className={h2}>
                            {__('Pay the way')}{' '}
                            <span className="text-[var(--ds-brand)]">{__('your company pays.')}</span>
                        </h2>
                    </Reveal>
                    <div className="grid grid-cols-1 gap-5 md:grid-cols-2">
                        {ways().map((w, i) => (
                            <Reveal key={w.title} delay={i * 120} className={cn(card, 'flex flex-col gap-6 p-6 sm:p-8')}>
                                <BracketIcon><w.icon className="size-5" /></BracketIcon>
                                <div className="grid gap-2">
                                    <h3 className="text-lg font-semibold tracking-tight text-[var(--ds-text-primary)]">{w.title}</h3>
                                    <p className="text-sm leading-6 text-[var(--ds-text-secondary)]">{w.text}</p>
                                </div>
                                {/* the three steps, in order */}
                                <ol className="flex flex-wrap items-center gap-x-2 gap-y-2">
                                    {w.steps.map((s, n) => (
                                        <li key={s} className="flex items-center gap-2">
                                            <Badge variant="outline"><span className="font-mono text-[var(--ds-brand)]">0{n + 1}</span>{s}</Badge>
                                            {n < w.steps.length - 1 && <ArrowRight className="size-3.5 text-[var(--ds-text-muted)]" aria-hidden />}
                                        </li>
                                    ))}
                                </ol>
                                {w.action && <div className="mt-auto"><BracketAction href={w.action.href}>{w.action.label}</BracketAction></div>}
                            </Reveal>
                        ))}
                    </div>
                </div>
            </section>

            <HatchDivider />
            <ConverseFaq items={questions()} />

            <HatchDivider />
            <ConverseFinalCta
                cta={cta}
                title={__('A question about the prices?')}
                text={__('See the agent at work in a live demo, then we film your first tutorial together, on your software.')}
            />
        </PublicFrame>
    );
}
