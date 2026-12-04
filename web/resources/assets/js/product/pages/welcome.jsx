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
import { HatchDivider } from './welcome/ConversePrimitives';
import { ConverseFinalCta } from './welcome/ConverseFinalCta';
import { modulePages, modulePath } from './modules/content';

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
 * The banner, the menu (with « Product »: the modules first, then the pages that gather features) and the call to
 * action shared by the landing page and the product pages (pages/modules): they lead to the sale, not to the catalogue.
 */
export function landingFrame(cta) {
    const pages = modulePages();
    return {
        announcement: { text: __('Pilot programme open: limited places.'), action: __('Find out more'), href: '/#pilote' },
        menu: {
            label: __('Product'),
            items: [...pages.filter((p) => p.kind === 'module'), ...pages.filter((p) => p.kind !== 'module')]
                .map((p) => ({ label: p.name, text: p.menu, href: modulePath(p.slug) })),
        },
        links: [
            { label: __('How it works'), href: '/#comment-ca-marche' },
            { label: __('Pricing'), href: '/#tarifs' },
        ],
        cta: boot.signed_in ? null : cta,
    };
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
            {...landingFrame(cta)}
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
            <ConverseFinalCta cta={cta} />
        </PublicFrame>
    );
}
