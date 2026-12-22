import { useEffect, useMemo, useState } from 'react';
import { Link, useLocation, useParams } from 'react-router-dom';
import { IconArrowLeft as ArrowLeft, IconArrowRight as ArrowRight, IconArrowUpRight as ArrowUpRight, IconBook as BookOpen, IconCheck as Check, IconChevronRight as ChevronRight, IconClock as Clock, IconCopy as Copy, IconLifebuoy as LifeBuoy, IconList as ListIcon, IconMessageCircle as MessageCircle, IconRadio as Radio, IconRss as Rss, IconShare as Share2, IconSparkles as Sparkles, IconStar as Star, IconTag as Tag, IconX as X } from '@tabler/icons-react';
import { toast } from 'sonner';
import { extractMarkdownHeadings } from '../../base/markdown';
import { __ } from '../../base/translate';
import { EmptyState, Loading } from '../common';
import { api, boot, cn } from '../lib';
import { Button } from '../ui/button';
import { ChatMarkdown } from '../ui/chat-primitives';
import { SearchField } from '../ui/input';
import { badgeLink } from '../ui/misc';
import { PublicFrame } from '../ui/public-frame';
import { Tooltip } from '../ui/tooltip';
import { landingCta, landingFrame } from './welcome';
import { BracketAction, BracketBadge, BracketIcon, CtaButton, DottedFrameCard, HatchDivider } from './welcome/ConversePrimitives';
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

function Prose({ text, editorial = false }) {
    return (
        <div className={cn('min-w-0', editorial ? 'prose-editorial' : 'text-sm leading-relaxed sm:text-base')}>
            <ChatMarkdown text={text || ''} scope="cms-public" localImages={false} />
        </div>
    );
}

const CATEGORY_ACCENTS = {
    'Méthode & Formation': 'from-[var(--ds-brand)]/16 via-[var(--ds-brand)]/5 to-transparent text-[var(--ds-brand)]',
    Onboarding: 'from-emerald-500/16 via-emerald-500/5 to-transparent text-emerald-600 dark:text-emerald-400',
    'ERP & Logiciels': 'from-sky-500/16 via-sky-500/5 to-transparent text-sky-600 dark:text-sky-400',
    'Conformité & Qualité': 'from-amber-500/16 via-amber-500/5 to-transparent text-amber-600 dark:text-amber-400',
    'Produit & IA': 'from-violet-500/16 via-violet-500/5 to-transparent text-violet-600 dark:text-violet-400',
    'Retours d’expérience': 'from-rose-500/16 via-rose-500/5 to-transparent text-rose-600 dark:text-rose-400',
};

function initialsOf(name) {
    return String(name || 'DB')
        .split(/\s+/)
        .filter(Boolean)
        .map((w) => w[0])
        .join('')
        .slice(0, 2)
        .toUpperCase();
}

/** 16:9 cover visual for a guide card or hero: real cover image when uploaded, or an architectural typographic cover tinted by rubrique. */
function GuideCover({ article, large = false }) {
    const accent = CATEGORY_ACCENTS[article.category] || CATEGORY_ACCENTS['Méthode & Formation'];
    if (article.cover_image) {
        return (
            <div className={cn('relative overflow-hidden bg-[var(--ds-surface-2)]', large ? 'aspect-[16/10] lg:aspect-auto lg:h-full' : 'aspect-video')}>
                <img
                    src={article.cover_image}
                    alt={article.cover_alt || article.title}
                    loading={large ? 'eager' : 'lazy'}
                    className="size-full object-cover transition-transform duration-500 group-hover:scale-[1.03]"
                />
            </div>
        );
    }
    return (
        <div
            className={cn(
                'relative flex flex-col justify-between overflow-hidden bg-gradient-to-br p-6',
                accent,
                large ? 'min-h-[240px] p-8 lg:h-full' : 'aspect-video',
            )}
        >
            <div
                className="pointer-events-none absolute inset-0 opacity-35 dark:opacity-20"
                style={{ backgroundImage: 'radial-gradient(currentColor 0.85px, transparent 0.85px)', backgroundSize: '18px 18px' }}
                aria-hidden
            />
            <div className="relative flex items-center justify-between gap-2">
                <span className="inline-flex items-center gap-1.5 rounded-full border border-current/25 bg-[var(--ds-surface-1)]/85 px-2.5 py-0.5 font-mono text-[12px] font-medium uppercase tracking-wider backdrop-blur-sm">
                    <BookOpen className="size-3" aria-hidden />
                    {article.category || 'Guide'}
                </span>
                {article.reading_time > 0 && (
                    <span className="rounded-full bg-[var(--ds-surface-1)]/80 px-2 py-0.5 font-mono text-[12px] text-[var(--ds-text-secondary)] backdrop-blur-sm">
                        {article.reading_time} min
                    </span>
                )}
            </div>
            <p className={cn('relative font-editorial leading-tight text-[var(--ds-text-primary)]/90 line-clamp-3', large ? 'text-2xl sm:text-3xl' : 'text-lg sm:text-xl')}>
                {article.title}
            </p>
        </div>
    );
}

/** Share buttons (LinkedIn, X, WhatsApp, Copy link) + optional RSS link. */
function ShareBar({ title, compact = false }) {
    const [copied, setCopied] = useState(false);
    const url = typeof window !== 'undefined' ? window.location.href : '';
    const encUrl = encodeURIComponent(url);
    const encTitle = encodeURIComponent(title || 'DemoBox');

    const copyLink = async () => {
        try {
            await navigator.clipboard.writeText(url);
            setCopied(true);
            toast.success('Lien copié dans le presse-papiers.');
            setTimeout(() => setCopied(false), 1800);
        } catch {
            toast.error('Impossible de copier le lien.');
        }
    };

    const btnCls = 'inline-flex h-8 items-center justify-center gap-1.5 rounded-lg border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-2.5 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors hover:border-[var(--ds-border)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]';

    return (
        <div className="flex flex-wrap items-center gap-1.5">
            <Tooltip label="Partager sur LinkedIn" side="top">
                <a
                    href={`https://www.linkedin.com/sharing/share-offsite/?url=${encUrl}`}
                    target="_blank"
                    rel="noreferrer"
                    aria-label="Partager sur LinkedIn"
                    className={btnCls}
                >
                    <span className="font-mono text-[12px] font-bold">in</span>
                    {!compact && <span>LinkedIn</span>}
                </a>
            </Tooltip>
            <Tooltip label="Partager sur X" side="top">
                <a
                    href={`https://x.com/intent/tweet?url=${encUrl}&text=${encTitle}`}
                    target="_blank"
                    rel="noreferrer"
                    aria-label="Partager sur X"
                    className={btnCls}
                >
                    <span className="font-mono text-[12px] font-bold">𝕏</span>
                    {!compact && <span>X</span>}
                </a>
            </Tooltip>
            <Tooltip label="Partager sur WhatsApp" side="top">
                <a
                    href={`https://wa.me/?text=${encTitle}%20${encUrl}`}
                    target="_blank"
                    rel="noreferrer"
                    aria-label="Partager sur WhatsApp"
                    className={btnCls}
                >
                    <MessageCircle className="size-3.5" aria-hidden />
                    {!compact && <span>WhatsApp</span>}
                </a>
            </Tooltip>
            <Tooltip label="Copier le lien" side="top">
                <button type="button" onClick={copyLink} aria-label="Copier le lien" className={btnCls}>
                    {copied ? <Check className="size-3.5 text-[var(--ds-green)]" aria-hidden /> : <Copy className="size-3.5" aria-hidden />}
                    {!compact && <span>{copied ? 'Copié' : 'Copier'}</span>}
                </button>
            </Tooltip>
        </div>
    );
}

/** Thin reading progress bar pinned under the sticky public header. */
function ReadingProgressBar() {
    const [pct, setPct] = useState(0);
    useEffect(() => {
        const update = () => {
            const doc = document.documentElement;
            const total = doc.scrollHeight - window.innerHeight;
            setPct(total > 0 ? Math.min(100, Math.max(0, (window.scrollY / total) * 100)) : 0);
        };
        update();
        window.addEventListener('scroll', update, { passive: true });
        window.addEventListener('resize', update);
        return () => {
            window.removeEventListener('scroll', update);
            window.removeEventListener('resize', update);
        };
    }, []);
    return (
        <div className="pointer-events-none fixed inset-x-0 top-16 z-30 h-[2.5px] bg-transparent" aria-hidden>
            <div className="h-full bg-[var(--ds-brand)] transition-[width] duration-75" style={{ width: `${pct}%` }} />
        </div>
    );
}

/** Sticky Table of Contents with active heading highlight while scrolling. */
function TableOfContents({ headings }) {
    const [activeId, setActiveId] = useState(headings[0]?.id || '');

    useEffect(() => {
        if (!headings.length) return undefined;
        const onScroll = () => {
            let current = headings[0].id;
            for (const h of headings) {
                const el = document.getElementById(h.id);
                if (el && el.getBoundingClientRect().top <= 130) {
                    current = h.id;
                }
            }
            setActiveId(current);
        };
        onScroll();
        window.addEventListener('scroll', onScroll, { passive: true });
        return () => window.removeEventListener('scroll', onScroll);
    }, [headings]);

    if (!headings.length) return null;

    return (
        <div className={cn(card, 'overflow-hidden')}>
            <p className={cn(mono, 'flex items-center gap-2 border-b border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]/60 px-5 py-3 text-[var(--ds-text-muted)] dark:border-white/[0.08]')}>
                <ListIcon className="size-3.5" aria-hidden />Sommaire
            </p>
            <nav aria-label="Sommaire de l’article" className="py-2">
                <ol className="grid">
                    {headings.map((h) => {
                        const active = activeId === h.id;
                        return (
                            <li key={h.id}>
                                <a
                                    href={`#${h.id}`}
                                    className={cn(
                                        'block border-l-2 py-1.5 pr-4 text-[13px] leading-5 transition-colors',
                                        h.level === 3 ? 'pl-7 text-xs' : 'pl-4',
                                        active
                                            ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/[0.06] font-medium text-[var(--ds-text-primary)]'
                                            : 'border-transparent text-[var(--ds-text-secondary)] hover:bg-[var(--ds-surface-2)]/50 hover:text-[var(--ds-text-primary)]',
                                    )}
                                >
                                    {h.text}
                                </a>
                            </li>
                        );
                    })}
                </ol>
            </nav>
        </div>
    );
}

/** A window with its three dots and its label, as on the other pages of the site. */
function Window({ label, children, className }) {
    return (
        <DottedFrameCard padding="md" className="w-full" innerClassName={cn('overflow-hidden', className)}>
            <div className="flex items-center justify-between gap-3 border-b border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]/60 px-5 py-3 dark:border-white/[0.08]">
                <span className="flex gap-1.5" aria-hidden>
                    <span className="size-2.5 rounded-full bg-[var(--ds-text-muted)]/30" />
                    <span className="size-2.5 rounded-full bg-[var(--ds-text-muted)]/30" />
                    <span className="size-2.5 rounded-full bg-[var(--ds-brand)]/70" />
                </span>
                <span className={cn(mono, 'truncate text-[var(--ds-text-muted)]')}>{label}</span>
            </div>
            {children}
        </DottedFrameCard>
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
                            <span className={cn(mono, 'text-[var(--ds-brand)]')}>{first.next_starts_at ? sessionTime(first.next_starts_at) : __('On demand, at any time')}</span>
                            <p className="font-editorial text-2xl leading-tight text-[var(--ds-text-primary)]">{first.title}</p>
                            <p className="text-xs text-[var(--ds-text-muted)]">{__('Hosted by %s', first.agent_name)} · {__('%d min', first.duration_min)}</p>
                            <Button asChild variant="brand"><a href={first.path}>{__('See the session')}<ArrowRight className="size-4" aria-hidden /></a></Button>
                        </>
                    ) : (
                        <p className="max-w-xs text-sm leading-6 text-[var(--ds-text-secondary)]">{__('No session is scheduled right now. Write to us and we will show you DemoBox.')}</p>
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
            <a href={href} className="group flex flex-col gap-4 px-6 py-7 transition-colors hover:bg-[var(--ds-surface-2)]/40">
                <span className={cn(mono, 'text-[var(--ds-brand)]')}>{section.key === 'aide' ? `${__('Step')} ${num(0)}` : day(featured.date)}</span>
                <span className="font-editorial text-2xl leading-tight text-[var(--ds-text-primary)] sm:text-3xl">{featured.title}</span>
                {featured.description && <span className="text-sm leading-6 text-[var(--ds-text-secondary)]">{featured.description}</span>}
                <span className="inline-flex items-center gap-2 text-sm font-medium text-[var(--ds-brand)]">
                    {section.key === 'nouveautes' ? __('Read below') : __('Read')}
                    <ArrowRight className="size-4 transition-transform group-hover:translate-x-0.5" aria-hidden />
                </span>
            </a>
            {items.length > 1 && (
                <div className="flex items-center justify-between gap-3 border-t border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]/40 px-6 py-3 text-xs text-[var(--ds-text-muted)] dark:border-white/[0.08]">
                    <span>{section.title}</span>
                    <span className="font-mono">{items.length}</span>
                </div>
            )}
        </Window>
    );
}

const RELEASE_BADGE_STYLES = {
    Nouveauté: 'border-[var(--ds-brand)]/30 bg-[var(--ds-brand)]/10 text-[var(--ds-brand)]',
    Amélioration: 'border-sky-500/30 bg-sky-500/10 text-sky-600 dark:text-sky-400',
    'IA & Voix': 'border-violet-500/30 bg-violet-500/10 text-violet-600 dark:text-violet-400',
    Sécurité: 'border-emerald-500/30 bg-emerald-500/10 text-emerald-600 dark:text-emerald-400',
    Correctif: 'border-amber-500/30 bg-amber-500/10 text-amber-600 dark:text-amber-400',
};

/** Editorial Help Centre index (`/aide`): search, dynamic help rubriques, and the signature step-by-step numbered path. */
function HelpCentrePage({ section, items }) {
    const { search } = useLocation();
    const initialParams = new URLSearchParams(search);
    const [activeCategory, setActiveCategory] = useState(() => initialParams.get('rubrique') || 'all');
    const [activeTag, setActiveTag] = useState(() => initialParams.get('tag') || '');
    const [query, setQuery] = useState('');

    useEffect(() => {
        const p = new URLSearchParams(search);
        if (p.has('rubrique')) setActiveCategory(p.get('rubrique') || 'all');
        if (p.has('tag')) setActiveTag(p.get('tag') || '');
    }, [search]);

    const categories = useMemo(() => {
        const counts = new Map();
        items.forEach((it) => {
            const cat = (it.category || '').trim();
            if (cat) counts.set(cat, (counts.get(cat) || 0) + 1);
        });
        return [...counts.entries()].map(([name, count]) => ({ name, count }));
    }, [items]);

    const filtered = useMemo(() => {
        const q = query.trim().toLowerCase();
        const tagLower = activeTag.trim().toLowerCase();
        return items.filter((it) => {
            if (activeCategory !== 'all' && (it.category || '') !== activeCategory) return false;
            if (tagLower && !(it.tags || []).some((t) => t.toLowerCase() === tagLower)) return false;
            if (q) {
                const hay = `${it.title} ${it.description} ${it.category || ''} ${(it.tags || []).join(' ')}`.toLowerCase();
                if (!hay.includes(q)) return false;
            }
            return true;
        });
    }, [items, activeCategory, activeTag, query]);

    return (
        <>
            <section className="overflow-clip bg-[var(--ds-surface-0)] text-[var(--ds-text-primary)]">
                <div className="mx-auto max-w-6xl px-4 py-12 sm:px-8 sm:py-16">
                    <div className="flex flex-col gap-6 lg:flex-row lg:items-end lg:justify-between">
                        <Reveal immediate className="flex max-w-2xl flex-col gap-4">
                            <BracketBadge>{section.title}</BracketBadge>
                            <h1 className="text-balance font-editorial text-4xl font-normal leading-[1.06] tracking-[-0.015em] sm:text-5xl lg:text-[56px]">
                                {section.hero[0]}{' '}
                                <span className="italic text-[var(--ds-brand)]">{section.hero[1]}</span>
                            </h1>
                            <p className="text-base leading-7 text-[var(--ds-text-secondary)]">{section.lead}</p>
                        </Reveal>

                        <div className="flex flex-wrap items-center gap-2.5 lg:justify-end">
                            <SearchField
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                placeholder="Rechercher une étape, un sujet…"
                                aria-label="Rechercher dans le centre d’aide"
                                className="w-full sm:w-64"
                            />
                            <Button asChild variant="outline" size="sm">
                                <a href="/guides">
                                    <BookOpen className="size-3.5 text-[var(--ds-brand)]" aria-hidden />
                                    Guides & Méthodes
                                </a>
                            </Button>
                        </div>
                    </div>

                    {(categories.length > 0 || activeTag) && (
                        <div className="mt-8 flex flex-wrap items-center gap-2 border-t border-[var(--ds-border-divider)] pt-6 dark:border-white/[0.08]" role="tablist" aria-label="Rubriques du centre d’aide">
                            <button
                                type="button"
                                role="tab"
                                aria-selected={activeCategory === 'all'}
                                onClick={() => setActiveCategory('all')}
                                className={cn(
                                    'inline-flex items-center gap-2 rounded-full border px-3.5 py-1.5 text-xs font-medium transition-colors',
                                    activeCategory === 'all'
                                        ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)] text-white'
                                        : 'border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] text-[var(--ds-text-secondary)] hover:border-[var(--ds-border)] hover:text-[var(--ds-text-primary)]',
                                )}
                            >
                                <span>Toutes les étapes</span>
                                <span className={cn('rounded-full px-1.5 py-0.5 font-mono text-[12px]', activeCategory === 'all' ? 'bg-white/20 text-white' : 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-muted)]')}>
                                    {items.length}
                                </span>
                            </button>
                            {categories.map(({ name, count }) => {
                                const active = activeCategory === name;
                                return (
                                    <button
                                        key={name}
                                        type="button"
                                        role="tab"
                                        aria-selected={active}
                                        onClick={() => setActiveCategory(name)}
                                        className={cn(
                                            'inline-flex items-center gap-2 rounded-full border px-3.5 py-1.5 text-xs font-medium transition-colors',
                                            active
                                                ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)] text-white'
                                                : 'border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] text-[var(--ds-text-secondary)] hover:border-[var(--ds-border)] hover:text-[var(--ds-text-primary)]',
                                        )}
                                    >
                                        <span>{name}</span>
                                        <span className={cn('rounded-full px-1.5 py-0.5 font-mono text-[12px]', active ? 'bg-white/20 text-white' : 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-muted)]')}>
                                            {count}
                                        </span>
                                    </button>
                                );
                            })}
                            {activeTag && (
                                <button
                                    type="button"
                                    onClick={() => setActiveTag('')}
                                    className="inline-flex items-center gap-1.5 rounded-full border border-[var(--ds-brand)]/40 bg-[var(--ds-brand)]/10 px-3 py-1.5 text-xs font-medium text-[var(--ds-brand)]"
                                >
                                    <Tag className="size-3" aria-hidden />
                                    #{activeTag}
                                    <X className="size-3" aria-hidden />
                                </button>
                            )}
                        </div>
                    )}
                </div>
            </section>

            <HatchDivider />

            <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
                <div className={cn(wrap, 'max-w-4xl')}>
                    {filtered.length > 0 ? (
                        <ol className="relative grid gap-4">
                            <span className="absolute bottom-8 left-[27px] top-8 w-px bg-gradient-to-b from-[var(--ds-brand)]/60 via-[var(--ds-border-divider)] to-transparent dark:via-white/[0.1]" aria-hidden />
                            {filtered.map((it) => {
                                const stepIdx = items.findIndex((o) => o.slug === it.slug);
                                return (
                                    <Reveal key={it.slug} delay={Math.min(stepIdx, 6) * 55}>
                                        <li className="relative flex gap-4 sm:gap-5">
                                            <span className="relative z-10 flex size-14 shrink-0 items-center justify-center rounded-2xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] font-mono text-sm font-medium text-[var(--ds-brand)] dark:border-white/[0.1]">
                                                {num(stepIdx >= 0 ? stepIdx : 0)}
                                            </span>
                                            <Link
                                                to={itemPath(section, it)}
                                                className={cn(card, 'group flex flex-1 items-center gap-4 p-5 transition-all duration-200 hover:-translate-y-0.5 hover:border-[var(--ds-brand)]/40 sm:p-6')}
                                            >
                                                {it.cover_image && (
                                                    <img
                                                        src={it.cover_image}
                                                        alt=""
                                                        loading="lazy"
                                                        className="hidden h-16 w-24 shrink-0 rounded-lg border border-[var(--ds-border-divider)] object-cover sm:block"
                                                    />
                                                )}
                                                <span className="grid min-w-0 flex-1 gap-1.5">
                                                    <span className="flex flex-wrap items-center gap-2 font-mono text-[12px] text-[var(--ds-text-muted)]">
                                                        {it.category && <span className="font-medium text-[var(--ds-brand)]">{it.category}</span>}
                                                        {it.reading_time > 0 && (
                                                            <span className="inline-flex items-center gap-1">
                                                                {it.category ? '· ' : ''}
                                                                <Clock className="size-3" aria-hidden />{it.reading_time} min
                                                            </span>
                                                        )}
                                                    </span>
                                                    <span className="text-lg font-semibold tracking-tight text-[var(--ds-text-primary)] transition-colors group-hover:text-[var(--ds-brand)]">
                                                        {it.title}
                                                    </span>
                                                    {it.description && <span className="text-sm leading-6 text-[var(--ds-text-secondary)]">{it.description}</span>}
                                                </span>
                                                <ArrowUpRight className="size-4 shrink-0 text-[var(--ds-text-muted)] transition-all group-hover:-translate-y-0.5 group-hover:translate-x-0.5 group-hover:text-[var(--ds-brand)]" aria-hidden />
                                            </Link>
                                        </li>
                                    </Reveal>
                                );
                            })}
                        </ol>
                    ) : (
                        <EmptyState
                            icon={LifeBuoy}
                            title="Aucun article d’aide trouvé"
                            action={(
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => {
                                        setActiveCategory('all');
                                        setActiveTag('');
                                        setQuery('');
                                    }}
                                >
                                    Réinitialiser les filtres
                                </Button>
                            )}
                        >
                            Essayez un autre mot-clé ou affichez toutes les étapes du parcours.
                        </EmptyState>
                    )}
                </div>
            </section>
        </>
    );
}

/** Complete editorial blog/magazine layout for `/guides` (rubriques, search, tag filter, featured spotlight, RSS). */
function GuidesMagazine({ section, items }) {
    const { search } = useLocation();
    const initialParams = new URLSearchParams(search);
    const [activeCategory, setActiveCategory] = useState(() => initialParams.get('rubrique') || 'all');
    const [activeTag, setActiveTag] = useState(() => initialParams.get('tag') || '');
    const [query, setQuery] = useState('');

    useEffect(() => {
        const p = new URLSearchParams(search);
        if (p.has('rubrique')) setActiveCategory(p.get('rubrique') || 'all');
        if (p.has('tag')) setActiveTag(p.get('tag') || '');
    }, [search]);

    const categories = useMemo(() => {
        const counts = new Map();
        items.forEach((it) => {
            const cat = (it.category || '').trim();
            if (cat) counts.set(cat, (counts.get(cat) || 0) + 1);
        });
        return [...counts.entries()].map(([name, count]) => ({ name, count }));
    }, [items]);

    const filtered = useMemo(() => {
        const q = query.trim().toLowerCase();
        const tagLower = activeTag.trim().toLowerCase();
        return items.filter((it) => {
            if (activeCategory !== 'all' && (it.category || '') !== activeCategory) return false;
            if (tagLower && !(it.tags || []).some((t) => t.toLowerCase() === tagLower)) return false;
            if (q) {
                const hay = `${it.title} ${it.description} ${it.category || ''} ${(it.tags || []).join(' ')} ${it.author_name || ''}`.toLowerCase();
                if (!hay.includes(q)) return false;
            }
            return true;
        });
    }, [items, activeCategory, activeTag, query]);

    const showSpotlight = activeCategory === 'all' && !activeTag && !query.trim() && filtered.length > 0;
    const spotlight = showSpotlight ? (filtered.find((it) => it.featured) || filtered[0]) : null;
    const gridItems = spotlight ? filtered.filter((it) => it.slug !== spotlight.slug) : filtered;

    const copyRssUrl = async () => {
        const rssUrl = `${window.location.origin}/guides/rss.xml`;
        try {
            await navigator.clipboard.writeText(rssUrl);
            toast.success('Adresse du flux RSS copiée.');
        } catch {
            toast.error('Impossible de copier l’adresse RSS.');
        }
    };

    return (
        <>
            {/* Editorial Magazine Hero Header */}
            <section className="overflow-clip bg-[var(--ds-surface-0)] text-[var(--ds-text-primary)]">
                <div className="mx-auto max-w-6xl px-4 py-12 sm:px-8 sm:py-16">
                    <div className="flex flex-col gap-6 lg:flex-row lg:items-end lg:justify-between">
                        <Reveal immediate className="flex max-w-2xl flex-col gap-4">
                            <BracketBadge>{section.title}</BracketBadge>
                            <h1 className="text-balance font-editorial text-4xl font-normal leading-[1.06] tracking-[-0.015em] sm:text-5xl lg:text-[56px]">
                                {section.hero[0]}{' '}
                                <span className="italic text-[var(--ds-brand)]">{section.hero[1]}</span>
                            </h1>
                            <p className="text-base leading-7 text-[var(--ds-text-secondary)]">
                                Méthodes terrain, onboarding logiciel, déploiements ERP, conformité et agents IA : nos guides pratiques pour former vos équipes durablement.
                            </p>
                        </Reveal>

                        <div className="flex flex-wrap items-center gap-2.5 lg:justify-end">
                            <SearchField
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                placeholder="Rechercher un guide, un outil…"
                                aria-label="Rechercher un guide"
                                className="w-full sm:w-64"
                            />
                            <Button asChild variant="outline" size="sm">
                                <a href="/guides/rss.xml" target="_blank" rel="noreferrer">
                                    <Rss className="size-3.5 text-[var(--ds-brand)]" aria-hidden />
                                    Flux RSS
                                </a>
                            </Button>
                        </div>
                    </div>

                    {/* Rubriques Filter Bar */}
                    <div className="mt-8 flex flex-wrap items-center gap-2 border-t border-[var(--ds-border-divider)] pt-6 dark:border-white/[0.08]" role="tablist" aria-label="Rubriques des guides">
                        <button
                            type="button"
                            role="tab"
                            aria-selected={activeCategory === 'all'}
                            onClick={() => setActiveCategory('all')}
                            className={cn(
                                'inline-flex items-center gap-2 rounded-full border px-3.5 py-1.5 text-xs font-medium transition-colors',
                                activeCategory === 'all'
                                    ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)] text-white'
                                    : 'border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] text-[var(--ds-text-secondary)] hover:border-[var(--ds-border)] hover:text-[var(--ds-text-primary)]',
                            )}
                        >
                            <span>Toutes les rubriques</span>
                            <span className={cn('rounded-full px-1.5 py-0.5 font-mono text-[12px]', activeCategory === 'all' ? 'bg-white/20 text-white' : 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-muted)]')}>
                                {items.length}
                            </span>
                        </button>
                        {categories.map(({ name, count }) => {
                            const active = activeCategory === name;
                            return (
                                <button
                                    key={name}
                                    type="button"
                                    role="tab"
                                    aria-selected={active}
                                    onClick={() => setActiveCategory(name)}
                                    className={cn(
                                        'inline-flex items-center gap-2 rounded-full border px-3.5 py-1.5 text-xs font-medium transition-colors',
                                        active
                                            ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)] text-white'
                                            : 'border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] text-[var(--ds-text-secondary)] hover:border-[var(--ds-border)] hover:text-[var(--ds-text-primary)]',
                                    )}
                                >
                                    <span>{name}</span>
                                    <span className={cn('rounded-full px-1.5 py-0.5 font-mono text-[12px]', active ? 'bg-white/20 text-white' : 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-muted)]')}>
                                        {count}
                                    </span>
                                </button>
                            );
                        })}
                        {activeTag && (
                            <button
                                type="button"
                                onClick={() => setActiveTag('')}
                                className="inline-flex items-center gap-1.5 rounded-full border border-[var(--ds-brand)]/40 bg-[var(--ds-brand)]/10 px-3 py-1.5 text-xs font-medium text-[var(--ds-brand)]"
                            >
                                <Tag className="size-3" aria-hidden />
                                #{activeTag}
                                <X className="size-3" aria-hidden />
                            </button>
                        )}
                    </div>
                </div>
            </section>

            <HatchDivider />

            <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
                <div className={cn(wrap, 'grid gap-10')}>
                    {/* Featured "À la une" Split Editorial Hero */}
                    {spotlight && (
                        <Reveal immediate>
                            <DottedFrameCard padding="md" innerClassName="overflow-hidden">
                                <Link
                                    to={itemPath(section, spotlight)}
                                    className="group grid grid-cols-1 lg:grid-cols-12"
                                >
                                    <div className="lg:col-span-7">
                                        <GuideCover article={spotlight} large />
                                    </div>
                                    <div className="flex flex-col justify-between gap-5 p-6 sm:p-8 lg:col-span-5 lg:p-10">
                                        <div className="grid gap-3">
                                            <div className="flex flex-wrap items-center gap-2 font-mono text-[12px] uppercase tracking-wider">
                                                <span className="rounded-full bg-[var(--ds-brand)]/12 px-2.5 py-0.5 font-semibold text-[var(--ds-brand)]">À la une</span>
                                                {spotlight.category && <span className="text-[var(--ds-text-muted)]">· {spotlight.category}</span>}
                                            </div>
                                            <h2 className="font-editorial text-2xl leading-tight text-[var(--ds-text-primary)] transition-colors group-hover:text-[var(--ds-brand)] sm:text-3xl">
                                                {spotlight.title}
                                            </h2>
                                            {spotlight.description && (
                                                <p className="text-sm leading-6 text-[var(--ds-text-secondary)]">{spotlight.description}</p>
                                            )}
                                        </div>

                                        <div className="grid gap-4 border-t border-[var(--ds-border-divider)] pt-4">
                                            <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-[var(--ds-text-muted)]">
                                                <span className="inline-flex items-center gap-2">
                                                    <span className="grid size-6 place-items-center rounded-full bg-[var(--ds-fill-nav-active)] text-[12px] font-semibold text-[var(--ds-text-primary)]">
                                                        {initialsOf(spotlight.author_name || 'Équipe DemoBox')}
                                                    </span>
                                                    <span className="font-medium text-[var(--ds-text-primary)]">{spotlight.author_name || 'Équipe DemoBox'}</span>
                                                </span>
                                                <span className="inline-flex items-center gap-2 font-mono text-[12px]">
                                                    <span>{day(spotlight.date)}</span>
                                                    {spotlight.reading_time > 0 && (
                                                        <>
                                                            <span>·</span>
                                                            <span>{spotlight.reading_time} min</span>
                                                        </>
                                                    )}
                                                </span>
                                            </div>
                                            <span className="inline-flex items-center gap-2 text-sm font-medium text-[var(--ds-brand)]">
                                                Lire le guide
                                                <ArrowRight className="size-4 transition-transform group-hover:translate-x-1" aria-hidden />
                                            </span>
                                        </div>
                                    </div>
                                </Link>
                            </DottedFrameCard>
                        </Reveal>
                    )}

                    {/* Editorial Cards Grid */}
                    {gridItems.length > 0 ? (
                        <div className="grid grid-cols-1 gap-6 md:grid-cols-2 lg:grid-cols-3">
                            {gridItems.map((it, n) => (
                                <Reveal key={it.slug} delay={Math.min(n, 5) * 70} className="h-full">
                                    <Link
                                        to={itemPath(section, it)}
                                        className={cn(card, 'group flex h-full flex-col overflow-hidden transition-all duration-200 hover:-translate-y-0.5 hover:border-[var(--ds-brand)]/40')}
                                    >
                                        <GuideCover article={it} />
                                        <div className="flex flex-1 flex-col gap-3 p-6">
                                            <div className="flex items-center justify-between gap-2 font-mono text-[12px] text-[var(--ds-text-muted)]">
                                                <span className="truncate font-medium text-[var(--ds-brand)]">{it.category || 'Guide'}</span>
                                                {it.reading_time > 0 && (
                                                    <span className="inline-flex shrink-0 items-center gap-1">
                                                        <Clock className="size-3" aria-hidden />{it.reading_time} min
                                                    </span>
                                                )}
                                            </div>
                                            <h2 className="font-editorial text-xl leading-snug text-[var(--ds-text-primary)] transition-colors group-hover:text-[var(--ds-brand)] sm:text-[22px]">
                                                {it.title}
                                            </h2>
                                            {it.description && (
                                                <p className="line-clamp-3 text-sm leading-6 text-[var(--ds-text-secondary)]">{it.description}</p>
                                            )}
                                            {Array.isArray(it.tags) && it.tags.length > 0 && (
                                                <div className="flex flex-wrap gap-1 pt-1">
                                                    {it.tags.slice(0, 3).map((t) => (
                                                        <span key={t} className="rounded-md bg-[var(--ds-fill-ghost-hover)] px-2 py-0.5 text-[12px] text-[var(--ds-text-muted)]">
                                                            #{t}
                                                        </span>
                                                    ))}
                                                </div>
                                            )}
                                            <div className="mt-auto flex items-center justify-between gap-2 border-t border-[var(--ds-border-divider)] pt-4 text-xs text-[var(--ds-text-muted)]">
                                                <span className="truncate font-medium text-[var(--ds-text-secondary)]">{it.author_name || 'Équipe DemoBox'}</span>
                                                <span className="shrink-0 font-mono text-[12px]">{day(it.date)}</span>
                                            </div>
                                        </div>
                                    </Link>
                                </Reveal>
                            ))}
                        </div>
                    ) : !spotlight && (
                        <EmptyState
                            icon={BookOpen}
                            title="Aucun guide ne correspond à votre recherche"
                            action={(
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => {
                                        setActiveCategory('all');
                                        setActiveTag('');
                                        setQuery('');
                                    }}
                                >
                                    Réinitialiser les filtres
                                </Button>
                            )}
                        >
                            Essayez un autre mot-clé ou parcourez toutes les rubriques éditoriales.
                        </EmptyState>
                    )}

                    {/* RSS Subscription Strip */}
                    <div className={cn(card, 'flex flex-col items-start justify-between gap-4 bg-[var(--ds-surface-2)]/50 p-6 sm:flex-row sm:items-center')}>
                        <div className="flex items-start gap-3.5">
                            <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-[var(--ds-brand)]/12 text-[var(--ds-brand)]">
                                <Rss className="size-5" aria-hidden />
                            </span>
                            <div>
                                <p className="text-sm font-semibold text-[var(--ds-text-primary)]">Suivez les nouveaux guides via RSS</p>
                                <p className="text-xs leading-5 text-[var(--ds-text-secondary)]">
                                    Ajoutez notre flux dans Feedly, Inoreader, Slack ou Notion pour recevoir chaque nouveau guide dès sa publication.
                                </p>
                            </div>
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                            <Button type="button" variant="outline" size="sm" onClick={copyRssUrl}>
                                <Copy className="size-3.5" aria-hidden />Copier l’URL RSS
                            </Button>
                            <Button asChild variant="outline" size="sm">
                                <a href="/guides/rss.xml" target="_blank" rel="noreferrer">
                                    <Rss className="size-3.5 text-[var(--ds-brand)]" aria-hidden />Ouvrir le flux
                                </a>
                            </Button>
                        </div>
                    </div>
                </div>
            </section>
        </>
    );
}

/** Editorial Changelog page (`/nouveautes`): search, dynamic release-type filters, RSS feed, cover images, videos & permalinks. */
function ChangelogPage({ section, items }) {
    const [activeCategory, setActiveCategory] = useState('all');
    const [query, setQuery] = useState('');

    const categories = useMemo(() => {
        const counts = new Map();
        items.forEach((it) => {
            const cat = (it.category || '').trim();
            if (cat) counts.set(cat, (counts.get(cat) || 0) + 1);
        });
        return [...counts.entries()].map(([name, count]) => ({ name, count }));
    }, [items]);

    const filtered = useMemo(() => {
        const q = query.trim().toLowerCase();
        return items.filter((it) => {
            if (activeCategory !== 'all' && (it.category || '') !== activeCategory) return false;
            if (q) {
                const hay = `${it.title} ${it.description || ''} ${it.category || ''} ${(it.tags || []).join(' ')} ${it.content || ''}`.toLowerCase();
                if (!hay.includes(q)) return false;
            }
            return true;
        });
    }, [items, activeCategory, query]);

    const copyPermalink = async (slug) => {
        const url = `${window.location.origin}/nouveautes#${slug}`;
        try {
            await navigator.clipboard.writeText(url);
            toast.success('Permalien copié.');
        } catch {
            toast.error('Impossible de copier le lien.');
        }
    };

    return (
        <>
            <section className="overflow-clip bg-[var(--ds-surface-0)] text-[var(--ds-text-primary)]">
                <div className="mx-auto max-w-6xl px-4 py-12 sm:px-8 sm:py-16">
                    <div className="flex flex-col gap-6 lg:flex-row lg:items-end lg:justify-between">
                        <Reveal immediate className="flex max-w-2xl flex-col gap-4">
                            <BracketBadge>{section.title}</BracketBadge>
                            <h1 className="text-balance font-editorial text-4xl font-normal leading-[1.06] tracking-[-0.015em] sm:text-5xl lg:text-[56px]">
                                {section.hero[0]}{' '}
                                <span className="italic text-[var(--ds-brand)]">{section.hero[1]}</span>
                            </h1>
                            <p className="text-base leading-7 text-[var(--ds-text-secondary)]">{section.lead}</p>
                        </Reveal>

                        <div className="flex flex-wrap items-center gap-2.5 lg:justify-end">
                            <SearchField
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                                placeholder="Rechercher une nouveauté…"
                                aria-label="Rechercher dans les nouveautés"
                                className="w-full sm:w-64"
                            />
                            <Button asChild variant="outline" size="sm">
                                <a href="/nouveautes/rss.xml" target="_blank" rel="noreferrer">
                                    <Rss className="size-3.5 text-[var(--ds-brand)]" aria-hidden />
                                    Flux RSS
                                </a>
                            </Button>
                        </div>
                    </div>

                    {categories.length > 0 && (
                        <div className="mt-8 flex flex-wrap items-center gap-2 border-t border-[var(--ds-border-divider)] pt-6 dark:border-white/[0.08]" role="tablist" aria-label="Types de nouveautés">
                            <button
                                type="button"
                                role="tab"
                                aria-selected={activeCategory === 'all'}
                                onClick={() => setActiveCategory('all')}
                                className={cn(
                                    'inline-flex items-center gap-2 rounded-full border px-3.5 py-1.5 text-xs font-medium transition-colors',
                                    activeCategory === 'all'
                                        ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)] text-white'
                                        : 'border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] text-[var(--ds-text-secondary)] hover:border-[var(--ds-border)] hover:text-[var(--ds-text-primary)]',
                                )}
                            >
                                <span>Toutes</span>
                                <span className={cn('rounded-full px-1.5 py-0.5 font-mono text-[12px]', activeCategory === 'all' ? 'bg-white/20 text-white' : 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-muted)]')}>
                                    {items.length}
                                </span>
                            </button>
                            {categories.map(({ name, count }) => {
                                const active = activeCategory === name;
                                return (
                                    <button
                                        key={name}
                                        type="button"
                                        role="tab"
                                        aria-selected={active}
                                        onClick={() => setActiveCategory(name)}
                                        className={cn(
                                            'inline-flex items-center gap-2 rounded-full border px-3.5 py-1.5 text-xs font-medium transition-colors',
                                            active
                                                ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)] text-white'
                                                : 'border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] text-[var(--ds-text-secondary)] hover:border-[var(--ds-border)] hover:text-[var(--ds-text-primary)]',
                                        )}
                                    >
                                        <span>{name}</span>
                                        <span className={cn('rounded-full px-1.5 py-0.5 font-mono text-[12px]', active ? 'bg-white/20 text-white' : 'bg-[var(--ds-fill-nav-active)] text-[var(--ds-text-muted)]')}>
                                            {count}
                                        </span>
                                    </button>
                                );
                            })}
                        </div>
                    )}
                </div>
            </section>

            <HatchDivider />

            <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
                <div className={wrap}>
                    {filtered.length > 0 ? (
                        <ol className="relative grid gap-10">
                            <span className="absolute bottom-0 left-[5px] top-2 w-px bg-[var(--ds-border-divider)] lg:left-[calc(25%+5px)] dark:bg-white/[0.1]" aria-hidden />
                            {filtered.map((it, n) => {
                                const badgeCls = RELEASE_BADGE_STYLES[it.category] || 'border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)] text-[var(--ds-text-secondary)]';
                                return (
                                    <li key={it.slug} id={it.slug} className="relative grid scroll-mt-24 gap-4 pl-8 lg:grid-cols-4 lg:gap-10 lg:pl-0">
                                        <span
                                            className={cn(
                                                'absolute left-0 top-1.5 size-[11px] rounded-full border-2 lg:left-[25%]',
                                                n === 0 || it.featured ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]' : 'border-[var(--ds-text-muted)]/50 bg-[var(--ds-surface-1)]',
                                            )}
                                            aria-hidden
                                        />
                                        <div className="flex flex-wrap items-center gap-2 lg:sticky lg:top-24 lg:flex-col lg:items-end lg:self-start lg:pr-8 lg:text-right">
                                            <span className={cn(mono, n === 0 || it.featured ? 'text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]')}>{day(it.date)}</span>
                                            {it.category && (
                                                <span className={cn('inline-flex items-center rounded-full border px-2.5 py-0.5 text-[12px] font-medium', badgeCls)}>
                                                    {it.category}
                                                </span>
                                            )}
                                            {it.featured && (
                                                <span className="inline-flex items-center gap-1 rounded-full bg-[var(--ds-brand)]/12 px-2.5 py-0.5 text-[12px] font-medium text-[var(--ds-brand)]">
                                                    <Star className="size-3 fill-current" aria-hidden />Version majeure
                                                </span>
                                            )}
                                        </div>
                                        <Reveal className={cn(card, 'flex flex-col gap-5 overflow-hidden p-6 sm:p-8 lg:col-span-3 lg:ml-8')}>
                                            <div className="flex items-start justify-between gap-3">
                                                <div className="grid gap-1.5">
                                                    <h2 className="font-editorial text-2xl leading-tight text-[var(--ds-text-primary)] sm:text-3xl">{it.title}</h2>
                                                    {it.description && <p className="text-sm leading-6 text-[var(--ds-text-secondary)]">{it.description}</p>}
                                                </div>
                                                <Tooltip label="Copier le permalien" side="top">
                                                    <button
                                                        type="button"
                                                        onClick={() => copyPermalink(it.slug)}
                                                        aria-label="Copier le permalien"
                                                        className="grid hit size-8 shrink-0 place-items-center rounded-lg border border-[var(--ds-border-divider)] text-[var(--ds-text-muted)] transition-colors hover:border-[var(--ds-border)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                                                    >
                                                        <Copy className="size-3.5" aria-hidden />
                                                    </button>
                                                </Tooltip>
                                            </div>

                                            {it.cover_image && (
                                                <figure className="overflow-hidden rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]">
                                                    <img
                                                        src={it.cover_image}
                                                        alt={it.cover_alt || it.title}
                                                        loading="lazy"
                                                        className="aspect-video w-full object-cover"
                                                    />
                                                </figure>
                                            )}

                                            <Prose text={it.content} editorial />

                                            {Array.isArray(it.tags) && it.tags.length > 0 && (
                                                <div className="flex flex-wrap gap-1.5 border-t border-[var(--ds-border-divider)] pt-4">
                                                    {it.tags.map((t) => (
                                                        <span key={t} className="rounded-md bg-[var(--ds-fill-ghost-hover)] px-2 py-0.5 text-[12px] text-[var(--ds-text-muted)]">#{t}</span>
                                                    ))}
                                                </div>
                                            )}
                                        </Reveal>
                                    </li>
                                );
                            })}
                        </ol>
                    ) : (
                        <EmptyState
                            icon={Sparkles}
                            title="Aucune nouveauté trouvée"
                            action={(
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => {
                                        setActiveCategory('all');
                                        setQuery('');
                                    }}
                                >
                                    Tout afficher
                                </Button>
                            )}
                        >
                            Essayez un autre mot-clé ou réinitialisez le filtre.
                        </EmptyState>
                    )}
                </div>
            </section>
        </>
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
                        <a href={w.path} className={cn(card, 'group flex h-full gap-5 p-6 transition-all duration-200 hover:-translate-y-0.5 hover:border-[var(--ds-brand)]/40')}>
                            <span className="flex size-16 shrink-0 flex-col items-center justify-center rounded-xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]/60 dark:border-white/[0.1]">
                                {date ? (
                                    <>
                                        <span className="font-editorial text-2xl leading-none text-[var(--ds-text-primary)]">{date.getDate()}</span>
                                        <span className={cn(mono, 'mt-1 text-[var(--ds-brand)]')}>{date.toLocaleDateString(locale(), { month: 'short' })}</span>
                                    </>
                                ) : <Radio className="size-5 text-[var(--ds-brand)]" aria-hidden />}
                            </span>
                            <span className="grid flex-1 content-start gap-1.5">
                                <span className={cn(mono, 'text-[var(--ds-text-muted)]')}>{date ? sessionTime(w.next_starts_at) : __('On demand, at any time')}</span>
                                <span className="text-lg font-semibold tracking-tight text-[var(--ds-text-primary)]">{w.title}</span>
                                {w.subtitle && <span className="text-sm leading-6 text-[var(--ds-text-secondary)]">{w.subtitle}</span>}
                                <span className="text-xs text-[var(--ds-text-muted)]">{__('Hosted by %s', w.agent_name)} · {__('%d min', w.duration_min)}</span>
                            </span>
                            <ArrowUpRight className="size-4 shrink-0 text-[var(--ds-text-muted)] transition-all group-hover:-translate-y-0.5 group-hover:translate-x-0.5 group-hover:text-[var(--ds-brand)]" aria-hidden />
                        </a>
                    </Reveal>
                );
            })}
        </div>
    );
}

/** The list of a section: each document type uses its own tailored editorial layout. */
function List({ section, items, cta }) {
    if (section.key === 'guides') {
        return <GuidesMagazine section={section} items={items} />;
    }
    if (section.key === 'aide') {
        return <HelpCentrePage section={section} items={items} />;
    }
    if (section.key === 'nouveautes') {
        return <ChangelogPage section={section} items={items} />;
    }
    const body = <WebinarGrid items={items} />;
    return (
        <>
            <section className="overflow-clip bg-[var(--ds-surface-0)] text-[var(--ds-text-primary)]">
                <div className="mx-auto grid max-w-6xl items-center gap-12 px-4 py-14 sm:px-8 sm:py-20 lg:grid-cols-12">
                    <Reveal className="flex flex-col gap-6 lg:col-span-6">
                        <BracketBadge>{section.title}</BracketBadge>
                        <h1 className="text-balance font-editorial text-4xl font-normal leading-[1.06] tracking-[-0.015em] sm:text-5xl lg:text-[56px]">
                            {section.hero[0]}{' '}
                            <span className="italic text-[var(--ds-brand)]">{section.hero[1]}</span>
                        </h1>
                        <p className="text-base leading-7 text-[var(--ds-text-secondary)]">{section.lead}</p>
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
                    <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
                        <div className={cn(wrap, section.key === 'aide' && 'max-w-4xl')}>{body}</div>
                    </section>
                </>
            )}
            {items.length === 0 && section.key !== 'webinaires' && (
                <section className="bg-[var(--ds-surface-1)]"><p className={cn(wrap, 'text-sm text-[var(--ds-text-secondary)]')}>{__('Nothing here yet.')}</p></section>
            )}
        </>
    );
}

/** Editorial blog article view for `/guides/:slug`: progress bar, breadcrumbs, author, cover, sticky TOC, sharing, RSS & related guides. */
function GuideArticle({ section, article, items }) {
    const headings = useMemo(() => extractMarkdownHeadings(article.content || ''), [article.content]);
    const at = items.findIndex((i) => i.slug === article.slug);
    const prev = at > 0 ? items[at - 1] : null;
    const next = at >= 0 && at < items.length - 1 ? items[at + 1] : null;

    const related = useMemo(() => {
        const myTags = new Set((article.tags || []).map((t) => t.toLowerCase()));
        return items
            .filter((it) => it.slug !== article.slug)
            .map((it) => {
                let score = 0;
                if (article.category && it.category === article.category) score += 3;
                for (const t of (it.tags || [])) {
                    if (myTags.has(t.toLowerCase())) score += 1;
                }
                return { it, score };
            })
            .sort((a, b) => b.score - a.score)
            .slice(0, 3)
            .map((x) => x.it);
    }, [items, article.slug, article.category, article.tags]);

    const authorName = article.author_name || 'Équipe DemoBox';
    const authorRole = article.author_role || 'Rédaction & Pédagogie';

    return (
        <>
            <ReadingProgressBar />

            <section className="bg-[var(--ds-surface-0)] text-[var(--ds-text-primary)]">
                <div className="mx-auto flex max-w-6xl flex-col gap-6 px-4 py-10 sm:px-8 sm:py-14">
                    {/* Breadcrumbs */}
                    <nav aria-label="Fil d’Ariane" className="flex flex-wrap items-center gap-1.5 text-xs text-[var(--ds-text-muted)]">
                        <Link to="/" className="transition-colors hover:text-[var(--ds-text-primary)]">Accueil</Link>
                        <ChevronRight className="size-3.5" aria-hidden />
                        <Link to="/guides" className="transition-colors hover:text-[var(--ds-text-primary)]">{section.title}</Link>
                        {article.category && (
                            <>
                                <ChevronRight className="size-3.5" aria-hidden />
                                <Link
                                    to={`/guides?rubrique=${encodeURIComponent(article.category)}`}
                                    className="font-medium text-[var(--ds-brand)] hover:underline"
                                >
                                    {article.category}
                                </Link>
                            </>
                        )}
                    </nav>

                    {/* Meta row */}
                    <div className="flex flex-wrap items-center gap-2.5 font-mono text-xs text-[var(--ds-text-muted)]">
                        {article.category && (
                            <Link
                                to={`/guides?rubrique=${encodeURIComponent(article.category)}`}
                                className="rounded-full bg-[var(--ds-brand)]/12 px-3 py-0.5 font-medium text-[var(--ds-brand)] transition-colors hover:bg-[var(--ds-brand)]/20"
                            >
                                {article.category}
                            </Link>
                        )}
                        {article.date && <span>{day(article.date)}</span>}
                        {article.reading_time > 0 && (
                            <span className="inline-flex items-center gap-1.5">
                                <Clock className="size-3.5 shrink-0" aria-hidden /> {article.reading_time} min de lecture
                            </span>
                        )}
                    </div>

                    <h1 className="max-w-4xl text-balance font-editorial text-3xl font-normal leading-[1.08] tracking-[-0.015em] sm:text-5xl sm:leading-[1.06] lg:text-[54px]">
                        {article.title}
                    </h1>
                    {article.description && (
                        <p className="max-w-3xl text-base leading-7 text-[var(--ds-text-secondary)] sm:text-lg">{article.description}</p>
                    )}

                    {/* Author & Share bar */}
                    <div className="flex flex-wrap items-center justify-between gap-4 border-t border-[var(--ds-border-divider)] pt-5 dark:border-white/[0.08]">
                        <div className="flex items-center gap-3">
                            <span className="grid size-10 place-items-center rounded-full bg-[var(--ds-brand)]/12 font-semibold text-sm text-[var(--ds-brand)]">
                                {initialsOf(authorName)}
                            </span>
                            <div>
                                <p className="text-sm font-semibold text-[var(--ds-text-primary)]">{authorName}</p>
                                <p className="text-xs text-[var(--ds-text-muted)]">{authorRole}</p>
                            </div>
                        </div>
                        <ShareBar title={article.title} />
                    </div>

                    {/* Full-width 16:9 Cover Image when configured */}
                    {article.cover_image && (
                        <figure className="mt-2 overflow-hidden rounded-2xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]">
                            <img
                                src={article.cover_image}
                                alt={article.cover_alt || article.title}
                                className="aspect-video w-full object-cover"
                            />
                            {article.cover_alt && (
                                <figcaption className="border-t border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-4 py-2.5 text-center text-xs text-[var(--ds-text-muted)]">
                                    {article.cover_alt}
                                </figcaption>
                            )}
                        </figure>
                    )}
                </div>
            </section>

            <HatchDivider />

            <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
                <div className={cn(wrap, 'grid gap-10 lg:grid-cols-12')}>
                    {/* Main Editorial Body */}
                    <article className="flex min-w-0 flex-col gap-6 lg:col-span-8">
                        <div className={cn(card, 'p-6 sm:p-10')}>
                            <Prose text={article.content} editorial />

                            {/* Tags */}
                            {Array.isArray(article.tags) && article.tags.length > 0 && (
                                <div className="mt-10 flex flex-wrap items-center gap-2 border-t border-[var(--ds-border-divider)] pt-6">
                                    <span className="mr-1 inline-flex items-center gap-1 text-xs font-medium text-[var(--ds-text-muted)]">
                                        <Tag className="size-3.5" aria-hidden />Tags :
                                    </span>
                                    {article.tags.map((tag) => (
                                        <Link
                                            key={tag}
                                            to={`/guides?tag=${encodeURIComponent(tag)}`}
                                            className="rounded-full border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/60 px-3 py-1 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors hover:border-[var(--ds-brand)]/40 hover:text-[var(--ds-brand)]"
                                        >
                                            #{tag}
                                        </Link>
                                    ))}
                                </div>
                            )}
                        </div>

                        {/* Bottom Share & Author Callout */}
                        <div className={cn(card, 'flex flex-col justify-between gap-4 bg-[var(--ds-surface-2)]/45 p-6 sm:flex-row sm:items-center')}>
                            <div className="flex items-center gap-3">
                                <span className="grid size-10 shrink-0 place-items-center rounded-xl bg-[var(--ds-brand)]/12 text-[var(--ds-brand)]">
                                    <Share2 className="size-4" aria-hidden />
                                </span>
                                <div>
                                    <p className="text-sm font-semibold text-[var(--ds-text-primary)]">Cet article vous a été utile ?</p>
                                    <p className="text-xs text-[var(--ds-text-secondary)]">Partagez-le à votre équipe ou suivez nos prochains guides.</p>
                                </div>
                            </div>
                            <ShareBar title={article.title} compact />
                        </div>

                        {/* Prev / Next navigation */}
                        {(prev || next) && (
                            <nav className="grid gap-3 sm:grid-cols-2" aria-label={section.title}>
                                {prev ? (
                                    <Link to={itemPath(section, prev)} className={cn(card, 'group flex flex-col gap-1 p-5 transition-colors hover:border-[var(--ds-brand)]/40')}>
                                        <span className={cn(mono, 'inline-flex items-center gap-1.5 text-[var(--ds-text-muted)]')}><ArrowLeft className="size-3" aria-hidden />Guide précédent</span>
                                        <span className="text-sm font-semibold text-[var(--ds-text-primary)]">{prev.title}</span>
                                    </Link>
                                ) : <span className="hidden sm:block" />}
                                {next && (
                                    <Link to={itemPath(section, next)} className={cn(card, 'group flex flex-col items-end gap-1 p-5 text-right transition-colors hover:border-[var(--ds-brand)]/40')}>
                                        <span className={cn(mono, 'inline-flex items-center gap-1.5 text-[var(--ds-brand)]')}>Guide suivant<ArrowRight className="size-3" aria-hidden /></span>
                                        <span className="text-sm font-semibold text-[var(--ds-text-primary)]">{next.title}</span>
                                    </Link>
                                )}
                            </nav>
                        )}
                    </article>

                    {/* Sticky Editorial Sidebar: Sommaire + RSS */}
                    <aside className="lg:col-span-4">
                        <div className="grid gap-5 lg:sticky lg:top-24">
                            <TableOfContents headings={headings} />

                            <div className={cn(card, 'grid gap-3 p-5')}>
                                <div className="flex items-center gap-2 text-sm font-semibold text-[var(--ds-text-primary)]">
                                    <Rss className="size-4 text-[var(--ds-brand)]" aria-hidden />
                                    Flux RSS des guides
                                </div>
                                <p className="text-xs leading-5 text-[var(--ds-text-secondary)]">
                                    Recevez nos nouveaux guides formation, ERP et IA directement dans votre lecteur RSS ou Slack.
                                </p>
                                <Button asChild variant="outline" size="sm" className="w-full">
                                    <a href="/guides/rss.xml" target="_blank" rel="noreferrer">
                                        <Rss className="size-3.5 text-[var(--ds-brand)]" aria-hidden />S’abonner au flux RSS
                                    </a>
                                </Button>
                            </div>
                        </div>
                    </aside>
                </div>
            </section>

            {/* Related Guides ("Autres guides à lire") */}
            {related.length > 0 && (
                <>
                    <HatchDivider />
                    <section className="bg-[var(--ds-surface-0)] text-[var(--ds-text-primary)]">
                        <div className={cn(wrap, 'grid gap-6')}>
                            <div className="flex flex-wrap items-end justify-between gap-4">
                                <div>
                                    <span className={cn(mono, 'text-[var(--ds-brand)]')}>Pour aller plus loin</span>
                                    <h2 className="mt-1 font-editorial text-3xl font-normal text-[var(--ds-text-primary)]">Autres guides à lire</h2>
                                </div>
                                <Link to="/guides" className={cn(badgeLink, 'text-sm')}>
                                    Tous les guides<ArrowRight className="size-4" aria-hidden />
                                </Link>
                            </div>

                            <div className="grid grid-cols-1 gap-6 md:grid-cols-3">
                                {related.map((it) => (
                                    <Link
                                        key={it.slug}
                                        to={itemPath(section, it)}
                                        className={cn(card, 'group flex h-full flex-col overflow-hidden transition-all duration-200 hover:-translate-y-0.5 hover:border-[var(--ds-brand)]/40')}
                                    >
                                        <GuideCover article={it} />
                                        <div className="flex flex-1 flex-col gap-2.5 p-5">
                                            <div className="flex items-center justify-between gap-2 font-mono text-[12px] text-[var(--ds-text-muted)]">
                                                <span className="truncate text-[var(--ds-brand)]">{it.category || 'Guide'}</span>
                                                {it.reading_time > 0 && <span>{it.reading_time} min</span>}
                                            </div>
                                            <h3 className="font-editorial text-xl leading-snug text-[var(--ds-text-primary)] transition-colors group-hover:text-[var(--ds-brand)]">
                                                {it.title}
                                            </h3>
                                            {it.description && (
                                                <p className="line-clamp-2 text-xs leading-5 text-[var(--ds-text-secondary)]">{it.description}</p>
                                            )}
                                        </div>
                                    </Link>
                                ))}
                            </div>
                        </div>
                    </section>
                </>
            )}
        </>
    );
}

/** Editorial Help Centre article (`/aide/:slug`): progress bar, breadcrumbs, step pill, share, TOC + full step path. */
function HelpArticle({ section, article, items }) {
    const headings = useMemo(() => extractMarkdownHeadings(article.content || ''), [article.content]);
    const at = items.findIndex((i) => i.slug === article.slug);
    const prev = at > 0 ? items[at - 1] : null;
    const next = at >= 0 && at < items.length - 1 ? items[at + 1] : null;

    return (
        <>
            <ReadingProgressBar />

            <section className="bg-[var(--ds-surface-0)] text-[var(--ds-text-primary)]">
                <div className="mx-auto flex max-w-6xl flex-col gap-6 px-4 py-10 sm:px-8 sm:py-14">
                    <nav aria-label="Fil d’Ariane" className="flex flex-wrap items-center gap-1.5 text-xs text-[var(--ds-text-muted)]">
                        <Link to="/" className="transition-colors hover:text-[var(--ds-text-primary)]">Accueil</Link>
                        <ChevronRight className="size-3.5" aria-hidden />
                        <Link to="/aide" className="transition-colors hover:text-[var(--ds-text-primary)]">{section.title}</Link>
                        {article.category && (
                            <>
                                <ChevronRight className="size-3.5" aria-hidden />
                                <Link
                                    to={`/aide?rubrique=${encodeURIComponent(article.category)}`}
                                    className="font-medium text-[var(--ds-brand)] hover:underline"
                                >
                                    {article.category}
                                </Link>
                            </>
                        )}
                    </nav>

                    <div className="flex flex-wrap items-center gap-2.5 font-mono text-xs text-[var(--ds-text-muted)]">
                        {at >= 0 && (
                            <span className="rounded-full bg-[var(--ds-brand)]/12 px-3 py-0.5 font-medium text-[var(--ds-brand)]">
                                {__('Step %d of %d', at + 1, items.length)}
                            </span>
                        )}
                        {article.category && <span>{article.category}</span>}
                        {article.reading_time > 0 && (
                            <span className="inline-flex items-center gap-1.5">
                                <Clock className="size-3.5 shrink-0" aria-hidden /> {article.reading_time} min de lecture
                            </span>
                        )}
                    </div>

                    <h1 className="max-w-4xl text-balance font-editorial text-3xl font-normal leading-[1.08] tracking-[-0.015em] sm:text-5xl sm:leading-[1.06] lg:text-[54px]">
                        {article.title}
                    </h1>
                    {article.description && (
                        <p className="max-w-3xl text-base leading-7 text-[var(--ds-text-secondary)] sm:text-lg">{article.description}</p>
                    )}

                    <div className="flex flex-wrap items-center justify-between gap-4 border-t border-[var(--ds-border-divider)] pt-5 dark:border-white/[0.08]">
                        <span className="text-xs text-[var(--ds-text-muted)]">
                            {article.date ? `Mis à jour le ${day(article.date)}` : 'Documentation DemoBox'}
                        </span>
                        <ShareBar title={article.title} compact />
                    </div>

                    {article.cover_image && (
                        <figure className="mt-2 overflow-hidden rounded-2xl border border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]">
                            <img
                                src={article.cover_image}
                                alt={article.cover_alt || article.title}
                                className="aspect-video w-full object-cover"
                            />
                            {article.cover_alt && (
                                <figcaption className="border-t border-[var(--ds-border-divider)] bg-[var(--ds-surface-1)] px-4 py-2.5 text-center text-xs text-[var(--ds-text-muted)]">
                                    {article.cover_alt}
                                </figcaption>
                            )}
                        </figure>
                    )}
                </div>
            </section>

            <HatchDivider />

            <section className="bg-[var(--ds-surface-1)] text-[var(--ds-text-primary)]">
                <div className={cn(wrap, 'grid gap-10 lg:grid-cols-12')}>
                    <article className="flex min-w-0 flex-col gap-6 lg:col-span-8">
                        <div className={cn(card, 'p-6 sm:p-10')}>
                            <Prose text={article.content} editorial />

                            {Array.isArray(article.tags) && article.tags.length > 0 && (
                                <div className="mt-10 flex flex-wrap items-center gap-2 border-t border-[var(--ds-border-divider)] pt-6">
                                    <span className="mr-1 inline-flex items-center gap-1 text-xs font-medium text-[var(--ds-text-muted)]">
                                        <Tag className="size-3.5" aria-hidden />Tags :
                                    </span>
                                    {article.tags.map((tag) => (
                                        <Link
                                            key={tag}
                                            to={`/aide?tag=${encodeURIComponent(tag)}`}
                                            className="rounded-full border border-[var(--ds-border-divider)] bg-[var(--ds-fill-ghost-hover)]/60 px-3 py-1 text-xs font-medium text-[var(--ds-text-secondary)] transition-colors hover:border-[var(--ds-brand)]/40 hover:text-[var(--ds-brand)]"
                                        >
                                            #{tag}
                                        </Link>
                                    ))}
                                </div>
                            )}
                        </div>

                        {(prev || next) && (
                            <nav className="grid gap-3 sm:grid-cols-2" aria-label={section.title}>
                                {prev ? (
                                    <Link to={itemPath(section, prev)} className={cn(card, 'group flex flex-col gap-1 p-5 transition-colors hover:border-[var(--ds-brand)]/40')}>
                                        <span className={cn(mono, 'inline-flex items-center gap-1.5 text-[var(--ds-text-muted)]')}><ArrowLeft className="size-3" aria-hidden />{__('Previous step')}</span>
                                        <span className="text-sm font-semibold text-[var(--ds-text-primary)]">{prev.title}</span>
                                    </Link>
                                ) : <span className="hidden sm:block" />}
                                {next && (
                                    <Link to={itemPath(section, next)} className={cn(card, 'group flex flex-col items-end gap-1 p-5 text-right transition-colors hover:border-[var(--ds-brand)]/40')}>
                                        <span className={cn(mono, 'inline-flex items-center gap-1.5 text-[var(--ds-brand)]')}>{__('Next step')}<ArrowRight className="size-3" aria-hidden /></span>
                                        <span className="text-sm font-semibold text-[var(--ds-text-primary)]">{next.title}</span>
                                    </Link>
                                )}
                            </nav>
                        )}
                    </article>

                    <aside className="lg:col-span-4">
                        <div className="grid gap-5 lg:sticky lg:top-24">
                            <TableOfContents headings={headings} />

                            {items.length > 1 && (
                                <div className={cn(card, 'overflow-hidden')}>
                                    <p className={cn(mono, 'border-b border-[var(--ds-border-divider)] bg-[var(--ds-surface-2)]/60 px-5 py-3 text-[var(--ds-text-muted)] dark:border-white/[0.08]')}>{__('In this section')}</p>
                                    <ol className="py-2">
                                        {items.map((o, n) => {
                                            const current = o.slug === article.slug;
                                            return (
                                                <li key={o.slug}>
                                                    <Link
                                                        to={itemPath(section, o)}
                                                        aria-current={current ? 'page' : undefined}
                                                        className={cn('flex items-start gap-3 border-l-2 px-5 py-2.5 text-sm transition-colors', current ? 'border-[var(--ds-brand)] bg-[var(--ds-brand)]/[0.06] font-medium text-[var(--ds-text-primary)]' : 'border-transparent text-[var(--ds-text-secondary)] hover:bg-[var(--ds-surface-2)]/50 hover:text-[var(--ds-text-primary)]')}
                                                    >
                                                        <span className={cn('font-mono text-xs leading-5', current ? 'text-[var(--ds-brand)]' : 'text-[var(--ds-text-muted)]')}>{num(n)}</span>
                                                        <span>{o.title}</span>
                                                    </Link>
                                                </li>
                                            );
                                        })}
                                    </ol>
                                </div>
                            )}
                        </div>
                    </aside>
                </div>
            </section>
        </>
    );
}

/** A help article or a guide: each section uses its tailored editorial article experience. */
function Article({ section, article, items }) {
    if (section.key === 'guides') {
        return <GuideArticle section={section} article={article} items={items} />;
    }
    return <HelpArticle section={section} article={article} items={items} />;
}

const resourceCache = new Map();

function resourceCacheKey(section, slug) {
    return `${section || ''}:${slug || ''}`;
}

if (boot.resource_page?.section) {
    resourceCache.set(
        resourceCacheKey(boot.resource_page.section, boot.resource_page.article?.slug || ''),
        boot.resource_page,
    );
}

/**
 * « Resources »: the help centre, the guides, what's new and webinars.
 * Uses SSR `boot.resource_page` immediately on initial document load (0 extra requests),
 * and fetches `/api/public/resources` with an in-memory cache on client-side SPA navigation.
 */
export function ResourcesPage() {
    const cta = landingCta();
    const { pathname } = useLocation();
    const { slug = '' } = useParams();
    const sectionKey = pathname.replace(/^\/+/, '').split('/')[0] || boot.resource_page?.section || '';
    const cacheKey = resourceCacheKey(sectionKey, slug);
    const [data, setData] = useState(() => resourceCache.get(cacheKey) || null);
    const [loading, setLoading] = useState(() => !resourceCache.has(cacheKey));

    useEffect(() => {
        const cached = resourceCache.get(cacheKey);
        if (cached) {
            setData(cached);
            setLoading(false);
            return undefined;
        }
        let alive = true;
        setLoading(true);
        const qs = new URLSearchParams({ section: sectionKey });
        if (slug) qs.set('slug', slug);
        api('GET', `/api/public/resources?${qs.toString()}`)
            .then((res) => {
                if (!alive) return;
                resourceCache.set(cacheKey, res);
                setData(res);
                setLoading(false);
            })
            .catch(() => {
                if (!alive) return;
                setData({ section: sectionKey, items: [], article: null, missing: true });
                setLoading(false);
            });
        return () => { alive = false; };
    }, [cacheKey, sectionKey, slug]);

    const section = resourceSections().find((s) => s.key === (data?.section || sectionKey));
    useEffect(() => {
        if (section) document.title = `${data?.article?.title ?? section.title} · DemoBox`;
    }, [data, section]);

    return (
        <PublicFrame fullBleed showBasket={false} signOutRedirect="/" footer={<LandingFooter />} {...landingFrame(cta)}>
            {loading && !data ? (
                <section className={cn(wrap, 'max-w-4xl')}>
                    <Loading rows={6} />
                </section>
            ) : !section || !data || data.missing ? (
                <section className={wrap}>
                    <EmptyState title={__('Page not found')} action={<Button asChild><Link to="/aide">{__('Help centre')}</Link></Button>}>
                        {__('The page you are looking for does not exist.')}
                    </EmptyState>
                </section>
            ) : data.article
                ? <Article section={section} article={data.article} items={data.items} />
                : <List section={section} items={data.items} cta={cta} />}
            <HatchDivider />
            <section className="bg-[var(--ds-surface-2)]/45 text-[var(--ds-text-primary)]">
                <div className="mx-auto max-w-6xl px-4 py-16 sm:px-8 sm:py-24">
                    <Reveal>
                        <DottedFrameCard
                            padding="md"
                            innerClassName="flex flex-col gap-8 p-7 sm:flex-row sm:items-center sm:justify-between sm:p-11"
                        >
                            <div className="grid max-w-xl gap-3">
                                <BracketBadge>{__('Contact')}</BracketBadge>
                                <h2 className="font-editorial text-3xl font-medium leading-[1.12] tracking-[-0.02em] text-[var(--ds-text-primary)] sm:text-4xl">
                                    {__('Still a question?')}{' '}
                                    <span className="text-[var(--ds-brand)]">{__('We answer you.')}</span>
                                </h2>
                            </div>
                            <div className="flex flex-wrap items-center gap-3">
                                <BracketAction href="/contact">{__('Write to us')}</BracketAction>
                                <CtaButton cta={cta} />
                            </div>
                        </DottedFrameCard>
                    </Reveal>
                </div>
            </section>
        </PublicFrame>
    );
}
