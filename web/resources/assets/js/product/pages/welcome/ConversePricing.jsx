import { useState } from 'react';
import { Link } from 'react-router-dom';
import { ArrowUpRight, Check } from 'lucide-react';
import { __ } from '../../../base/translate';
import { money } from '../../lib';
import { NumberInput } from '../../ui/input';
import { BracketBadge } from './ConversePrimitives';

/**
 * FICTITIOUS prices, in F CFA a month (the founder, 01/12/2026: « des prix fictifs pour l'instant »).
 * Replace them with the real prices of the seats before the page goes live.
 */
const PRICES = { creator: 25000, learner: 2500 };

const seats = () => [
    {
        key: 'creator',
        title: __('Creator seat'),
        text: __('For those who make the courses.'),
        includes: [__('The chat with the agent'), __('Filmed tutorials, capsules and live agents'), __('Courses, quizzes, reminders and tracking')],
        max: 50,
    },
    {
        key: 'learner',
        title: __('Learner seat'),
        text: __('For those who learn, at a small price.'),
        includes: [__('The whole catalogue of the company'), __('The assistant that answers their questions'), __('Verifiable certificates')],
        max: 5000,
    },
];

/** Section 9 — Pricing by the seat: choose how many create and how many learn, the month adds itself up. */
export function ConversePricing({ primaryCta }) {
    const [count, setCount] = useState({ creator: 2, learner: 25 });
    const items = seats();
    const number = (key) => Math.max(0, Number(count[key]) || 0);
    const total = items.reduce((sum, { key }) => sum + number(key) * PRICES[key], 0);
    const cta = 'inline-flex h-11 items-center gap-2 rounded-lg bg-[#FA5D19] px-6 font-mono text-xs font-medium uppercase tracking-[0.08em] text-white transition-colors hover:bg-[#E54E0D]';
    const label = <><span>{primaryCta.label}</span><ArrowUpRight className="size-4" aria-hidden /></>;

    return (
        <section className="bg-[#F8F7F4] text-[#111111] dark:bg-[#0A0A0B] dark:text-[#F5F5F4]" id="tarifs" data-testid="landing-pricing">
            <div className="mx-auto max-w-6xl border-x border-[#E5E4DF] px-4 py-16 sm:px-8 sm:py-24 dark:border-white/[0.08]">
                <div className="mb-14 grid gap-8 lg:grid-cols-12 lg:items-end">
                    <div className="flex flex-col gap-5 lg:col-span-7">
                        <BracketBadge>{__('Pricing')}</BracketBadge>
                        <h2 className="text-3xl font-semibold leading-[1.08] tracking-[-0.035em] text-[#111111] sm:text-5xl dark:text-[#F5F5F4]">
                            {__('Pay by the seat,')}{' '}
                            <span className="text-[#FA5D19]">{__('in CFA francs.')}</span>
                        </h2>
                    </div>
                    <div className="lg:col-span-5 lg:text-right">
                        <p className="text-sm leading-7 text-[#66645E] sm:text-base dark:text-[#A1A1AA]">
                            {__('One seat for those who create, one at a small price for those who learn. Change the numbers: the month adds itself up.')}
                        </p>
                    </div>
                </div>

                <div className="grid grid-cols-1 gap-5 lg:grid-cols-3">
                    {items.map(({ key, title, text, includes, max }) => (
                        <article key={key} className="flex min-w-0 flex-col gap-6 rounded-2xl border border-[#E5E4DF] bg-white p-6 sm:p-8 dark:border-white/[0.1] dark:bg-[#121214]">
                            <div className="space-y-2">
                                <h3 className="text-xl font-semibold tracking-tight text-[#111111] dark:text-[#F5F5F4]">{title}</h3>
                                <p className="text-sm leading-6 text-[#66645E] dark:text-[#A1A1AA]">{text}</p>
                            </div>
                            <div className="flex flex-wrap items-baseline gap-x-2 gap-y-1">
                                <span className="text-3xl font-semibold tracking-tight tabular-nums text-[#111111] dark:text-white">{money(PRICES[key])}</span>
                                <span className="font-mono text-[10px] uppercase tracking-[0.08em] text-[#66645E] dark:text-[#A1A1AA]">{__('per seat, per month')}</span>
                            </div>
                            <label className="grid gap-2 border-y border-[#E5E4DF] py-5 dark:border-white/[0.08]">
                                <span className="font-mono text-[10px] uppercase tracking-[0.08em] text-[#66645E] dark:text-[#A1A1AA]">{__('Number of seats')}</span>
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
                                    <li key={line} className="grid grid-cols-[18px_minmax(0,1fr)] gap-2.5 text-sm leading-6 text-[#66645E] dark:text-[#A1A1AA]">
                                        <Check className="mt-1 size-4 text-[#FA5D19]" aria-hidden />
                                        <span>{line}</span>
                                    </li>
                                ))}
                            </ul>
                        </article>
                    ))}

                    <article className="flex min-w-0 flex-col justify-between gap-8 rounded-2xl border border-[#111111] bg-[#111111] p-6 text-white sm:p-8 dark:border-white/15 dark:bg-[#161618]">
                        <div className="grid min-w-0 gap-5">
                            <span className="inline-flex items-center gap-1.5 font-mono text-[10px] uppercase tracking-[0.12em] text-[#FA5D19]">
                                <span className="size-1.5 bg-[#FA5D19]" aria-hidden="true" />
                                {__('Your month')}
                            </span>
                            <div aria-live="polite">
                                <div className="text-3xl font-semibold tracking-tight tabular-nums xl:text-4xl" data-testid="landing-pricing-total">{money(total)}</div>
                                <div className="mt-2 font-mono text-[10px] uppercase tracking-[0.08em] text-white/60">{__('per month')}</div>
                            </div>
                            <dl className="grid gap-2 border-y border-white/12 py-4 text-sm">
                                {items.map(({ key, title }) => (
                                    <div key={key} className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5">
                                        <dt className="text-white/65">{number(key)} × {title}</dt>
                                        <dd className="font-mono text-[12px] tabular-nums text-white/90">{money(number(key) * PRICES[key])}</dd>
                                    </div>
                                ))}
                            </dl>
                            <p className="text-sm leading-6 text-white/65">{__('Paid with Paystack. You add or remove seats whenever you want.')}</p>
                        </div>
                        <div>
                            {primaryCta.spa
                                ? <Link to={primaryCta.href} className={cta}>{label}</Link>
                                : <a href={primaryCta.href} className={cta}>{label}</a>}
                        </div>
                    </article>
                </div>
            </div>
        </section>
    );
}
