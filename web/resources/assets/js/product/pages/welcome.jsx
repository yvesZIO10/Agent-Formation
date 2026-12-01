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
                        className="bg-[#F8F7F4] text-[#111111] dark:bg-[#0A0A0B] dark:text-[#F5F5F4]"
                        data-testid="landing-featured-courses"
                    >
                        <div className="mx-auto grid max-w-6xl gap-8 border-x border-[#E5E4DF] px-4 py-16 sm:px-8 sm:py-20 dark:border-white/[0.08]">
                            <div className="flex flex-wrap items-end justify-between gap-4">
                                <div className="grid max-w-2xl gap-3">
                                    <BracketBadge>{__('Open e-learning')}</BracketBadge>
                                    <h2 className="text-2xl font-semibold tracking-[-0.03em] text-[#111111] sm:text-3xl dark:text-[#F5F5F4]">
                                        {__('Discover courses published on the open storefront')}
                                    </h2>
                                    <p className="text-sm text-[#66645E] dark:text-[#A1A1AA]">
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

            {/* 5. Stark #111111 Full-Bleed Architectural CTA Band (Hyper dark finale) */}
            <section className="relative overflow-hidden bg-[#0A0A0B] text-white">
                {/* The sky of the hero comes back behind the last call, on wide screens only: one more canvas is too much for a phone. */}
                {wide && <div className="absolute inset-0 opacity-70" aria-hidden="true"><AscendParticlesCanvas dark /></div>}
                <div className="relative mx-auto flex max-w-6xl flex-col gap-8 border-x border-white/[0.1] px-4 py-16 sm:flex-row sm:items-center sm:justify-between sm:px-8 sm:py-24">
                    <div className="grid max-w-xl gap-3">
                        <span className="inline-flex items-center gap-2 font-mono text-[11px] uppercase tracking-[0.12em] text-[#FA5D19]">
                            <span className="size-1.5 bg-[#FA5D19]" aria-hidden="true" />
                            {__('Start today')}
                        </span>
                        <h2 className="text-3xl font-semibold tracking-[-0.035em] text-white sm:text-4xl">
                            {__('Ready to launch your first course or live agent?')}
                        </h2>
                        <p className="text-sm leading-6 text-white/65 sm:text-base">
                            {__('Create your company workspace, invite your team and produce your first filmed tutorial directly from the chat.')}
                        </p>
                    </div>
                    <div className="flex shrink-0 flex-wrap gap-3">
                        {primaryCta.spa ? (
                            <Link
                                to={primaryCta.href}
                                className="inline-flex h-11 items-center gap-2 rounded-lg bg-[#FA5D19] px-6 font-mono text-xs font-medium uppercase tracking-[0.08em] text-white transition-colors hover:bg-[#E54E0D]"
                            >
                                <span>{primaryCta.label}</span>
                                <ArrowUpRight className="size-4" aria-hidden />
                            </Link>
                        ) : (
                            <a
                                href={primaryCta.href}
                                className="inline-flex h-11 items-center gap-2 rounded-lg bg-[#FA5D19] px-6 font-mono text-xs font-medium uppercase tracking-[0.08em] text-white transition-colors hover:bg-[#E54E0D]"
                            >
                                <span>{primaryCta.label}</span>
                                <ArrowUpRight className="size-4" aria-hidden />
                            </a>
                        )}
                        <Link
                            to="/formations"
                            className="inline-flex h-11 items-center gap-2 rounded-lg border border-white/25 px-6 font-mono text-xs font-medium uppercase tracking-[0.08em] text-white transition-colors hover:border-white hover:bg-white/[0.08]"
                        >
                            <span>{__('Explore open courses')}</span>
                        </Link>
                    </div>
                </div>
            </section>
        </PublicFrame>
    );
}
