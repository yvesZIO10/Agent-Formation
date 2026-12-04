import { __ } from '../../base/translate';
import { boot } from '../lib';
import { PublicFrame } from '../ui/public-frame';
import { useBasket } from './basket';
import { ConverseHero } from './welcome/ConverseHero';
import { ConverseProductions } from './welcome/ConverseProductions';
import { SoftwareMarquee } from './welcome/SoftwareMarquee';
import { ConverseSteps } from './welcome/ConverseSteps';
import { ConverseUpdate } from './welcome/ConverseUpdate';
import { ConverseSecurity } from './welcome/ConverseSecurity';
import { ConversePricing } from './welcome/ConversePricing';
import { ConversePilot } from './welcome/ConversePilot';
import { ConverseFaq } from './welcome/ConverseFaq';
import { LandingFooter } from './welcome/LandingFooter';
import { ConverseComparison } from './welcome/ConverseComparison';
import { BracketBadge, CtaButton, HatchDivider } from './welcome/ConversePrimitives';

/**
 * The visitor's next step, the same on every button of the page: a company prospect goes to the live demo room
 * (a public live-demo webinar, set in the administration as site.landing_demo_url), or registers the company
 * when there is none; a signed-in visitor opens their space.
 */
export function landingCta() {
    if (boot.signed_in) {
        return boot.buyer_only
            ? { label: __('My purchases'), href: '/formations/mes-achats', spa: true }
            : { label: __('Open my studio'), href: '/app/chat', spa: true };
    }
    if (boot.demo_url) return { label: __('See the live demo'), href: boot.demo_url, spa: false };
    return boot.signup
        ? { label: __('Register your company'), href: '/signup', spa: false }
        : { label: __('Sign in'), href: '/login', spa: false };
}

/**
 * Product Landing Page (`/`), ordered as a sale (problem, mechanism, unique advantage, proof, offer):
 * the hero sells one thing, filmed software tutorials; the other productions come last, as « and also ».
 */
export function Welcome() {
    const basket = useBasket();
    const basketCount = basket?.courses?.length ?? 0;
    const cta = landingCta();

    return (
        <PublicFrame
            fullBleed
            basketCount={basketCount}
            showBasket={basketCount > 0}
            signOutRedirect="/"
            footer={<LandingFooter />}
            announcement={{ text: __('Pilot programme open: limited places.'), action: __('Find out more'), href: '#pilote' }}
            links={[
                { label: __('How it works'), href: '#comment-ca-marche' },
                { label: __('Security'), href: '#securite' },
                { label: __('Pricing'), href: '#tarifs' },
            ]}
            cta={boot.signed_in ? null : cta}
        >
            {/* The promise, then the story told as you scroll (or played as a film) */}
            <ConverseHero cta={cta} />

            <HatchDivider />

            {/* The kinds of software the agent works in */}
            <SoftwareMarquee />

            <HatchDivider />

            {/* The mechanism: five steps */}
            <ConverseSteps />

            <HatchDivider />

            {/* The unique advantage: only what the new version touched is filmed again */}
            <ConverseUpdate />

            <HatchDivider />

            {/* What people do today, and what it costs */}
            <ConverseComparison />

            <HatchDivider />

            {/* No customers yet: an honest pilot programme is the proof and the offer */}
            <ConversePilot cta={cta} />

            <HatchDivider />

            {/* Security: four guarantees */}
            <ConverseSecurity />

            <HatchDivider />

            {/* Pricing by the seat */}
            <ConversePricing primaryCta={cta} />

            <HatchDivider />

            {/* And also, from the same chat: capsule, live webinar, full course */}
            <ConverseProductions />

            <HatchDivider />

            {/* The questions people ask before they start */}
            <ConverseFaq />

            <HatchDivider />

            {/* One last call, the same button */}
            <section className="bg-surface-2/45 text-label-1">
                <div className="mx-auto max-w-6xl px-4 py-16 sm:px-8 sm:py-24">
                    <div className="flex flex-col gap-8 rounded-2xl border border-hairline bg-surface p-8 shadow-[0_4px_20px_-10px_rgba(17,17,19,0.08)] sm:flex-row sm:items-center sm:justify-between sm:p-12">
                        <div className="grid max-w-xl gap-3">
                            <BracketBadge>{__('Pilot programme')}</BracketBadge>
                            <h2 className="font-editorial text-3xl font-medium leading-[1.12] tracking-[-0.02em] text-label-1 sm:text-4xl">
                                {__('Your first tutorial, filmed with you.')}
                            </h2>
                            <p className="text-sm leading-6 text-label-2 sm:text-base">
                                {__('See the agent at work in a live demo, then we film your first tutorial together, on your software.')}
                            </p>
                        </div>
                        <div className="flex shrink-0">
                            <CtaButton cta={cta} />
                        </div>
                    </div>
                </div>
            </section>
        </PublicFrame>
    );
}
