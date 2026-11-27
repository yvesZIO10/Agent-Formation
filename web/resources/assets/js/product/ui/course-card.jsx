import { Link } from 'react-router-dom';
import { ArrowRight, GraduationCap, Star } from 'lucide-react';
import { cn } from '../lib';
import { Tooltip } from './tooltip';

const formatRating = (n) => new Intl.NumberFormat(
    typeof document !== 'undefined' ? document.documentElement.lang : 'fr-FR',
    { minimumFractionDigits: 1, maximumFractionDigits: 1 },
).format(n);

/**
 * Unified, animated card primitive for courses, paths, assignments, and marketplace listings.
 *
 * Structure:
 *  - Crisp neutral surface (`rounded-[20px] bg-surface ring-1 ring-stroke`) that elevates
 *    gently on hover with a soft neutral shadow and zero colour wash (`docs/DESIGN.md`).
 *  - 16:9 cover with hairline border, smooth zoom on hover, and floating glass rating / status pills.
 *  - Title, subtitle, optional progress bar, and hairline-divided horizontal metadata strip.
 *  - Bottom CTA pill that deepens neutrally on hover with a gliding arrow indicator.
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
    ctaIcon: CtaIcon = ArrowRight,
    muted = false,
    className,
    ...props
}) {
    const visibleStats = stats.filter(Boolean).slice(0, 3);
    const pct = progress && progress.total > 0
        ? Math.min(100, Math.round((100 * progress.done) / progress.total))
        : 0;

    return (
        <Link
            to={to}
            className={cn(
                'course-card group/card relative flex h-full flex-col overflow-hidden rounded-[20px] bg-surface text-left ring-1 ring-stroke',
                'shadow-[0_2px_10px_-4px_rgb(0_0_0/0.05)] transition-[transform,box-shadow,ring-color] duration-300 ease-[cubic-bezier(0.22,1,0.36,1)]',
                'hover:-translate-y-1 hover:ring-separator hover:shadow-[0_14px_30px_-14px_rgb(0_0_0/0.12),0_4px_12px_-6px_rgb(0_0_0/0.06)]',
                'focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-label-1 focus-visible:ring-offset-2 focus-visible:ring-offset-background',
                muted && 'opacity-90',
                className,
            )}
            {...props}
        >
            {/* Upper content area */}
            <div className="flex flex-1 flex-col p-3 pb-3">
                {/* 16:9 cover image with subtle hairline frame + smooth zoom */}
                <div className="relative aspect-video overflow-hidden rounded-[14px] border border-hairline bg-gradient-to-br from-fill-1 to-fill-2">
                    {posterUrl ? (
                        <img
                            src={posterUrl}
                            alt=""
                            loading="lazy"
                            className="size-full object-cover transition-transform duration-500 ease-[cubic-bezier(0.22,1,0.36,1)] group-hover/card:scale-[1.04]"
                        />
                    ) : (
                        <div className="grid size-full place-items-center">
                            <span className="grid size-12 place-items-center rounded-2xl bg-surface/90 text-label-3 shadow-xs ring-1 ring-hairline transition-all duration-300 ease-[cubic-bezier(0.22,1,0.36,1)] group-hover/card:scale-105 group-hover/card:text-label-1">
                                <FallbackIcon className="size-6" aria-hidden />
                            </span>
                        </div>
                    )}

                    {/* Subtle sheen on hover */}
                    <span
                        aria-hidden
                        className="pointer-events-none absolute inset-0 bg-gradient-to-t from-black/8 via-transparent to-transparent opacity-0 transition-opacity duration-300 group-hover/card:opacity-100"
                    />

                    {/* Floating top-left pill (rating ★ 4,9 or primary status badge) */}
                    {(rating || topLeft) && (
                        <div className="pointer-events-none absolute left-2.5 top-2.5 flex max-w-[calc(100%-1.25rem)] flex-wrap items-center gap-1.5">
                            {rating && (
                                <span
                                    data-testid="rating"
                                    className="inline-flex items-center gap-1 rounded-full bg-surface/95 px-2.5 py-0.5 text-[11px] font-semibold tabular-nums text-label-1 shadow-xs ring-1 ring-black/8 backdrop-blur-md dark:ring-white/12"
                                >
                                    <Star className="size-3 fill-warning text-warning" aria-hidden />
                                    <span>{formatRating(rating.average)}</span>
                                    {rating.count > 0 && <span className="font-normal text-label-3">({rating.count})</span>}
                                </span>
                            )}
                            {topLeft}
                        </div>
                    )}

                    {/* Floating top-right pill (secondary status / category / price tag) */}
                    {topRight && (
                        <div className="pointer-events-none absolute right-2.5 top-2.5 flex items-center gap-1.5">
                            {topRight}
                        </div>
                    )}
                </div>

                {/* Title + description + optional notices */}
                <div className="mt-3.5 flex flex-1 flex-col gap-1.5 px-0.5">
                    <h3 className="line-clamp-2 font-sans text-[15px] font-semibold leading-[1.35] tracking-[-0.01em] text-label-1">
                        {title}
                    </h3>

                    {subtitle && (
                        <p className="line-clamp-2 text-xs leading-[18px] text-label-2">
                            {subtitle}
                        </p>
                    )}

                    {notice && (
                        <div className="flex flex-wrap items-center gap-1.5 pt-0.5">
                            {notice}
                        </div>
                    )}

                    {/* Optional progress bar for in-progress courses / paths */}
                    {progress && (
                        <div className="grid gap-1.5 pt-1.5">
                            <div className="h-1.5 overflow-hidden rounded-full bg-fill-2">
                                <span
                                    className="block h-full rounded-full bg-primary transition-all duration-500 ease-[cubic-bezier(0.22,1,0.36,1)]"
                                    style={{ width: `${pct}%` }}
                                />
                            </div>
                            <div className="flex items-center justify-between gap-2 text-[11.5px] text-label-3">
                                <span className="truncate">{progress.label}</span>
                                <span className="shrink-0 font-medium tabular-nums text-label-2">{pct}%</span>
                            </div>
                        </div>
                    )}

                    {/* Hairline-divided horizontal metadata strip anchored to the bottom of the card body */}
                    {visibleStats.length > 0 && (
                        <div className="mt-auto pt-3">
                            <div className="flex items-center divide-x divide-hairline border-t border-hairline pt-2.5 text-[11.5px] font-medium text-label-2">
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
                                                    className="size-3.5 shrink-0 text-label-3 transition-colors duration-200 group-hover/card:text-label-2"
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
            </div>

            {/* Bottom CTA pill: neutral monochrome hover fill with gliding arrow */}
            <div className="px-3 pb-3">
                <div
                    className={cn(
                        'flex items-center justify-between gap-2 rounded-xl border border-hairline bg-fill-1/70 px-3.5 py-2 text-xs font-semibold text-label-1',
                        'transition-all duration-300 ease-[cubic-bezier(0.22,1,0.36,1)]',
                        'group-hover/card:border-stroke group-hover/card:bg-fill-2',
                        'group-focus-visible/card:border-stroke group-focus-visible/card:bg-fill-2',
                    )}
                >
                    <span className="flex min-w-0 items-center gap-2">
                        {ctaMeta && (
                            <span className="shrink-0 text-[13px] font-bold tabular-nums tracking-tight">
                                {ctaMeta}
                            </span>
                        )}
                        <span className="truncate">{ctaLabel}</span>
                    </span>
                    <span
                        className={cn(
                            'grid size-6 shrink-0 place-items-center rounded-full bg-surface text-label-2 ring-1 ring-hairline',
                            'transition-all duration-300 ease-[cubic-bezier(0.22,1,0.36,1)]',
                            'group-hover/card:translate-x-0.5 group-hover/card:bg-label-1 group-hover/card:text-surface group-hover/card:ring-transparent',
                            'group-focus-visible/card:translate-x-0.5 group-focus-visible/card:bg-label-1 group-focus-visible/card:text-surface group-focus-visible/card:ring-transparent',
                        )}
                        aria-hidden
                    >
                        <CtaIcon className="size-3.5 transition-transform duration-300 ease-[cubic-bezier(0.22,1,0.36,1)] group-hover/card:translate-x-0.5" />
                    </span>
                </div>
            </div>
        </Link>
    );
}

/**
 * Floating glass status pill designed for the top-left / top-right corners of CourseCardShell covers.
 * Uses our semantic tones while remaining crisp over both light and dark thumbnails.
 */
export function CourseCardPill({ tone = 'neutral', icon: Icon = null, children, className }) {
    const tones = {
        neutral: 'bg-surface/95 text-label-1 ring-black/8 dark:ring-white/12',
        success: 'bg-surface/95 text-success ring-success/25 dark:ring-success/30',
        primary: 'bg-surface/95 text-primary ring-primary/25 dark:ring-primary/30',
        warning: 'bg-surface/95 text-warning ring-warning/30',
        destructive: 'bg-surface/95 text-destructive ring-destructive/30',
        muted: 'bg-surface/92 text-label-2 ring-black/8 dark:ring-white/12',
    };

    return (
        <span
            className={cn(
                'inline-flex max-w-full items-center gap-1 rounded-full px-2.5 py-0.5 text-[11px] font-semibold shadow-xs ring-1 backdrop-blur-md',
                tones[tone] || tones.neutral,
                className,
            )}
        >
            {Icon && <Icon className="size-3 shrink-0" aria-hidden />}
            <span className="truncate">{children}</span>
        </span>
    );
}
