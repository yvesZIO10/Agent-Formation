import { Link } from 'react-router-dom';
import { ArrowUpRight, GraduationCap, Star } from 'lucide-react';
import { cn } from '../lib';
import { Tooltip } from './tooltip';

const formatRating = (n) => new Intl.NumberFormat(
    typeof document !== 'undefined' ? document.documentElement.lang : 'fr-FR',
    { minimumFractionDigits: 1, maximumFractionDigits: 1 },
).format(n);

/**
 * Unified architectural card primitive for courses, paths, assignments, and marketplace listings.
 * Aligned to the Firecrawl / Hyper / Converse visual DNA:
 *  - Crisp 1px hairline border (`rounded-2xl border-stroke bg-surface`) with surgical Flame Orange
 *    corner brackets revealing on hover.
 *  - Full-bleed 16:9 cover separated by a clean 1px horizontal rail (no double-nested boxes).
 *  - Monospace uppercase telemetry tags (`CourseCardPill`) and hairline-divided metadata strip.
 *  - Edge-to-edge architectural footer bar with tabular price & crisp Flame Orange hover CTA.
 */
export function CourseCardShell({
    to,
    title,
    subtitle = null,
    posterUrl = null,
    fallbackIcon: FallbackIcon = GraduationCap,
    rating = null,
    topLeft = null,
    topRight = null,
    notice = null,
    progress = null,
    stats = [],
    ctaLabel,
    ctaMeta = null,
    ctaIcon: CtaIcon = ArrowUpRight,
    actions = null,
    muted = false,
    className,
    ...props
}) {
    const visibleStats = stats.filter(Boolean).slice(0, 3);
    const pct = progress && progress.total > 0
        ? Math.min(100, Math.round((100 * progress.done) / progress.total))
        : 0;

    return (
        <div
            className={cn(
                'course-card group/card relative flex h-full min-w-0 flex-col overflow-hidden rounded-2xl border border-stroke bg-surface text-left',
                'transition-[transform,border-color,box-shadow] duration-200 ease-[cubic-bezier(0.22,1,0.36,1)]',
                'hover:-translate-y-0.5 hover:border-label-1/30 hover:shadow-[0_18px_40px_-22px_rgba(17,17,17,0.22)] dark:hover:border-white/25 dark:hover:shadow-[0_18px_40px_-22px_rgba(0,0,0,0.75)]',
                'focus-within:outline-none focus-within:ring-2 focus-within:ring-primary focus-within:ring-offset-2 focus-within:ring-offset-background',
                muted && 'opacity-90',
                className,
            )}
            {...props}
        >
            {/* Subtle Converse/Firecrawl top accent filament revealing on hover */}
            <span
                aria-hidden="true"
                className="pointer-events-none absolute inset-x-0 top-0 z-20 h-[2px] bg-gradient-to-r from-transparent via-primary to-transparent opacity-0 transition-opacity duration-200 group-hover/card:opacity-100"
            />

            {/* Full-bleed 16:9 architectural cover separated by a crisp 1px rail */}
            <div className="relative aspect-video w-full overflow-hidden border-b border-hairline bg-ground">
                {posterUrl ? (
                    <img
                        src={posterUrl}
                        alt=""
                        loading="lazy"
                        className="size-full object-cover transition-transform duration-500 ease-[cubic-bezier(0.22,1,0.36,1)] group-hover/card:scale-[1.03]"
                    />
                ) : (
                    <div className="landing-hatch grid size-full place-items-center bg-ground">
                        <span className="relative grid size-12 place-items-center border border-stroke bg-surface text-primary transition-transform duration-300 group-hover/card:scale-105">
                            <span aria-hidden="true" className="pointer-events-none absolute left-0 top-0 size-1.5 border-l border-t border-primary" />
                            <span aria-hidden="true" className="pointer-events-none absolute right-0 top-0 size-1.5 border-r border-t border-primary" />
                            <span aria-hidden="true" className="pointer-events-none absolute bottom-0 left-0 size-1.5 border-b border-l border-primary" />
                            <span aria-hidden="true" className="pointer-events-none absolute bottom-0 right-0 size-1.5 border-b border-r border-primary" />
                            <FallbackIcon className="size-5" aria-hidden />
                        </span>
                    </div>
                )}

                {/* Subtle contrast hairline polish over bottom edge of cover */}
                <span
                    aria-hidden="true"
                    className="pointer-events-none absolute inset-x-0 bottom-0 h-8 bg-gradient-to-t from-black/[0.04] to-transparent dark:from-black/15"
                />

                {/* Top-left architectural telemetry tags */}
                {(rating || topLeft) && (
                    <div className="pointer-events-none absolute left-3 top-3 flex max-w-[calc(100%-1.5rem)] flex-wrap items-center gap-1.5">
                        {rating && (
                            <span
                                data-testid="rating"
                                className="inline-flex items-center gap-1 rounded-[4px] border border-stroke bg-surface/95 px-2 py-0.5 font-mono text-[10px] font-semibold tabular-nums text-label-1 backdrop-blur-md"
                            >
                                <Star className="size-3 fill-primary text-primary" aria-hidden />
                                <span>{formatRating(rating.average)}</span>
                                {rating.count > 0 && <span className="font-normal text-label-3">({rating.count})</span>}
                            </span>
                        )}
                        {topLeft}
                    </div>
                )}

                {/* Top-right architectural tag */}
                {topRight && (
                    <div className="pointer-events-none absolute right-3 top-3 flex items-center gap-1.5">
                        {topRight}
                    </div>
                )}
            </div>

            {/* Card body: crisp typography, company attribution, progress & monospace telemetry */}
            <div className="flex min-w-0 flex-1 flex-col gap-2.5 p-5">
                <div className="min-w-0 space-y-1.5">
                    <h3 className="line-clamp-2 break-words font-sans text-base font-semibold leading-snug tracking-[-0.02em] text-label-1 transition-colors duration-150 group-hover/card:text-primary">
                        <Link to={to} className="after:absolute after:inset-0 focus-visible:outline-none">
                            {title}
                        </Link>
                    </h3>

                    {subtitle && (
                        <p className="line-clamp-2 break-words text-xs leading-5 text-label-2">
                            {subtitle}
                        </p>
                    )}
                </div>

                {notice && (
                    <div className="flex min-w-0 max-w-full flex-wrap items-center gap-1.5">
                        {notice}
                    </div>
                )}

                {progress && (
                    <div className="grid gap-1.5 pt-1">
                        <div className="h-1 overflow-hidden bg-fill-2">
                            <span
                                className="block h-full bg-primary transition-all duration-500 ease-[cubic-bezier(0.22,1,0.36,1)]"
                                style={{ width: `${pct}%` }}
                            />
                        </div>
                        <div className="flex items-center justify-between gap-2 font-mono text-[10.5px] uppercase tracking-[0.04em] text-label-3">
                            <span className="truncate">{progress.label}</span>
                            <span className="shrink-0 font-semibold tabular-nums text-label-1">{pct}%</span>
                        </div>
                    </div>
                )}

                {/* Hairline-divided monospace metadata strip */}
                {visibleStats.length > 0 && (
                    <div className="mt-auto pt-3">
                        <div className="flex items-center divide-x divide-hairline border-t border-hairline pt-3 font-mono text-[11px] text-label-2">
                            {visibleStats.map((stat, idx) => {
                                const Icon = stat.icon;
                                const cell = (
                                    <span
                                        className={cn(
                                            'flex min-w-0 items-center gap-1.5',
                                            idx === 0 ? 'pr-2.5' : idx === visibleStats.length - 1 ? 'pl-2.5' : 'px-2.5',
                                            stat.grow && 'flex-1',
                                        )}
                                    >
                                        {Icon && (
                                            <Icon
                                                className="size-3.5 shrink-0 text-label-3 transition-colors duration-150 group-hover/card:text-primary"
                                                aria-hidden
                                            />
                                        )}
                                        <span className="truncate tabular-nums">{stat.label}</span>
                                    </span>
                                );
                                return stat.tooltip ? (
                                    <Tooltip key={stat.key || idx} label={stat.tooltip} side="top">
                                        {cell}
                                    </Tooltip>
                                ) : (
                                    <span key={stat.key || idx} className="contents">
                                        {cell}
                                    </span>
                                );
                            })}
                        </div>
                    </div>
                )}
            </div>

            {/* Edge-to-edge architectural footer bar */}
            <div className="flex items-center justify-between gap-3 border-t border-hairline bg-ground/70 px-5 py-3.5 transition-colors duration-200 group-hover/card:bg-ground">
                <div className="min-w-0">
                    {ctaMeta ? (
                        <span className="block truncate font-mono text-sm font-semibold tabular-nums tracking-tight text-label-1">
                            {ctaMeta}
                        </span>
                    ) : (
                        <span className="block truncate font-mono text-[11px] uppercase tracking-[0.08em] text-label-2">
                            {ctaLabel}
                        </span>
                    )}
                </div>

                <div className="flex shrink-0 items-center gap-1.5">
                    {actions && (
                        <div className="relative z-10 flex items-center">
                            {actions}
                        </div>
                    )}
                    <span
                        className={cn(
                            'inline-flex shrink-0 items-center gap-1.5 rounded-md border border-label-1/15 bg-surface px-3 py-1.5 font-mono text-[10.5px] font-medium uppercase tracking-[0.08em] text-label-1',
                            'transition-colors duration-200',
                            'group-hover/card:border-primary group-hover/card:bg-primary group-hover/card:text-primary-foreground',
                            'group-focus-visible/card:border-primary group-focus-visible/card:bg-primary group-focus-visible/card:text-primary-foreground',
                            'dark:border-white/15 dark:bg-white/[0.05] dark:text-white',
                        )}
                    >
                        {ctaMeta && <span>{ctaLabel}</span>}
                        <CtaIcon className="size-3.5 transition-transform duration-200 group-hover/card:-translate-y-0.5 group-hover/card:translate-x-0.5" aria-hidden />
                    </span>
                </div>
            </div>
        </div>
    );
}

/**
 * Architectural monospace tag for the top corners of CourseCardShell covers.
 * Crisp chamfered geometry matching Firecrawl / Hyper / Converse badges.
 */
export function CourseCardPill({ tone = 'neutral', icon: Icon = null, children, className }) {
    const tones = {
        neutral: 'border-stroke bg-surface/92 text-label-1 dark:border-white/15 dark:bg-[#121214]/90 dark:text-white',
        primary: 'border-[#111111] bg-[#111111]/92 text-white [&>svg]:text-[#FA5D19] dark:border-[#FA5D19]/40 dark:bg-[#111111]/92',
        success: 'border-success/35 bg-surface/95 text-success dark:bg-[#121214]/92',
        warning: 'border-warning/35 bg-surface/95 text-warning dark:bg-[#121214]/92',
        destructive: 'border-destructive/35 bg-surface/95 text-destructive dark:bg-[#121214]/92',
        muted: 'border-stroke bg-surface/90 text-label-2 dark:border-white/15 dark:bg-[#121214]/88',
    };

    return (
        <span
            className={cn(
                'inline-flex max-w-full items-center gap-1.5 rounded-[4px] border px-2 py-0.5 font-mono text-[10px] font-medium uppercase tracking-[0.07em] backdrop-blur-md',
                tones[tone] || tones.neutral,
                className,
            )}
        >
            {Icon && <Icon className="size-3 shrink-0" aria-hidden />}
            <span className="truncate">{children}</span>
        </span>
    );
}
