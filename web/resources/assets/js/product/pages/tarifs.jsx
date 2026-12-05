import { CreditCard, FileText } from 'lucide-react';
import { __ } from '../../base/translate';
import { boot } from '../lib';
import { PublicFrame } from '../ui/public-frame';
import { landingCta, landingFrame } from './welcome';
import { BracketAction, BracketBadge, BracketIcon, CtaButton } from './welcome/ConversePrimitives';
import { ConverseFaq } from './welcome/ConverseFaq';
import { ConversePricing } from './welcome/ConversePricing';
import { LandingFooter } from './welcome/LandingFooter';
import { Reveal, card, h2, wrap } from './modules/FilmPage';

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
        q: __('In which currency?'),
        a: __('In CFA francs, paid with Paystack.'),
    },
];

/** « Pricing »: the calculator of the landing with the real prices of the plans, how to pay, and the billing questions. */
export function TarifsPage() {
    const cta = landingCta();
    return (
        <PublicFrame fullBleed showBasket={false} signOutRedirect="/" footer={<LandingFooter />} {...landingFrame(cta)}>
            <section className={`${wrap} pb-0 sm:pb-0`}>
                <Reveal className="flex max-w-3xl flex-col gap-6">
                    <BracketBadge>{__('Pricing')}</BracketBadge>
                    <h1 className="text-balance font-editorial text-4xl font-medium leading-[1.05] tracking-[-0.02em] text-label-1 sm:text-6xl">
                        {__('A clear price,')}{' '}
                        <span className="italic text-[#FA5D19]">{__('by the seat.')}</span>
                    </h1>
                    <p className="max-w-xl text-base leading-7 text-label-2">
                        {__('You pay for those who create the courses and, at a small price, for those who follow them. Nothing else to buy, nothing to install for your learners.')}
                    </p>
                </Reveal>
            </section>

            <ConversePricing primaryCta={cta} detailed />

            <section className={wrap}>
                <Reveal className="mb-10 flex flex-col gap-5">
                    <BracketBadge>{__('Paying')}</BracketBadge>
                    <h2 className={h2}>
                        {__('Pay the way')}{' '}
                        <span className="text-[#FA5D19]">{__('your company pays.')}</span>
                    </h2>
                </Reveal>
                <div className="grid grid-cols-1 gap-5 md:grid-cols-2">
                    <Reveal className={`${card} flex flex-col gap-5 p-6 sm:p-8`}>
                        <BracketIcon><CreditCard className="size-5" /></BracketIcon>
                        <div className="grid gap-2">
                            <h3 className="text-lg font-semibold tracking-tight text-label-1">{__('Online, with Paystack')}</h3>
                            <p className="text-sm leading-6 text-label-2">{__('You choose your seats in your space and you pay online. The subscription renews itself, and you change it whenever you want.')}</p>
                        </div>
                        {!boot.signed_in && boot.signup && <BracketAction href="/signup">{__('Register your company')}</BracketAction>}
                    </Reveal>
                    <Reveal delay={120} className={`${card} flex flex-col gap-5 p-6 sm:p-8`}>
                        <BracketIcon><FileText className="size-5" /></BracketIcon>
                        <div className="grid gap-2">
                            <h3 className="text-lg font-semibold tracking-tight text-label-1">{__('With a quote')}</h3>
                            <p className="text-sm leading-6 text-label-2">{__('Your company goes through a purchase order? Tell us how many seats: we send you a quote for your purchasing department.')}</p>
                        </div>
                        <BracketAction href="/contact?sujet=devis">{__('Ask for a quote')}</BracketAction>
                    </Reveal>
                </div>
            </section>

            <ConverseFaq items={questions()} />

            <section className={`${wrap} pt-0 sm:pt-0`}>
                <Reveal className={`${card} flex flex-col items-start gap-6 p-8 sm:flex-row sm:items-center sm:justify-between sm:p-10`}>
                    <h2 className="text-balance font-editorial text-2xl font-medium leading-tight text-label-1 sm:text-3xl">
                        {__('A question about the prices?')}{' '}
                        <span className="text-[#FA5D19]">{__('We answer you.')}</span>
                    </h2>
                    <div className="flex flex-wrap items-center gap-3">
                        <BracketAction href="/contact?sujet=devis">{__('Ask for a quote')}</BracketAction>
                        <CtaButton cta={cta} />
                    </div>
                </Reveal>
            </section>
        </PublicFrame>
    );
}
