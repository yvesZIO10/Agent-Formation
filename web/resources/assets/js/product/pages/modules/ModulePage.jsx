import { useEffect, useRef, useState } from 'react';
import { useParams } from 'react-router-dom';
import { IconArrowRight as ArrowRight, IconCheck as Check, IconX as X } from '@tabler/icons-react';
import { __ } from '../../../base/translate';
import { cn } from '../../lib';
import { PublicFrame } from '../../ui/public-frame';
import { landingCta, landingFrame } from '../welcome';
import { BracketBadge, CtaButton, DottedFrameCard, HatchDivider } from '../welcome/ConversePrimitives';
import { ConverseFaq } from '../welcome/ConverseFaq';
import { ConverseFinalCta } from '../welcome/ConverseFinalCta';
import { EpisodeSoundToggle } from '../welcome/EpisodeSound';
import { LandingFooter } from '../welcome/LandingFooter';
import { useEpisode } from '../welcome/story/useEpisode';
import { AgentsLivePage } from './AgentsLivePage';
import { SopStudioPage } from './SopStudioPage';
import { CapsulesPage } from './CapsulesPage';
import { FormationsPage } from './FormationsPage';
import { ApprenantsPage } from './ApprenantsPage';
import { findModulePage, modulePages, modulePath } from './content';

const REPLAY_MS = 2600; // the result stays on screen, then the episode plays again

/** The module's episode (story/episodes.js) with its voice-over, played while it is on screen, then again. */
export function EpisodeStage({ page }) {
    const canvas = useRef(null);
    const [seen, setSeen] = useState(false);
    const [run, setRun] = useState(true);
    const [beat, setBeat] = useState(0);
    useEffect(() => {
        const io = new IntersectionObserver(([entry]) => setSeen(entry.isIntersecting), { threshold: 0.35 });
        io.observe(canvas.current);
        return () => io.disconnect();
    }, []);
    useEffect(() => {
        if (run) return undefined;
        const again = window.setTimeout(() => setRun(true), REPLAY_MS);
        return () => window.clearTimeout(again);
    }, [run]);
    useEpisode(canvas, page.episode, { playing: seen && run, onBeat: setBeat, onEnd: () => setRun(false) });
    const beats = [__('You ask'), page.work, __('You get')];

    return (
        <DottedFrameCard padding="sm" innerClassName="overflow-hidden bg-[var(--ds-surface-0)] dark:bg-[var(--ds-surface-1)]">
            <div className="flex items-center border-b border-[var(--ds-border-divider)] pr-2 dark:border-white/[0.08]">
                <ol aria-hidden="true" className="flex flex-1 flex-wrap items-center gap-x-5 gap-y-1 px-4 py-2.5 font-mono text-[10px] uppercase tracking-[0.1em]">
                    {beats.map((b, i) => (
                        <li key={b} className={cn('inline-flex items-center gap-2 transition-colors duration-300', i === beat ? 'text-[var(--ds-text-primary)]' : 'text-[var(--ds-text-muted)]')}>
                            <span className={i <= beat ? 'text-[var(--ds-brand)]' : undefined}>0{i + 1}</span>
                            {b}
                        </li>
                    ))}
                </ol>
                <EpisodeSoundToggle />
            </div>
            <canvas ref={canvas} aria-hidden="true" className="block aspect-[16/10] max-h-[calc(100svh-12rem)] w-full" />
        </DottedFrameCard>
    );
}

const sectionTitle = 'font-editorial text-3xl font-medium leading-[1.08] tracking-[-0.02em] text-[var(--ds-text-primary)] sm:text-5xl';
const wrap = 'mx-auto max-w-6xl px-4 py-16 sm:px-8 sm:py-20';

/**
 * A product page (/produit/:slug), built from pages/modules/content.js: the promise and the module's episode, the
 * problem, how it works, what you get, the features (pages that gather them), the other pages, the FAQ, one call.
 */
export function ModulePage({ notFound }) {
    const { slug } = useParams();
    const page = findModulePage(slug);
    const cta = landingCta();
    useEffect(() => {
        if (page) document.title = `${page.name} · DemoBox`;
    }, [page]);
    // on arrival: the top of the page, or the section the address names (the header's menus lead to sections)
    useEffect(() => {
        const id = decodeURIComponent(window.location.hash.slice(1));
        if (!id) { window.scrollTo(0, 0); return undefined; }
        // once the page is drawn, then once more when its films and pictures have taken their place
        const go = () => document.getElementById(id)?.scrollIntoView({ block: 'start', behavior: 'instant' }); // an arrival, not a move: no smooth scroll to be cut short
        const timers = [150, 800].map((ms) => window.setTimeout(go, ms));
        return () => timers.forEach(window.clearTimeout);
    }, [slug]);
    if (!page) return notFound;
    if (page.slug === 'agents-live') return <AgentsLivePage page={page} cta={cta} />; // told by its film
    if (page.slug === 'sop-studio') return <SopStudioPage page={page} cta={cta} />;
    if (page.slug === 'capsules') return <CapsulesPage page={page} cta={cta} />;
    if (page.slug === 'formations') return <FormationsPage page={page} cta={cta} />;
    if (page.slug === 'apprenants') return <ApprenantsPage page={page} cta={cta} />;
    const others = modulePages().filter((p) => p.slug !== page.slug);

    return (
        <PublicFrame fullBleed showBasket={false} signOutRedirect="/" footer={<LandingFooter />} {...landingFrame(cta)}>
            {/* the promise, and the module told by its episode */}
            <section className="bg-[var(--ds-surface-0)] text-[var(--ds-text-primary)]" data-testid="module-hero">
                <div className="mx-auto grid max-w-6xl items-center gap-10 px-4 py-14 sm:px-8 sm:py-20 lg:grid-cols-12">
                    <div className="flex flex-col gap-6 lg:col-span-5">
                        <BracketBadge>{page.name}</BracketBadge>
                        <h1 className="font-editorial text-4xl font-normal leading-[1.06] tracking-[-0.015em] sm:text-5xl lg:text-[56px]">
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

            {/* the problem, then the way it works */}
            <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
                <div className={cn(wrap, 'grid gap-12 lg:grid-cols-12')}>
                    <div className="flex flex-col gap-5 lg:col-span-5">
                        <BracketBadge>{__('Today')}</BracketBadge>
                        <h2 className={sectionTitle}>{__('What it costs you today.')}</h2>
                        <ul className="grid gap-3">
                            {page.problem.map((line) => (
                                <li key={line} className="flex items-start gap-3 text-sm leading-6 text-[var(--ds-text-secondary)] sm:text-base">
                                    <X className="mt-1 size-4 shrink-0 text-[var(--ds-text-muted)]" aria-hidden />{line}
                                </li>
                            ))}
                        </ul>
                    </div>
                    <div className="flex flex-col gap-5 lg:col-span-7">
                        <BracketBadge>{__('How it works')}</BracketBadge>
                        <ol className="grid gap-3">
                            {page.steps.map(({ title, text }, i) => (
                                <li key={title} className="flex gap-4 rounded-2xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] p-5 dark:border-white/[0.1]">
                                    <span className="font-mono text-sm text-[var(--ds-brand)]">0{i + 1}</span>
                                    <div className="grid gap-1">
                                        <h3 className="text-base font-semibold tracking-tight">{title}</h3>
                                        <p className="text-sm leading-6 text-[var(--ds-text-secondary)]">{text}</p>
                                    </div>
                                </li>
                            ))}
                        </ol>
                    </div>
                </div>
            </section>

            <HatchDivider />

            {/* what you get, and the features of the pages that gather them */}
            <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
                <div className={cn(wrap, 'grid gap-10')}>
                    <div className="flex flex-col gap-5">
                        <BracketBadge>{__('You get')}</BracketBadge>
                        <ul className="flex flex-wrap gap-2">
                            {page.gives.map((give) => (
                                <li key={give} className="inline-flex items-center gap-2 rounded-full border border-[var(--ds-border-divider)] bg-[var(--ds-surface-0)] px-3.5 py-1.5 text-sm text-[var(--ds-text-primary)] dark:border-white/[0.1]">
                                    <Check className="size-3.5 text-[var(--ds-brand)]" aria-hidden />{give}
                                </li>
                            ))}
                        </ul>
                    </div>
                    {page.features && (
                        <div className="flex flex-col gap-6">
                            <h2 className={sectionTitle}>{page.featuresTitle ?? __('Everything it does.')}</h2>
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                {page.features.map(({ title, text, lead }) => (
                                    <article
                                        key={title}
                                        className={cn(
                                            'flex flex-col gap-2 rounded-2xl border p-5',
                                            lead ? 'border-[var(--ds-brand)]/40 bg-[var(--ds-brand)]/[0.05] sm:col-span-2' : 'border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] dark:border-white/[0.1]',
                                        )}
                                    >
                                        <h3 className="text-base font-semibold tracking-tight">{title}</h3>
                                        <p className="text-sm leading-6 text-[var(--ds-text-secondary)]">{text}</p>
                                    </article>
                                ))}
                            </div>
                        </div>
                    )}
                </div>
            </section>

            <HatchDivider />

            {/* the other pages, and the filmed tutorial that the landing page tells */}
            <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
                <div className={cn(wrap, 'flex flex-col gap-5')}>
                    <BracketBadge>{__('And also')}</BracketBadge>
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <a href="/" className="group flex flex-col gap-1 rounded-2xl border border-[var(--ds-border-divider)] p-5 transition-colors hover:border-[var(--ds-brand)]/50 dark:border-white/[0.1]">
                            <span className="inline-flex items-center gap-2 font-semibold">{__('Filmed tutorials')}<ArrowRight className="size-4 text-[var(--ds-brand)] transition-transform group-hover:translate-x-0.5" aria-hidden /></span>
                            <span className="text-sm leading-6 text-[var(--ds-text-secondary)]">{__('The agent opens your software, performs the task and films it.')}</span>
                        </a>
                        {others.map((p) => (
                            <a key={p.slug} href={modulePath(p.slug)} className="group flex flex-col gap-1 rounded-2xl border border-[var(--ds-border-divider)] p-5 transition-colors hover:border-[var(--ds-brand)]/50 dark:border-white/[0.1]">
                                <span className="inline-flex items-center gap-2 font-semibold">{p.name}<ArrowRight className="size-4 text-[var(--ds-brand)] transition-transform group-hover:translate-x-0.5" aria-hidden /></span>
                                <span className="text-sm leading-6 text-[var(--ds-text-secondary)]">{p.menu}</span>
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
