import { useEffect, useRef, useState } from 'react';
import { useParams } from 'react-router-dom';
import { IconArrowDown as ArrowDown, IconArrowUpRight as ArrowUpRight, IconFileText as FileText, IconMovie as Film, IconSchool as GraduationCap, IconRadio as Radio, IconUsers as Users, IconX as X } from '@tabler/icons-react';
import { __ } from '../../../base/translate';
import { cn } from '../../lib';
import { PublicFrame } from '../../ui/public-frame';
import { landingCta, landingFrame } from '../welcome';
import { BracketBadge, BracketIcon, CtaButton, DottedFrameCard, HatchDivider } from '../welcome/ConversePrimitives';
import { ConverseFaq } from '../welcome/ConverseFaq';
import { ConverseFinalCta } from '../welcome/ConverseFinalCta';
import { LandingFooter } from '../welcome/LandingFooter';
import { Reveal, ScrollStory, card, h2, mono, still, useSeen, wrap } from '../modules/FilmPage';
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
    ventes: [ScriptScene, LiveScene, ReplayScene, AnswerScene, DemoScene],
};

/** The icon of each product page, as the Product menu shows it (welcome.jsx). */
const MODULE_ICONS = { 'agents-live': Radio, 'sop-studio': FileText, capsules: Film, formations: GraduationCap, apprenants: Users };

/** What the need costs today, written as a ledger: one line after the other, then the way out below. */
function CostLedger({ lines }) {
    const ref = useRef(null);
    const seen = useSeen(ref);
    const [shown, setShown] = useState(0);
    useEffect(() => {
        if (!seen) return undefined;
        if (still()) { setShown(lines.length + 1); return undefined; }
        const timer = setInterval(() => setShown((n) => (n > lines.length ? n : n + 1)), 380);
        return () => clearInterval(timer);
    }, [seen, lines.length]);

    return (
        <div ref={ref} className="relative w-full">
            <DottedFrameCard padding="md" innerClassName="overflow-hidden">
                <div className="flex items-center justify-between gap-3 border-b border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]/60 px-5 py-3 dark:border-white/[0.08]">
                    <span className="flex gap-1.5" aria-hidden>
                        <span className="size-2.5 rounded-full bg-[var(--ds-text-muted)]/30" />
                        <span className="size-2.5 rounded-full bg-[var(--ds-text-muted)]/30" />
                        <span className="size-2.5 rounded-full bg-[var(--ds-text-muted)]/30" />
                    </span>
                    <span className={cn(mono, 'truncate text-[var(--ds-text-muted)]')}>{__('Today, without DemoBox')}</span>
                </div>
                <ol className="divide-y divide-[var(--ds-border-divider)] dark:divide-white/[0.08]">
                    {lines.map((line, i) => (
                        <li
                            key={line}
                            className="flex items-start gap-4 px-5 py-4 transition-all duration-500 sm:px-6"
                            style={{ opacity: shown > i ? 1 : 0, transform: shown > i ? 'none' : 'translateY(6px)' }}
                        >
                            <span className="mt-0.5 font-mono text-xs text-[var(--ds-text-muted)]">0{i + 1}</span>
                            <span className="flex-1 text-sm leading-6 text-[var(--ds-text-primary)] sm:text-base">{line}</span>
                            <X className="mt-1 size-4 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />
                        </li>
                    ))}
                </ol>
                <a
                    href="#avec-demobox"
                    className={cn('group flex items-center gap-3 border-t border-[var(--ds-border-divider)] px-5 py-4 transition-colors duration-500 sm:px-6 dark:border-white/[0.08]', shown > lines.length ? 'bg-[var(--ds-brand)]/[0.08]' : 'bg-[var(--ds-surface-2)]/40')}
                >
                    <span className="flex-1 text-sm font-medium text-[var(--ds-text-primary)]">{__('With DemoBox, step by step')}</span>
                    <ArrowDown className="size-4 text-[var(--ds-brand)] transition-transform group-hover:translate-y-0.5" aria-hidden />
                </a>
            </DottedFrameCard>
        </div>
    );
}

/** A card that leads to another page: its icon, its name, what it does. */
function LinkCard({ href, icon: Icon, name, text, delay }) {
    return (
        <Reveal delay={delay} className="h-full">
            <a href={href} className={cn(card, 'group flex h-full flex-col gap-5 p-6 transition-all duration-200 hover:-translate-y-0.5 hover:border-[var(--ds-brand)]/40')}>
                <div className="flex items-start justify-between gap-3">
                    <BracketIcon><Icon className="size-5" aria-hidden /></BracketIcon>
                    <ArrowUpRight className="size-4 text-[var(--ds-text-muted)] transition-all group-hover:-translate-y-0.5 group-hover:translate-x-0.5 group-hover:text-[var(--ds-brand)]" aria-hidden />
                </div>
                <div className="grid gap-1.5">
                    <h3 className="text-lg font-semibold tracking-tight text-[var(--ds-text-primary)]">{name}</h3>
                    <p className="text-sm leading-6 text-[var(--ds-text-secondary)]">{text}</p>
                </div>
            </a>
        </Reveal>
    );
}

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
    const scenes = SCENES[page.slug] ?? [];
    const steps = page.story.map((step, i) => ({ ...step, Scene: scenes[i] ?? scenes[scenes.length - 1] }));
    const others = solutionPages().filter((p) => p.slug !== page.slug);

    return (
        <PublicFrame fullBleed showBasket={false} signOutRedirect="/" footer={<LandingFooter />} {...landingFrame(cta)}>
            <section className="bg-[var(--ds-surface-0)] text-[var(--ds-text-primary)]">
                <div className="mx-auto grid max-w-6xl items-center gap-10 px-4 py-14 sm:px-8 sm:py-20 lg:grid-cols-12">
                    <div className="flex flex-col gap-6 lg:col-span-5">
                        <BracketBadge>{page.name}</BracketBadge>
                        <h1 className="text-balance font-editorial text-4xl font-normal leading-[1.06] tracking-[-0.015em] sm:text-5xl lg:text-[56px]">
                            {page.title[0]}{' '}
                            <span className="italic text-[var(--ds-brand)]">{page.title[1]}</span>
                        </h1>
                        <p className="text-base leading-7 text-[var(--ds-text-secondary)]">{page.sub}</p>
                        {cta && <div><CtaButton cta={cta} /></div>}
                    </div>
                    <div className="lg:col-span-7">
                        <EpisodeStage key={page.slug} page={page} />
                    </div>
                </div>
            </section>

            <HatchDivider />

            <section className="overflow-clip bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
                <div className={cn(wrap, 'grid items-center gap-12 lg:grid-cols-12')}>
                    <Reveal className="flex flex-col gap-5 lg:col-span-5">
                        <BracketBadge>{__('Today')}</BracketBadge>
                        <h2 className={h2}>
                            {__('What it costs')}{' '}
                            <span className="text-[var(--ds-brand)]">{__('you today.')}</span>
                        </h2>
                    </Reveal>
                    <div className="lg:col-span-7">
                        <CostLedger lines={page.pain} />
                    </div>
                </div>
            </section>

            <HatchDivider />
            <div id="avec-demobox" className="scroll-mt-16">
                <ScrollStory badge={__('With DemoBox')} title={__('How it goes, step by step.')} steps={steps} />
            </div>
            <HatchDivider />

            <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
                <div className={cn(wrap, 'flex flex-col gap-10')}>
                    <Reveal className="flex max-w-2xl flex-col gap-5">
                        <BracketBadge>{__('The modules')}</BracketBadge>
                        <h2 className={h2}>
                            {__('What makes')}{' '}
                            <span className="text-[var(--ds-brand)]">{__('it work.')}</span>
                        </h2>
                    </Reveal>
                    <div className="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-4">
                        {page.modules.map(findModulePage).map((m, i) => (
                            <LinkCard key={m.slug} href={modulePath(m.slug)} icon={MODULE_ICONS[m.slug]} name={m.name} text={m.menu} delay={i * 80} />
                        ))}
                    </div>
                </div>
            </section>

            <HatchDivider />
            <section className="bg-[var(--ds-surface-2)]/45 text-[var(--ds-text-primary)]">
                <div className={cn(wrap, 'flex flex-col gap-10')}>
                    <Reveal className="flex max-w-2xl flex-col gap-5">
                        <BracketBadge>{__('Other needs')}</BracketBadge>
                        <h2 className={h2}>
                            {__('DemoBox also')}{' '}
                            <span className="text-[var(--ds-brand)]">{__('answers these.')}</span>
                        </h2>
                    </Reveal>
                    <div className="grid grid-cols-1 gap-5 md:grid-cols-3">
                        {others.map((p, i) => (
                            <LinkCard key={p.slug} href={solutionPath(p.slug)} icon={p.icon} name={p.name} text={p.menu} delay={i * 100} />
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
