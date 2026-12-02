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
                'course-card group/card relative flex h-full min-w-0 flex-col overflow-hidden rounded-2xl border border-hairline bg-surface text-left shadow-[0_1px_3px_rgba(17,17,19,0.03)]',
                'transition-[transform,border-color,box-shadow] duration-200 ease-[cubic-bezier(0.22,1,0.36,1)]',
                'hover:-translate-y-0.5 hover:border-stroke hover:shadow-[0_12px_30px_-16px_rgba(17,17,19,0.14)]',
                'focus-within:outline-none focus-within:ring-2 focus-within:ring-primary focus-within:ring-offset-2 focus-within:ring-offset-background',
                muted && 'opacity-90',
                className,
            )}
            {...props}
        >
            {/* Full-bleed 16:9 cover separated by a crisp 1px rail */}
            <div className="relative aspect-video w-full overflow-hidden border-b border-hairline bg-surface-2/60">
                {posterUrl ? (
                    <img
                        src={posterUrl}
                        alt=""
                        loading="lazy"
                        className="size-full object-cover transition-transform duration-500 ease-[cubic-bezier(0.22,1,0.36,1)] group-hover/card:scale-[1.03]"
                    />
                ) : (
                    <div className="grid size-full place-items-center bg-surface-2/60">
                        <span className="grid size-12 place-items-center rounded-xl border border-hairline bg-surface text-label-2 shadow-2xs transition-transform duration-300 group-hover/card:scale-105">
                            <FallbackIcon className="size-5" aria-hidden />
                        </span>
                    </div>
                )}

                {/* Subtle contrast hairline polish over bottom edge of cover */}
                <span
                    aria-hidden="true"
                    className="pointer-events-none absolute inset-x-0 bottom-0 h-8 bg-gradient-to-t from-black/[0.04] to-transparent dark:from-black/15"
                />

                {/* Top-left pills */}
                {(rating || topLeft) && (
                    <div className="pointer-events-none absolute left-3 top-3 flex max-w-[calc(100%-1.5rem)] flex-wrap items-center gap-1.5">
                        {rating && (
                            <span
                                data-testid="rating"
                                className="inline-flex items-center gap-1 rounded-full border border-hairline bg-surface/95 px-2.5 py-0.5 text-[11px] font-semibold tabular-nums text-label-1 shadow-2xs backdrop-blur-md"
                            >
                                <Star className="size-3 fill-primary text-primary" aria-hidden />
                                <span>{formatRating(rating.average)}</span>
                                {rating.count > 0 && <span className="font-normal text-label-3">({rating.count})</span>}
                            </span>
                        )}
                        {topLeft}
                    </div>
                )}

                {/* Top-right pill */}
                {topRight && (
                    <div className="pointer-events-none absolute right-3 top-3 flex items-center gap-1.5">
                        {topRight}
                    </div>
                )}
            </div>

            {/* Card body */}
            <div className="flex min-w-0 flex-1 flex-col gap-2.5 p-5">
                <div className="min-w-0 space-y-1.5">
                    <h3 className="line-clamp-2 break-words font-sans text-[15px] font-semibold leading-snug tracking-[-0.01em] text-label-1 transition-colors duration-150 group-hover/card:text-primary">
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
                        <div className="h-1 overflow-hidden rounded-full bg-fill-2">
                            <span
                                className="block h-full rounded-full bg-primary transition-all duration-500 ease-[cubic-bezier(0.22,1,0.36,1)]"
                                style={{ width: `${pct}%` }}
                            />
                        </div>
                        <div className="flex items-center justify-between gap-2 text-xs text-label-3">
                            <span className="truncate">{progress.label}</span>
                            <span className="shrink-0 font-medium tabular-nums text-label-1">{pct}%</span>
                        </div>
                    </div>
                )}

                {/* Clean hairline-divided metadata strip */}
                {visibleStats.length > 0 && (
                    <div className="mt-auto pt-3">
                        <div className="flex items-center divide-x divide-hairline border-t border-hairline pt-3 text-xs text-label-2">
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

            {/* Clean Claude footer bar */}
            <div className="flex items-center justify-between gap-3 border-t border-hairline bg-surface-2/40 px-5 py-3.5 transition-colors duration-200 group-hover/card:bg-surface-2/70">
                <div className="min-w-0">
                    {ctaMeta ? (
                        <span className="block truncate text-sm font-semibold tabular-nums tracking-normal text-label-1">
                            {ctaMeta}
                        </span>
                    ) : (
                        <span className="block truncate text-xs font-medium text-label-2">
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
                            'inline-flex shrink-0 items-center gap-1.5 rounded-lg border border-hairline bg-surface px-3 py-1.5 text-xs font-medium text-label-1 shadow-[0_1px_1px_rgba(17,17,19,0.03)]',
                            'transition-colors duration-200',
                            'group-hover/card:border-stroke group-hover/card:bg-surface-2',
                        )}
                    >
                        {ctaMeta && <span>{ctaLabel}</span>}
                        <CtaIcon className="size-3.5 text-label-3 transition-transform duration-200 group-hover/card:-translate-y-0.5 group-hover/card:translate-x-0.5 group-hover/card:text-label-1" aria-hidden />
                    </span>
                </div>
            </div>
        </div>
    );
}

/**
 * Clean Claude-style rounded pill for the top corners of CourseCardShell covers.
 */
export function CourseCardPill({ tone = 'neutral', icon: Icon = null, children, className }) {
    const tones = {
        neutral: 'border-hairline bg-surface/95 text-label-1 shadow-2xs',
        primary: 'border-primary/25 bg-surface/95 text-primary shadow-2xs',
        success: 'border-success/30 bg-surface/95 text-success shadow-2xs',
        warning: 'border-warning/30 bg-surface/95 text-warning shadow-2xs',
        destructive: 'border-destructive/30 bg-surface/95 text-destructive shadow-2xs',
        muted: 'border-hairline bg-surface/90 text-label-2 shadow-2xs',
    };

    return (
        <span
            className={cn(
                'inline-flex max-w-full items-center gap-1.5 rounded-full border px-2.5 py-0.5 text-[11px] font-medium backdrop-blur-md',
                tones[tone] || tones.neutral,
                className,
            )}
        >
            {Icon && <Icon className="size-3 shrink-0" aria-hidden />}
            <span className="truncate">{children}</span>
        </span>
    );
}
