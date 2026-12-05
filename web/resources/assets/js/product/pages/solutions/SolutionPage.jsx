import { useEffect } from 'react';
import { useParams } from 'react-router-dom';
import { ArrowRight, X } from 'lucide-react';
import { __ } from '../../../base/translate';
import { cn } from '../../lib';
import { PublicFrame } from '../../ui/public-frame';
import { landingCta, landingFrame } from '../welcome';
import { BracketBadge, CtaButton, HatchDivider } from '../welcome/ConversePrimitives';
import { ConverseFaq } from '../welcome/ConverseFaq';
import { ConverseFinalCta } from '../welcome/ConverseFinalCta';
import { LandingFooter } from '../welcome/LandingFooter';
import { Reveal, ScrollStory, card, h2, wrap } from '../modules/FilmPage';
import { EpisodeStage } from '../modules/ModulePage';
import { findModulePage, modulePath } from '../modules/content';
import { AnswerScene, CertificateScene } from '../modules/ApprenantsScenes';
import { DemoScene, LiveScene, ReplayScene } from '../modules/AgentsLiveScenes';
import { ScriptScene } from '../modules/CapsulesScenes';
import { BuildScene, DescribeScene, FollowScene, OutlineScene } from '../modules/FormationsScenes';
import { ImportScene, PublishScene, TogetherScene } from '../modules/SopStudioScenes';
import { findSolutionPage, solutionPages, solutionPath } from './content';

/** The scene of each step of `story`, taken from the product pages, in the order of content.js. */
const SCENES = {
    integration: [ImportScene, BuildScene, FollowScene, AnswerScene],
    'rh-qualite': [ImportScene, TogetherScene, PublishScene, CertificateScene],
    'erp-comptabilite': [DescribeScene, OutlineScene, BuildScene, AnswerScene],
    ventes: [ScriptScene, LiveScene, ReplayScene, DemoScene],
};

/**
 * A use-case page (/solutions/:slug), built from solutions/content.js: the need and its episode, what it costs today,
 * the way through with DemoBox told as the visitor scrolls, the modules that do it, the other needs, the FAQ, one call.
 */
export function SolutionPage({ notFound }) {
    const { slug } = useParams();
    const page = findSolutionPage(slug);
    const cta = landingCta();
    useEffect(() => {
        if (!page) return;
        document.title = `${page.name} · DemoBox`;
        window.scrollTo(0, 0);
    }, [page]);
    if (!page) return notFound;
    const steps = page.story.map((step, i) => ({ ...step, Scene: SCENES[page.slug][i] }));
    const others = solutionPages().filter((p) => p.slug !== page.slug);

    return (
        <PublicFrame fullBleed showBasket={false} signOutRedirect="/" footer={<LandingFooter />} {...landingFrame(cta)}>
            <section className="bg-ground text-label-1">
                <div className="mx-auto grid max-w-6xl items-center gap-10 px-4 py-14 sm:px-8 sm:py-20 lg:grid-cols-12">
                    <div className="flex flex-col gap-6 lg:col-span-5">
                        <BracketBadge>{page.name}</BracketBadge>
                        <h1 className="text-balance font-editorial text-4xl font-normal leading-[1.06] tracking-[-0.015em] sm:text-5xl lg:text-[56px]">
                            {page.title[0]}{' '}
                            <span className="italic text-[#FA5D19]">{page.title[1]}</span>
                        </h1>
                        <p className="text-base leading-7 text-label-2">{page.sub}</p>
                        {cta && <div><CtaButton cta={cta} /></div>}
                    </div>
                    <div className="lg:col-span-7">
                        <EpisodeStage key={page.slug} page={page} />
                    </div>
                </div>
            </section>

            <HatchDivider />

            <section className="bg-surface text-label-1">
                <div className={cn(wrap, 'flex flex-col gap-6')}>
                    <Reveal className="flex flex-col gap-5">
                        <BracketBadge>{__('Today')}</BracketBadge>
                        <h2 className={h2}>{__('What it costs you today.')}</h2>
                    </Reveal>
                    <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
                        {page.pain.map((line, i) => (
                            <Reveal key={line} delay={i * 100} className={cn(card, 'flex items-start gap-3 p-5 text-sm leading-6 text-label-2 sm:text-base')}>
                                <X className="mt-1 size-4 shrink-0 text-label-3" aria-hidden />{line}
                            </Reveal>
                        ))}
                    </div>
                </div>
            </section>

            <HatchDivider />
            <ScrollStory badge={__('With DemoBox')} title={__('How it goes, step by step.')} steps={steps} />
            <HatchDivider />

            <section className="bg-surface text-label-1">
                <div className={cn(wrap, 'flex flex-col gap-6')}>
                    <Reveal className="flex flex-col gap-5">
                        <BracketBadge>{__('The modules')}</BracketBadge>
                        <h2 className={h2}>{__('What makes it work.')}</h2>
                    </Reveal>
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        {page.modules.map(findModulePage).map((m) => (
                            <a key={m.slug} href={modulePath(m.slug)} className="group flex flex-col gap-1 rounded-2xl border border-hairline p-5 transition-colors hover:border-[#FA5D19]/50 dark:border-white/[0.1]">
                                <span className="inline-flex items-center gap-2 font-semibold">{m.name}<ArrowRight className="size-4 text-[#FA5D19] transition-transform group-hover:translate-x-0.5" aria-hidden /></span>
                                <span className="text-sm leading-6 text-label-2">{m.menu}</span>
                            </a>
                        ))}
                    </div>
                    <BracketBadge>{__('Other needs')}</BracketBadge>
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        {others.map((p) => (
                            <a key={p.slug} href={solutionPath(p.slug)} className="group flex items-start gap-3 rounded-2xl border border-hairline p-5 transition-colors hover:border-[#FA5D19]/50 dark:border-white/[0.1]">
                                <p.icon className="mt-0.5 size-4 shrink-0 text-[#FA5D19]" aria-hidden />
                                <span className="grid gap-1">
                                    <span className="font-semibold">{p.name}</span>
                                    <span className="text-sm leading-6 text-label-2">{p.menu}</span>
                                </span>
                            </a>
                        ))}
                    </div>
                </div>
            </section>

            <HatchDivider />
            <ConverseFaq items={page.faq} />
            <HatchDivider />
            <ConverseFinalCta cta={cta} />
        </PublicFrame>
    );
}
