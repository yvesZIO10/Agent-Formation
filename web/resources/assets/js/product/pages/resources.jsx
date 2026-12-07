import { useEffect } from 'react';
import { ArrowLeft, ArrowRight, ArrowUpRight, BookOpen, LifeBuoy, Radio, Sparkles } from 'lucide-react';
import { __ } from '../../base/translate';
import { markdownToProductHtml } from '../../base/markdown';
import { EmptyState } from '../common';
import { boot, cn } from '../lib';
import { Button } from '../ui/button';
import { badgeLink } from '../ui/misc';
import { PublicFrame } from '../ui/public-frame';
import { landingCta, landingFrame } from './welcome';
import { BracketAction, BracketBadge, BracketIcon, CtaButton, HatchDivider } from './welcome/ConversePrimitives';
import { LandingFooter } from './welcome/LandingFooter';
import { Orb, Reveal, card, mono, wrap } from './modules/FilmPage';

/** The four sections of the resources, in the order of the menu, each with the title of its page in two parts. */
export const resourceSections = () => [
    { key: 'aide', icon: LifeBuoy, title: __('Help centre'), hero: [__('Help,'), __('step by step.')], lead: __('Step by step, from the first workstation to your teams\' certificates.') },
    { key: 'guides', icon: BookOpen, title: __('Guides'), hero: [__('Guides to train'), __('your teams.')], lead: __('How companies train their teams on their software.') },
    { key: 'nouveautes', icon: Sparkles, title: __('What\'s new'), hero: [__('What has changed'), __('in DemoBox.')], lead: __('What has changed in DemoBox, version after version.') },
    { key: 'webinaires', icon: Radio, title: __('Webinars'), hero: [__('Live sessions,'), __('hosted by an AI agent.')], lead: __('The next live sessions of DemoBox, hosted by an AI agent: sign up and ask your questions out loud.') },
];

const locale = () => boot.locale || 'fr-FR';
const sessionTime = (ts) => new Date(ts * 1000).toLocaleString(locale(), { weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' });
const day = (date) => (date ? new Date(`${date}T12:00:00`).toLocaleDateString(locale(), { day: 'numeric', month: 'long', year: 'numeric' }) : '');
const num = (n) => `0${n + 1}`.slice(-2);
const itemPath = (section, item) => `/${section.key}/${item.slug}`;

function Prose({ text }) {
    // Markdown from the repository, sanitized by markdownToProductHtml.
    // eslint-disable-next-line react/no-danger
    return <div className="prose-thread min-w-0 break-words text-sm leading-relaxed sm:text-base" dangerouslySetInnerHTML={{ __html: markdownToProductHtml(text) }} />;
}

/** A window with its three dots and its label, as on the other pages of the site. */
function Window({ label, children, className }) {
    return (
        <div className="relative w-full">
            <div className="pointer-events-none absolute -inset-10 rounded-full bg-[#FA5D19]/[0.07] blur-3xl" aria-hidden />
            <div className={cn(card, 'relative overflow-hidden shadow-[0_30px_70px_-35px_rgba(17,17,19,0.45)]', className)}>
                <div className="flex items-center justify-between gap-3 border-b border-hairline bg-surface-2/60 px-5 py-3 dark:border-white/[0.08]">
                    <span className="flex gap-1.5" aria-hidden>
                        <span className="size-2.5 rounded-full bg-label-3/30" />
                        <span className="size-2.5 rounded-full bg-label-3/30" />
                        <span className="size-2.5 rounded-full bg-[#FA5D19]/70" />
                    </span>
                    <span className={cn(mono, 'truncate text-label-3')}>{label}</span>
                </div>
                {children}
            </div>
        </div>
    );
}

/** The first thing to open in a section: the first help step, the last guide, the last update, the next session. */
function Featured({ section, items }) {
    const first = items[0];
    if (section.key === 'webinaires') {
        return (
            <Window label={__('Next session')}>
                <div className="flex flex-col items-center gap-5 px-6 py-8 text-center">
                    <Orb size={72} speaking={Boolean(first)} dim={!first} />
                    {first ? (
                        <>
                            <span className={cn(mono, 'text-[#FA5D19]')}>{first.next_starts_at ? sessionTime(first.next_starts_at) : __('On demand, at any time')}</span>
                            <p className="font-editorial text-2xl leading-tight text-label-1">{first.title}</p>
                            <p className="text-xs text-label-3">{__('Hosted by %s', first.agent_name)} · {__('%d min', first.duration_min)}</p>
                            <Button asChild variant="brand"><a href={first.path}>{__('See the session')}<ArrowRight className="size-4" aria-hidden /></a></Button>
                        </>
                    ) : (
                        <p className="max-w-xs text-sm leading-6 text-label-2">{__('No session is scheduled right now. Write to us and we will show you DemoBox.')}</p>
                    )}
                </div>
            </Window>
        );
    }
    if (!first) return null;
    const featured = first;
    const label = { aide: __('Start here'), guides: __('Latest guide'), nouveautes: __('Latest update') }[section.key];
    const href = section.key === 'nouveautes' ? `#${featured.slug}` : itemPath(section, featured);
    return (
        <Window label={label}>
            <a href={href} className="group flex flex-col gap-4 px-6 py-7 transition-colors hover:bg-surface-2/40">
                <span className={cn(mono, 'text-[#FA5D19]')}>{section.key === 'aide' ? `${__('Step')} ${num(0)}` : day(featured.date)}</span>
                <span className="font-editorial text-2xl leading-tight text-label-1 sm:text-3xl">{featured.title}</span>
                {featured.description && <span className="text-sm leading-6 text-label-2">{featured.description}</span>}
                <span className="inline-flex items-center gap-2 text-sm font-medium text-[#FA5D19]">
                    {section.key === 'nouveautes' ? __('Read below') : __('Read')}
                    <ArrowRight className="size-4 transition-transform group-hover:translate-x-0.5" aria-hidden />
                </span>
            </a>
            {items.length > 1 && (
                <div className="flex items-center justify-between gap-3 border-t border-hairline bg-surface-2/40 px-6 py-3 text-xs text-label-3 dark:border-white/[0.08]">
                    <span>{section.title}</span>
                    <span className="font-mono">{items.length}</span>
                </div>
            )}
        </Window>
    );
}

/** The help, told as a path: one numbered step after the other, joined by a line. */
function HelpPath({ section, items }) {
    return (
        <ol className="relative grid gap-4">
            <span className="absolute bottom-8 left-[27px] top-8 w-px bg-gradient-to-b from-[#FA5D19]/60 via-hairline to-transparent dark:via-white/[0.1]" aria-hidden />
            {items.map((i, n) => (
                <Reveal key={i.slug} delay={n * 70}>
                    <li className="relative flex gap-5">
                        <span className="relative z-10 flex size-14 shrink-0 items-center justify-center rounded-2xl border border-hairline bg-surface font-mono text-sm text-[#FA5D19] dark:border-white/[0.1]">{num(n)}</span>
                        <a href={itemPath(section, i)} className={cn(card, 'group flex flex-1 items-center gap-4 p-5 transition-all duration-200 hover:-translate-y-0.5 hover:border-[#FA5D19]/40 sm:p-6')}>
                            <span className="grid flex-1 gap-1">
                                <span className="text-lg font-semibold tracking-tight text-label-1">{i.title}</span>
                                {i.description && <span className="text-sm leading-6 text-label-2">{i.description}</span>}
                            </span>
                            <ArrowUpRight className="size-4 shrink-0 text-label-3 transition-all group-hover:-translate-y-0.5 group-hover:translate-x-0.5 group-hover:text-[#FA5D19]" aria-hidden />
                        </a>
                    </li>
                </Reveal>
            ))}
        </ol>
    );
}

/** The guides, as cards. */
function GuideGrid({ section, items }) {
    return (
        <div className="grid grid-cols-1 gap-5 md:grid-cols-2">
            {items.map((i, n) => (
                <Reveal key={i.slug} delay={n * 100} className="h-full">
                    <a href={itemPath(section, i)} className={cn(card, 'group flex h-full flex-col gap-5 p-6 transition-all duration-200 hover:-translate-y-0.5 hover:border-[#FA5D19]/40 sm:p-8')}>
                        <div className="flex items-start justify-between gap-3">
                            <BracketIcon><BookOpen className="size-5" aria-hidden /></BracketIcon>
                            <span className={cn(mono, 'text-label-3')}>{day(i.date)}</span>
                        </div>
                        <div className="grid gap-2">
                            <h2 className="font-editorial text-2xl leading-tight text-label-1">{i.title}</h2>
                            {i.description && <p className="text-sm leading-6 text-label-2">{i.description}</p>}
                        </div>
                        <span className="mt-auto inline-flex items-center gap-2 text-sm font-medium text-[#FA5D19]">
                            {__('Read')}<ArrowRight className="size-4 transition-transform group-hover:translate-x-0.5" aria-hidden />
                        </span>
                    </a>
                </Reveal>
            ))}
        </div>
    );
}

/** What's new, as a changelog: the date on the left, a point on the line, the entry in full. */
function Changelog({ items }) {
    return (
        <ol className="relative grid gap-10">
            <span className="absolute bottom-0 left-[5px] top-2 w-px bg-hairline lg:left-[calc(25%+5px)] dark:bg-white/[0.1]" aria-hidden />
            {items.map((i, n) => (
                <li key={i.slug} id={i.slug} className="relative grid scroll-mt-24 gap-4 pl-8 lg:grid-cols-4 lg:gap-10 lg:pl-0">
                    <span className={cn('absolute left-0 top-1.5 size-[11px] rounded-full border-2 lg:left-[25%]', n === 0 ? 'border-[#FA5D19] bg-[#FA5D19]' : 'border-label-3/50 bg-surface')} aria-hidden />
                    <div className="lg:sticky lg:top-24 lg:self-start lg:pr-8 lg:text-right">
                        <span className={cn(mono, n === 0 ? 'text-[#FA5D19]' : 'text-label-3')}>{day(i.date)}</span>
                    </div>
                    <Reveal className={cn(card, 'flex flex-col gap-4 p-6 sm:p-8 lg:col-span-3 lg:ml-8')}>
                        <h2 className="font-editorial text-2xl leading-tight text-label-1">{i.title}</h2>
                        <Prose text={i.content} />
                    </Reveal>
                </li>
            ))}
        </ol>
    );
}

/** The webinars: a date block, the title, who hosts it. */
function WebinarGrid({ items }) {
    return (
        <div className="grid grid-cols-1 gap-5 md:grid-cols-2">
            {items.map((w, n) => {
                const date = w.next_starts_at ? new Date(w.next_starts_at * 1000) : null;
                return (
                    <Reveal key={w.slug} delay={n * 100} className="h-full">
                        <a href={w.path} className={cn(card, 'group flex h-full gap-5 p-6 transition-all duration-200 hover:-translate-y-0.5 hover:border-[#FA5D19]/40')}>
                            <span className="flex size-16 shrink-0 flex-col items-center justify-center rounded-xl border border-hairline bg-surface-2/60 dark:border-white/[0.1]">
                                {date ? (
                                    <>
                                        <span className="font-editorial text-2xl leading-none text-label-1">{date.getDate()}</span>
                                        <span className={cn(mono, 'mt-1 text-[#FA5D19]')}>{date.toLocaleDateString(locale(), { month: 'short' })}</span>
                                    </>
                                ) : <Radio className="size-5 text-[#FA5D19]" aria-hidden />}
                            </span>
                            <span className="grid flex-1 content-start gap-1.5">
                                <span className={cn(mono, 'text-label-3')}>{date ? sessionTime(w.next_starts_at) : __('On demand, at any time')}</span>
                                <span className="text-lg font-semibold tracking-tight text-label-1">{w.title}</span>
                                {w.subtitle && <span className="text-sm leading-6 text-label-2">{w.subtitle}</span>}
                                <span className="text-xs text-label-3">{__('Hosted by %s', w.agent_name)} · {__('%d min', w.duration_min)}</span>
                            </span>
                            <ArrowUpRight className="size-4 shrink-0 text-label-3 transition-all group-hover:-translate-y-0.5 group-hover:translate-x-0.5 group-hover:text-[#FA5D19]" aria-hidden />
                        </a>
                    </Reveal>
                );
            })}
        </div>
    );
}

/** The list of a section: its hero with the first thing to open, then all of it. */
function List({ section, items, cta }) {
    const body = {
        aide: <HelpPath section={section} items={items} />,
        guides: <GuideGrid section={section} items={items} />,
        nouveautes: <Changelog items={items} />,
        webinaires: <WebinarGrid items={items} />,
    }[section.key];
    return (
        <>
            <section className="overflow-clip bg-ground text-label-1">
                <div className="mx-auto grid max-w-6xl items-center gap-12 px-4 py-14 sm:px-8 sm:py-20 lg:grid-cols-12">
                    <Reveal className="flex flex-col gap-6 lg:col-span-6">
                        <BracketBadge>{section.title}</BracketBadge>
                        <h1 className="text-balance font-editorial text-4xl font-normal leading-[1.06] tracking-[-0.015em] sm:text-5xl lg:text-[56px]">
                            {section.hero[0]}{' '}
                            <span className="italic text-[#FA5D19]">{section.hero[1]}</span>
                        </h1>
                        <p className="text-base leading-7 text-label-2">{section.lead}</p>
                        <div className="flex flex-wrap items-center gap-3">
                            <CtaButton cta={cta} />
                            <BracketAction href="/contact">{__('Write to us')}</BracketAction>
                        </div>
                    </Reveal>
                    <div className="lg:col-span-6">
                        <Featured section={section} items={items} />
                    </div>
                </div>
            </section>
            {items.length > 0 && (
                <>
                    <HatchDivider />
                    <section className="bg-surface text-label-1">
                        <div className={cn(wrap, section.key === 'aide' && 'max-w-4xl')}>{body}</div>
                    </section>
                </>
            )}
            {items.length === 0 && section.key !== 'webinaires' && (
                <section className="bg-surface"><p className={cn(wrap, 'text-sm text-label-2')}>{__('Nothing here yet.')}</p></section>
            )}
        </>
    );
}

/** A help article or a guide: its header, its text with the steps around it, and the rest of its section beside it. */
function Article({ section, article, items }) {
    const at = items.findIndex((i) => i.slug === article.slug);
    const prev = at > 0 ? items[at - 1] : null;
    const next = at >= 0 && at < items.length - 1 ? items[at + 1] : null;
    const steps = section.key === 'aide';
    return (
        <>
            <section className="bg-ground text-label-1">
                <div className="mx-auto flex max-w-6xl flex-col gap-6 px-4 py-14 sm:px-8 sm:py-16">
                    <a href={`/${section.key}`} className={cn(badgeLink, 'w-fit')}><ArrowLeft className="size-4" aria-hidden />{section.title}</a>
                    <span className={cn(mono, 'text-[#FA5D19]')}>
                        {steps && at >= 0 ? __('Step %d of %d', at + 1, items.length) : day(article.date)}
                    </span>
                    <h1 className="max-w-4xl text-balance font-editorial text-4xl font-normal leading-[1.06] tracking-[-0.015em] sm:text-5xl lg:text-[56px]">{article.title}</h1>
                    {article.description && <p className="max-w-2xl text-base leading-7 text-label-2 sm:text-lg">{article.description}</p>}
                </div>
            </section>
            <HatchDivider />
            <section className="bg-surface text-label-1">
                <div className={cn(wrap, 'grid gap-10 lg:grid-cols-12')}>
                    <div className="flex min-w-0 flex-col gap-6 lg:col-span-8">
                        <div className={cn(card, 'p-6 sm:p-10')}><Prose text={article.content} /></div>
                        {(prev || next) && (
                            <nav className="grid gap-3 sm:grid-cols-2" aria-label={section.title}>
                                {prev ? (
                                    <a href={itemPath(section, prev)} className={cn(card, 'group flex flex-col gap-1 p-5 transition-colors hover:border-[#FA5D19]/40')}>
                                        <span className={cn(mono, 'inline-flex items-center gap-1.5 text-label-3')}><ArrowLeft className="size-3" aria-hidden />{steps ? __('Previous step') : __('Previous')}</span>
                                        <span className="text-sm font-semibold text-label-1">{prev.title}</span>
                                    </a>
                                ) : <span className="hidden sm:block" />}
                                {next && (
                                    <a href={itemPath(section, next)} className={cn(card, 'group flex flex-col items-end gap-1 p-5 text-right transition-colors hover:border-[#FA5D19]/40')}>
                                        <span className={cn(mono, 'inline-flex items-center gap-1.5 text-[#FA5D19]')}>{steps ? __('Next step') : __('Next')}<ArrowRight className="size-3" aria-hidden /></span>
                                        <span className="text-sm font-semibold text-label-1">{next.title}</span>
                                    </a>
                                )}
                            </nav>
                        )}
                    </div>
                    {items.length > 1 && (
                        <aside className="lg:col-span-4">
                            <div className={cn(card, 'overflow-hidden lg:sticky lg:top-24')}>
                                <p className={cn(mono, 'border-b border-hairline bg-surface-2/60 px-5 py-3 text-label-3 dark:border-white/[0.08]')}>{__('In this section')}</p>
                                <ol className="py-2">
                                    {items.map((o, n) => {
                                        const current = o.slug === article.slug;
                                        return (
                                            <li key={o.slug}>
                                                <a
                                                    href={itemPath(section, o)}
                                                    aria-current={current ? 'page' : undefined}
                                                    className={cn('flex items-start gap-3 border-l-2 px-5 py-2.5 text-sm transition-colors', current ? 'border-[#FA5D19] bg-[#FA5D19]/[0.06] font-medium text-label-1' : 'border-transparent text-label-2 hover:bg-surface-2/50 hover:text-label-1')}
                                                >
                                                    {steps && <span className={cn('font-mono text-xs leading-5', current ? 'text-[#FA5D19]' : 'text-label-3')}>{num(n)}</span>}
                                                    <span>{o.title}</span>
                                                </a>
                                            </li>
                                        );
                                    })}
                                </ol>
                            </div>
                        </aside>
                    )}
                </div>
            </section>
        </>
    );
}

/**
 * « Resources »: the help centre, the guides and what's new, written in Markdown in the repository (SiteResources),
 * and the webinars the super-admin listed (Webinars::listedPublic).
 */
export function ResourcesPage() {
    const cta = landingCta();
    const data = boot.resource_page;
    const section = resourceSections().find((s) => s.key === data?.section);
    useEffect(() => {
        if (section) document.title = `${data.article?.title ?? section.title} · DemoBox`;
    }, [data, section]);

    return (
        <PublicFrame fullBleed showBasket={false} signOutRedirect="/" footer={<LandingFooter />} {...landingFrame(cta)}>
            {!section || data.missing ? (
                <section className={wrap}>
                    <EmptyState title={__('Page not found')} action={<Button asChild><a href="/aide">{__('Help centre')}</a></Button>}>
                        {__('The page you are looking for does not exist.')}
                    </EmptyState>
                </section>
            ) : data.article
                ? <Article section={section} article={data.article} items={data.items} />
                : <List section={section} items={data.items} cta={cta} />}
            <HatchDivider />
            <section className="bg-surface-2/45 text-label-1">
                <div className="mx-auto max-w-6xl px-4 py-16 sm:px-8 sm:py-24">
                    <Reveal className="flex flex-col gap-8 rounded-2xl border border-hairline bg-surface p-8 shadow-[0_4px_20px_-10px_rgba(17,17,19,0.08)] sm:flex-row sm:items-center sm:justify-between sm:p-12 dark:border-white/[0.1]">
                        <div className="grid max-w-xl gap-3">
                            <BracketBadge>{__('Contact')}</BracketBadge>
                            <h2 className="font-editorial text-3xl font-medium leading-[1.12] tracking-[-0.02em] text-label-1 sm:text-4xl">
                                {__('Still a question?')}{' '}
                                <span className="text-[#FA5D19]">{__('We answer you.')}</span>
                            </h2>
                        </div>
                        <div className="flex flex-wrap items-center gap-3">
                            <BracketAction href="/contact">{__('Write to us')}</BracketAction>
                            <CtaButton cta={cta} />
                        </div>
                    </Reveal>
                </div>
            </section>
        </PublicFrame>
    );
}
