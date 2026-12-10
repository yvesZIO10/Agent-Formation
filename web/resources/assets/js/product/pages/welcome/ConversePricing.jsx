import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowUpRight, Check } from 'lucide-react';
import { __ } from '../../../base/translate';
import { boot, cn } from '../../lib';
import { price } from '../../admin/lib';
import { NumberInput } from '../../ui/input';
import { badgeLink } from '../../ui/misc';
import { Switch } from '../../ui/switch';
import { BracketBadge, DottedFrameCard } from './ConversePrimitives';
import { usePricing } from './pricing-data';

const creditsFmt = (n) => new Intl.NumberFormat(boot.locale || 'fr-FR').format(n);

const seats = () => [
    {
        key: 'creator',
        title: __('Creator seat'),
        text: __('For those who make the courses.'),
        includes: [
            __('The chat with the agent, Cloud Capture & unified credits'),
            __('Filmed tutorials, interactive simulations, capsules, live agents & oral roleplays'),
            __('Courses, quizzes, governance, reminders and tracking'),
        ],
        max: 50,
    },
    {
        key: 'learner',
        title: __('Learner seat'),
        text: __('For those who learn, at a small price.'),
        includes: [
            __('The whole catalogue, clickable simulations & oral roleplays'),
            __('The assistant & In-The-Flow Copilot'),
            __('Verifiable certificates'),
        ],
        max: 5000,
    },
];

/**
 * Section 9 — Live pricing connected to the administration plans (`/admin/plans`), plus interactive seat calculator.
 * Any change in `/admin/plans` (prices, credits, features, featured badge, new plan) reflects immediately on `/` and `/tarifs`.
 */
export function ConversePricing({ primaryCta, detailed = false }) {
    const [count, setCount] = useState({ creator: 2, learner: 25 });
    const [yearly, setYearly] = useState(false);
    const [selectedPlanId, setSelectedPlanId] = useState(null);
    const pricing = usePricing();
    const plans = pricing?.plans ?? {};
    const allItems = pricing?.items ?? [];

    const hasMonthly = allItems.some((p) => p.billing_cycle === 'monthly') || Boolean(plans.monthly);
    const hasYearly = allItems.some((p) => p.billing_cycle === 'yearly') || Boolean(plans.yearly);
    const both = Boolean(hasMonthly && hasYearly);
    const activeCycle = yearly && hasYearly ? 'yearly' : (hasMonthly ? 'monthly' : 'yearly');
    const cycleItems = allItems.filter((p) => p.billing_cycle === activeCycle);
    const paidItems = cycleItems.filter((p) => p.creator > 0 || p.learner > 0);

    const defaultCalcPlan = paidItems.find((p) => p.is_featured)
        ?? paidItems[0]
        ?? (plans[activeCycle] ?? plans.monthly ?? plans.yearly ?? null);

    useEffect(() => {
        if (paidItems.length > 0 && !paidItems.some((p) => p.id === selectedPlanId)) {
            setSelectedPlanId((paidItems.find((p) => p.is_featured) ?? paidItems[0]).id);
        }
    }, [activeCycle, allItems.length]);

    const calcPlan = paidItems.find((p) => p.id === selectedPlanId) ?? defaultCalcPlan;
    const isYearly = activeCycle === 'yearly';
    const items = seats();
    const number = (key) => Math.max(0, Number(count[key]) || 0);
    const total = calcPlan ? items.reduce((sum, { key }) => sum + number(key) * (calcPlan[key] || 0), 0) : 0;
    const per = isYearly ? __('per seat, per year') : __('per seat, per month');
    const shortCycle = isYearly ? '/ an' : '/ mois';
    const cta = 'inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl bg-[#FA5D19] px-6 text-sm font-medium text-white transition-colors hover:bg-[#E54E0D]';
    const ctaOutline = 'inline-flex h-11 w-full items-center justify-center gap-2 rounded-xl border border-stroke bg-surface px-6 text-sm font-medium text-label-1 transition-colors hover:bg-surface-2';
    const label = <><span>{primaryCta.label}</span><ArrowUpRight className="size-4" aria-hidden /></>;
    const signupHref = boot.signed_in ? '/app/billing/plans' : (boot.signup ? '/signup' : primaryCta.href);

    return (
        <section className="bg-surface text-label-1" id="tarifs" data-testid="landing-pricing">
            <div className="mx-auto max-w-6xl px-4 py-16 sm:px-8 sm:py-24">
                <div className="mb-12 grid gap-8 lg:grid-cols-12 lg:items-end">
                    <div className="flex flex-col gap-5 lg:col-span-7">
                        <BracketBadge>{detailed ? __('Calculator') : __('Pricing')}</BracketBadge>
                        <h2 className="font-editorial text-3xl font-medium leading-[1.08] tracking-[-0.02em] text-label-1 sm:text-5xl">
                            {detailed ? __('Compose your team,') : __('Pay by the seat,')}{' '}
                            <span className="text-primary">{detailed ? __('see your total.') : __('in CFA francs.')}</span>
                        </h2>
                    </div>
                    <div className="flex flex-col gap-4 lg:col-span-5 lg:items-end lg:text-right">
                        <p className="text-sm leading-7 text-label-2 sm:text-base">
                            {__('One seat for those who create, one at a small price for those who learn. Change the numbers: the total adds itself up.')}
                        </p>
                        <div className="flex flex-wrap items-center gap-3 lg:justify-end">
                            {both && (
                                <label className="inline-flex items-center gap-2.5 whitespace-nowrap text-sm text-label-2">
                                    <Switch checked={yearly} onCheckedChange={setYearly} aria-label={__('Pay by the year')} />
                                    {__('Pay by the year')}
                                </label>
                            )}
                            {!detailed && <a href="/tarifs" className={badgeLink}>{__('All the pricing details')}</a>}
                        </div>
                    </div>
                </div>

                {cycleItems.length > 0 && (
                    <div
                        className={cn(
                            'mb-14 grid grid-cols-1 gap-5',
                            cycleItems.length === 2 ? 'md:grid-cols-2' : cycleItems.length >= 3 ? 'md:grid-cols-2 lg:grid-cols-3' : '',
                        )}
                        data-testid="landing-pricing-plans"
                    >
                        {cycleItems.map((p) => {
                            const isFree = p.creator <= 0 && p.learner <= 0;
                            return (
                                <DottedFrameCard
                                    as="article"
                                    key={p.id}
                                    padding="sm"
                                    className="flex min-w-0"
                                    innerClassName={cn(
                                        'flex min-w-0 flex-1 flex-col gap-5 p-6 sm:p-7',
                                        p.is_featured && 'border-[#FA5D19]/60 ring-1 ring-[#FA5D19]/20',
                                    )}
                                >
                                    <div className="flex items-start justify-between gap-3">
                                        <div className="space-y-1">
                                            <h3 className="text-xl font-semibold tracking-tight text-label-1">{p.title}</h3>
                                            {p.description && <p className="text-sm leading-6 text-label-2">{p.description}</p>}
                                        </div>
                                        {p.is_featured && (
                                            <span className="shrink-0 rounded-full bg-[#FA5D19]/10 px-2.5 py-0.5 text-xs font-medium text-[#FA5D19]">
                                                Populaire
                                            </span>
                                        )}
                                    </div>

                                    <div className="border-y border-hairline py-4">
                                        <p className="flex flex-wrap items-baseline gap-x-1.5">
                                            <span className="font-editorial text-3xl font-medium tracking-tight tabular-nums text-label-1 whitespace-nowrap">
                                                {isFree ? 'Gratuit' : price(p.creator)}
                                            </span>
                                            {!isFree && <span className="text-xs text-label-3 whitespace-nowrap">/ créateur {shortCycle}</span>}
                                        </p>
                                        <p className="mt-1 text-xs text-label-2">
                                            {isFree
                                                ? 'Sans carte bancaire — idéal pour découvrir'
                                                : `${price(p.learner)} / apprenant ${shortCycle}`}
                                        </p>
                                    </div>

                                    <ul className="grid flex-1 content-start gap-2.5 text-sm text-label-2">
                                        <li className="grid grid-cols-[18px_minmax(0,1fr)] gap-2.5">
                                            <Check className="mt-1 size-4 text-primary" aria-hidden />
                                            <span>{p.member_cap === null ? __('Unlimited seats') : __('Up to :count seats', { count: p.member_cap + 1 })}</span>
                                        </li>
                                        {p.creator_credits > 0 && (
                                            <li className="grid grid-cols-[18px_minmax(0,1fr)] gap-2.5">
                                                <Check className="mt-1 size-4 text-primary" aria-hidden />
                                                <span>{creditsFmt(p.creator_credits)} crédits IA / créateur</span>
                                            </li>
                                        )}
                                        {p.learner_credits > 0 && (
                                            <li className="grid grid-cols-[18px_minmax(0,1fr)] gap-2.5">
                                                <Check className="mt-1 size-4 text-primary" aria-hidden />
                                                <span>{creditsFmt(p.learner_credits)} crédits IA / apprenant</span>
                                            </li>
                                        )}
                                        {p.features.map((line) => (
                                            <li key={line} className="grid grid-cols-[18px_minmax(0,1fr)] gap-2.5">
                                                <Check className="mt-1 size-4 text-primary" aria-hidden />
                                                <span>{line}</span>
                                            </li>
                                        ))}
                                    </ul>

                                    <div className="pt-2">
                                        <a href={signupHref} className={p.is_featured ? cta : ctaOutline}>
                                            <span>{isFree ? 'Commencer gratuitement' : `Choisir ${p.title}`}</span>
                                            <ArrowUpRight className="size-4" aria-hidden />
                                        </a>
                                    </div>
                                </DottedFrameCard>
                            );
                        })}
                    </div>
                )}

                {paidItems.length > 1 && (
                    <div className="mb-5 flex flex-wrap items-center justify-between gap-3">
                        <p className="text-sm font-medium text-label-2">
                            {isYearly ? 'Simuler le coût annuel de votre équipe :' : 'Simuler le coût mensuel de votre équipe :'}
                        </p>
                        <div className="inline-flex rounded-lg border border-hairline bg-surface-2 p-1">
                            {paidItems.map((p) => (
                                <button
                                    key={p.id}
                                    type="button"
                                    onClick={() => setSelectedPlanId(p.id)}
                                    className={cn(
                                        'rounded-md px-3 py-1 text-xs font-medium transition-colors',
                                        calcPlan?.id === p.id ? 'bg-surface text-label-1 shadow-xs' : 'text-label-3 hover:text-label-1',
                                    )}
                                >
                                    {p.title}
                                </button>
                            ))}
                        </div>
                    </div>
                )}

                <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
                    {items.map(({ key, title, text, includes, max }) => (
                        <DottedFrameCard
                            as="article"
                            key={key}
                            padding="sm"
                            className="flex min-w-0"
                            innerClassName="flex min-w-0 flex-1 flex-col gap-6 p-6 sm:p-7"
                        >
                            <div className="space-y-1.5">
                                <h3 className="text-lg font-semibold tracking-tight text-label-1">{title}</h3>
                                <p className="text-sm leading-6 text-label-2">{text}</p>
                            </div>
                            <div className="flex flex-wrap items-baseline gap-x-2 gap-y-1">
                                <span className="text-3xl font-semibold tracking-normal tabular-nums text-label-1">{calcPlan ? price(calcPlan[key]) : pricing ? __('On quote') : '—'}</span>
                                {calcPlan && <span className="text-xs text-label-3">{per}</span>}
                            </div>
                            <label className="grid gap-2 border-y border-hairline py-5">
                                <span className="text-xs font-medium text-label-3">{__('Number of seats')}</span>
                                <NumberInput
                                    value={count[key]}
                                    min={0}
                                    max={max}
                                    onChange={(e) => setCount((c) => ({ ...c, [key]: e.target.value === '' ? '' : String(Math.min(max, Number(e.target.value))) }))}
                                    aria-label={`${title} : ${__('Number of seats')}`}
                                    className="max-w-[160px]"
                                />
                            </label>
                            <ul className="grid gap-2.5">
                                {includes.map((line) => (
                                    <li key={line} className="grid grid-cols-[18px_minmax(0,1fr)] gap-2.5 text-sm leading-6 text-label-2">
                                        <Check className="mt-1 size-4 text-primary" aria-hidden />
                                        <span>{line}</span>
                                    </li>
                                ))}
                            </ul>
                        </DottedFrameCard>
                    ))}

                    <DottedFrameCard
                        as="article"
                        padding="sm"
                        className="flex min-w-0"
                        innerClassName="flex min-w-0 flex-1 flex-col justify-between gap-8 border-stroke bg-surface p-6 sm:p-7"
                    >
                        <div className="grid min-w-0 gap-5">
                            <span className="inline-flex w-fit items-center gap-1.5 rounded-full bg-primary/10 px-2.5 py-0.5 text-xs font-medium text-primary">
                                <span className="size-1.5 rounded-full bg-primary" aria-hidden="true" />
                                {calcPlan?.title ? `${calcPlan.title} · ` : ''}{isYearly ? __('Your year') : __('Your month')}
                            </span>
                            <div aria-live="polite">
                                <div className="text-3xl font-semibold tracking-normal tabular-nums text-label-1 xl:text-4xl" data-testid="landing-pricing-total">{calcPlan ? price(total) : pricing ? __('On quote') : '—'}</div>
                                {calcPlan && <div className="mt-1 text-xs text-label-3">{isYearly ? __('per year') : __('per month')}</div>}
                            </div>
                            <dl className="grid gap-2.5 border-y border-hairline py-4 text-sm">
                                {items.map(({ key, title }) => (
                                    <div key={key} className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5">
                                        <dt className="text-label-2">{number(key)} × {title}</dt>
                                        <dd className="font-medium tabular-nums text-label-1">{calcPlan ? price(number(key) * calcPlan[key]) : '—'}</dd>
                                    </div>
                                ))}
                            </dl>
                            <p className="text-sm leading-6 text-label-2">{__('Paid with Paystack. You add or remove seats whenever you want.')}</p>
                            {!boot.signed_in && (
                                <p className="text-sm leading-6 text-label-2">{__('Next: you see the agent live, you register your company, and we film your first tutorial together.')}</p>
                            )}
                        </div>
                        <div>
                            {primaryCta.spa
                                ? <Link to={primaryCta.href} className={cta}>{label}</Link>
                                : <a href={primaryCta.href} className={cta}>{label}</a>}
                            {/* the live demo leads; registering stays one quiet click away */}
                            {!boot.signed_in && boot.demo_url && boot.signup && (
                                <a href="/signup" className="mt-3 block text-center text-xs font-medium text-label-2 underline-offset-2 hover:text-label-1 hover:underline">{__('Register your company')}</a>
                            )}
                        </div>
                    </DottedFrameCard>
                </div>
            </div>
        </section>
    );
}
