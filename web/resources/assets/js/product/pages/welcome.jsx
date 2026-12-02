import { Link } from 'react-router-dom';
import { ArrowRight, ArrowUpRight } from 'lucide-react';
import { __ } from '../../base/translate';
import { api, boot, useResource } from '../lib';
import { badgeLink } from '../ui/misc';
import { PublicFrame } from '../ui/public-frame';
import { useBasket } from './basket';
import { MarketCourseCard } from './market';
import { ConverseHero } from './welcome/ConverseHero';
import { ConverseFeatures } from './welcome/ConverseFeatures';
import { ConverseProductions } from './welcome/ConverseProductions';
import { SoftwareMarquee } from './welcome/SoftwareMarquee';
import { ConverseSteps } from './welcome/ConverseSteps';
import { ConverseUpdate } from './welcome/ConverseUpdate';
import { ConverseSecurity } from './welcome/ConverseSecurity';
import { ConversePricing } from './welcome/ConversePricing';
import { ConverseFaq } from './welcome/ConverseFaq';
import { LandingFooter } from './welcome/LandingFooter';
import { AscendParticlesCanvas } from './welcome/AscendParticlesCanvas';
import { ConverseComparison } from './welcome/ConverseComparison';
import { BracketBadge, HatchDivider } from './welcome/ConversePrimitives';

/**
 * Product Landing Page (`/`) — Full-page Converse architecture powered by
 * Firecrawl / Hyper color & hairline grid discipline (#F8F7F4, #111111, #FA5D19).
 */
export function Welcome() {
    const basket = useBasket();
    const { data: marketRes } = useResource(() => api('GET', '/api/market').catch(() => null), 'landing-market');
    const featuredCourses = (marketRes?.data?.courses ?? []).slice(0, 3);
    const basketCount = basket?.courses?.length ?? 0;
    const wide = window.matchMedia?.('(min-width: 1024px)').matches ?? false;

    const primaryCta = boot.signed_in
        ? (boot.buyer_only
            ? { label: __('My purchases'), href: '/formations/mes-achats', spa: true }
            : { label: __('Open my studio'), href: '/app/chat', spa: true })
        : (boot.signup
            ? { label: __('Register your company'), href: '/signup', spa: false }
            : { label: __('Sign in'), href: '/login', spa: false });

    return (
        <PublicFrame
            fullBleed
            basketCount={basketCount}
            showBasket={basketCount > 0}
            signOutRedirect="/"
            footer={<LandingFooter />}
        >
            {/* 1. Interactive Saffron Field WebGL Hero + Short Hook + Centered Chat Bar */}
            <ConverseHero />

            <HatchDivider />

            {/* The kinds of software the agent works in, drifting with the scroll */}
            <SoftwareMarquee />

            <HatchDivider />

            {/* One prompt, four productions: the modes of the chat, each told in three drawings */}
            <ConverseProductions />

            <HatchDivider />

            {/* How it works: five steps, pinned on a wide page */}
            <ConverseSteps />

            <HatchDivider />

            {/* 2. Converse Asymmetric Features Bento with 4-Corner Brackets */}
            <ConverseFeatures primaryCta={primaryCta} />

            <HatchDivider />

            {/* Update by chapter: only what the new version touched is filmed again */}
            <ConverseUpdate />

            <HatchDivider />

            {/* 3. Hyper-Style Architectural Comparison Matrix */}
            <ConverseComparison />

            <HatchDivider />

            {/* Security: four guarantees */}
            <ConverseSecurity />

            <HatchDivider />

            {/* Pricing by the seat, with fictitious prices for now */}
            <ConversePricing primaryCta={primaryCta} />

            {/* 4. Dynamic preview of Open E-learning storefront (/formations) */}
            {featuredCourses.length > 0 && (
                <>
                    <HatchDivider />
                    <section
                        className="bg-surface text-label-1"
                        data-testid="landing-featured-courses"
                    >
                        <div className="mx-auto grid max-w-6xl gap-8 px-4 py-16 sm:px-8 sm:py-20">
                            <div className="flex flex-wrap items-end justify-between gap-4">
                                <div className="grid max-w-2xl gap-3">
                                    <BracketBadge>{__('Open e-learning')}</BracketBadge>
                                    <h2 className="font-editorial text-2xl font-medium tracking-[-0.02em] text-label-1 sm:text-4xl">
                                        {__('Discover courses published on the open storefront')}
                                    </h2>
                                    <p className="text-sm text-label-2">
                                        {__('Try free preview lessons right now and earn a verifiable certificate on completion.')}
                                    </p>
                                </div>
                                <Link to="/formations" className={badgeLink}>
                                    {__('See all courses')}<ArrowRight className="size-3.5" aria-hidden />
                                </Link>
                            </div>

                            <div className="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
                                {featuredCourses.map((course) => (
                                    <MarketCourseCard key={course.id} course={course} />
                                ))}
                            </div>
                        </div>
                    </section>
                </>
            )}

            <HatchDivider />

            {/* The questions people ask before they start */}
            <ConverseFaq />

            <HatchDivider />

            {/* 5. Clean Claude Pure White Final CTA Band */}
            <section className="bg-surface-2/45 text-label-1">
                <div className="mx-auto max-w-6xl px-4 py-16 sm:px-8 sm:py-24">
                    <div className="flex flex-col gap-8 rounded-2xl border border-hairline bg-surface p-8 shadow-[0_4px_20px_-10px_rgba(17,17,19,0.08)] sm:flex-row sm:items-center sm:justify-between sm:p-12">
                        <div className="grid max-w-xl gap-3">
                            <BracketBadge>{__('Start today')}</BracketBadge>
                            <h2 className="font-editorial text-3xl font-medium leading-[1.12] tracking-[-0.02em] text-label-1 sm:text-4xl">
                                {__('Ready to launch your first course or live agent?')}
                            </h2>
                            <p className="text-sm leading-6 text-label-2 sm:text-base">
                                {__('Create your company workspace, invite your team and produce your first filmed tutorial directly from the chat.')}
                            </p>
                        </div>
                        <div className="flex shrink-0 flex-wrap gap-3">
                            {primaryCta.spa ? (
                                <Link
                                    to={primaryCta.href}
                                    className="inline-flex h-11 items-center gap-2 rounded-xl bg-label-1 px-6 text-sm font-medium text-surface transition-opacity hover:opacity-90"
                                >
                                    <span>{primaryCta.label}</span>
                                    <ArrowRight className="size-4" aria-hidden />
                                </Link>
                            ) : (
                                <a
                                    href={primaryCta.href}
                                    className="inline-flex h-11 items-center gap-2 rounded-xl bg-label-1 px-6 text-sm font-medium text-surface transition-opacity hover:opacity-90"
                                >
                                    <span>{primaryCta.label}</span>
                                    <ArrowRight className="size-4" aria-hidden />
                                </a>
                            )}
                            <Link
                                to="/formations"
                                className="inline-flex h-11 items-center gap-2 rounded-xl border border-hairline bg-surface px-6 text-sm font-medium text-label-1 transition-colors hover:border-stroke hover:bg-surface-2"
                            >
                                <span>{__('Explore open courses')}</span>
                            </Link>
                        </div>
                    </div>
                </div>
            </section>
        </PublicFrame>
    );
}
