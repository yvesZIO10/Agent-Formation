import { __ } from '../../base/translate';
import { boot } from '../lib';
import { PublicFrame } from '../ui/public-frame';
import { useBasket } from './basket-state';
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
import { IconAward as Award, IconBook as BookOpen, IconFileText as FileText, IconMovie as Film, IconSchool as GraduationCap, IconLifebuoy as LifeBuoy, IconRadio as Radio, IconRefresh as RefreshCw, IconDeviceMobile as Smartphone, IconSparkles as Sparkles, IconUsers as Users, IconRoute as Waypoints } from '@tabler/icons-react';
import { modulePages, modulePath } from './modules/content';
import { solutionPages, solutionPath } from './solutions/content';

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
    // a demo of the platform itself (/w/<slug>) opens over the page, by /embed/demo.js (ui/public-frame.jsx)
    if (boot.demo_url) return { label: __('See the live demo'), href: boot.demo_url, spa: false, demo: boot.demo_url.match(/^\/w\/([^/?#]+)/)?.[1] };
    return boot.signup
        ? { label: __('Register your company'), href: '/signup', spa: false }
        : { label: __('Sign in'), href: '/login', spa: false };
}

/**
 * The three wide menus of the landing and the product pages (ui/mega-menu.jsx): Product (the three modules and the
 * courses), Solutions (the needs of a company, pages/solutions), Learners (what their teams find) and Resources (pages/resources). Every entry
 * leads to a page or a section that exists.
 */
function landingMenus() {
    const page = Object.fromEntries(modulePages().map((p) => [p.slug, p]));
    const tags = (slug) => [
        { label: __('The film'), href: modulePath(slug) },
        { label: __('How it works'), href: `${modulePath(slug)}#comment-ca-marche` },
    ];
    const learners = modulePath('apprenants');
    return [
        {
            label: __('Product'),
            columns: [
                {
                    title: __('Modules'),
                    items: [
                        { label: page['agents-live'].name, text: page['agents-live'].menu, href: modulePath('agents-live'), icon: Radio, tags: tags('agents-live') },
                        { label: page['sop-studio'].name, text: page['sop-studio'].menu, href: modulePath('sop-studio'), icon: FileText, tags: tags('sop-studio') },
                        { label: page.capsules.name, text: page.capsules.menu, href: modulePath('capsules'), icon: Film, tags: tags('capsules') },
                    ],
                },
                {
                    title: __('To train'),
                    items: [
                        { label: page.formations.name, text: page.formations.menu, href: modulePath('formations'), icon: GraduationCap, tags: tags('formations') },
                        { label: __('Updated by chapter'), text: __('Your software changes: only what changed is filmed again.'), href: `${modulePath('formations')}#mise-a-jour`, icon: RefreshCw },
                        { label: __('Verifiable certificates'), text: __('Each one checked online with its code.'), href: `${modulePath('formations')}#attestation`, icon: Award },
                    ],
                },
            ],
            featuredTitle: __('In the spotlight'),
            featured: [
                { accent: true, badge: __('Limited places'), title: __('Pilot programme: your first tutorial filmed with us'), text: __('Price locked for 12 months, a direct line to the founder.'), href: '/#pilote' },
                { badge: __('At the heart of DemoBox'), title: __('Software tutorials filmed by an AI'), href: '/#comment-ca-marche' },
            ],
        },
        {
            label: __('Solutions'),
            columns: [
                {
                    title: __('By need'),
                    items: solutionPages().map((s) => ({ label: s.name, text: s.menu, href: solutionPath(s.slug), icon: s.icon })),
                },
            ],
            featuredTitle: __('In the spotlight'),
            featured: [
                { accent: true, badge: __('Contact'), title: __('Your need is not here? Tell us about it'), text: __('Which software, which teams, by when.'), href: '/contact' },
            ],
        },
        {
            label: page.apprenants.name,
            columns: [
                {
                    title: __('To learn'),
                    items: [
                        { label: __('The assistant'), text: __('It answers from your courses and opens the video at the right moment.'), href: `${learners}#assistant`, icon: Sparkles },
                        { label: __('Their space'), text: __('Their courses, the catalogue and their certificates, on a computer or a phone.'), href: `${learners}#espace`, icon: Smartphone },
                        { label: __('A learner\'s path'), text: __('From the question to the certificate.'), href: `${learners}#comment-ca-marche`, icon: Waypoints },
                    ],
                },
                {
                    title: __('To follow and prove'),
                    items: [
                        { label: __('Team tracking'), text: __('A team leader sees the progress of their team, and only theirs.'), href: `${learners}#fonctionnalites`, icon: Users },
                        { label: __('Verify a certificate'), text: __('Anyone can check one with its code.'), href: '/verifier', icon: Award },
                    ],
                },
            ],
            featuredTitle: __('In the spotlight'),
            featured: [
                { accent: true, badge: __('Try it'), title: __('Ask the assistant a question'), text: __('Three questions, including one it cannot answer.'), href: `${learners}#assistant` },
                { badge: __('The film'), title: __('Learners, told in 33 seconds'), href: learners },
            ],
        },
        {
            label: __('Resources'),
            columns: [
                {
                    title: __('To get started'),
                    items: [
                        { label: __('Help centre'), text: __('From the first workstation to your teams\' certificates.'), href: '/aide', icon: LifeBuoy },
                        { label: __('Guides'), text: __('How companies train their teams on their software.'), href: '/guides', icon: BookOpen },
                        { label: __('What\'s new'), text: __('What has changed in DemoBox, version after version.'), href: '/nouveautes', icon: Sparkles },
                        { label: __('Webinars'), text: __('The next live sessions, hosted by an AI agent.'), href: '/webinaires', icon: Radio },
                    ],
                },
            ],
            featuredTitle: __('In the spotlight'),
            featured: [
                { accent: true, badge: __('Help'), title: __('Film a first tutorial'), text: __('From the request in the chat to the video in the library.'), href: '/aide/filmer-un-premier-tuto' },
            ],
        },
    ];
}

/**
 * The banner, the menu (with « Product »: the modules first, then the pages that gather features) and the call to
 * action shared by the landing page and the product pages (pages/modules): they lead to the sale, not to the catalogue.
 */
export function landingFrame(cta) {
    const pages = modulePages();
    return {
        announcement: { text: __('Pilot programme open: limited places.'), action: __('Find out more'), href: '/#pilote' },
        menus: landingMenus(),
        links: [
            { label: __('How it works'), href: '/#comment-ca-marche', wide: true },
            { label: __('Pricing'), href: '/tarifs' },
            { label: __('Contact'), href: '/contact' },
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
