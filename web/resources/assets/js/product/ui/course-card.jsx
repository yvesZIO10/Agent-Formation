import { Link } from 'react-router-dom';
import { IconArrowUpRight, IconSchool, IconStar } from '@tabler/icons-react';
import { cn } from '../lib';
import { Tooltip } from './tooltip';

const formatRating = (n) => new Intl.NumberFormat(
    typeof document !== 'undefined' ? document.documentElement.lang : 'fr-FR',
    { minimumFractionDigits: 1, maximumFractionDigits: 1 },
).format(n);

/**
 * Carte canonique de formation/catalogue (Marketplace & parcours détaillés) :
 * alignée sur la règle de la suite : filet plat --ds-shadow-card-flat sans ombre portée
 * dans le flux, aucun rebond vertical ni voile sur la vignette.
 */
export function CourseCardShell({
    to,
    title,
    subtitle = null,
    posterUrl = null,
    fallbackIcon: FallbackIcon = IconSchool,
    rating = null,
    topLeft = null,
    topRight = null,
    notice = null,
    progress = null,
    stats = [],
    ctaLabel,
    ctaMeta = null,
    ctaIcon: CtaIcon = IconArrowUpRight,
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
                'course-card group/card relative flex h-full min-w-0 flex-col overflow-hidden rounded-[var(--ds-radius-card)] bg-[var(--ds-surface-1)] text-left transition-colors duration-[var(--ds-dur-hover)]',
                'hover:bg-[var(--ds-surface-2)]',
                'focus-within:outline-none focus-within:ring-2 focus-within:ring-[var(--ds-border-strong)]',
                muted && 'opacity-85',
                className,
            )}
            style={{ boxShadow: 'var(--ds-shadow-card-flat)' }}
            {...props}
        >
            <div className="relative aspect-video w-full overflow-hidden border-b border-[var(--ds-border-divider)] bg-[var(--ds-surface-0)]">
                {posterUrl ? (
                    <img
                        src={posterUrl}
                        alt=""
                        loading="lazy"
                        className="size-full object-cover"
                    />
                ) : (
                    <div className="grid size-full place-items-center bg-[var(--ds-surface-0)]">
                        <span
                            className="grid size-11 place-items-center rounded-[var(--ds-radius-tile)] bg-[var(--ds-surface-2)] text-[var(--ds-text-secondary)]"
                            style={{ boxShadow: 'var(--ds-shadow-tile)' }}
                        >
                            <FallbackIcon size={20} stroke={1.5} aria-hidden="true" />
                        </span>
                    </div>
                )}

                {(rating || topLeft) && (
                    <div className="pointer-events-none absolute left-3 top-3 flex max-w-[calc(100%-1.5rem)] flex-wrap items-center gap-1.5">
                        {rating && (
                            <span
                                data-testid="rating"
                                className="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-[11px] font-semibold tabular-nums text-[var(--ds-text-primary)]"
                                style={{
                                    backgroundColor: 'var(--ds-surface-glass)',
                                    backdropFilter: 'blur(8px)',
                                    boxShadow: 'var(--ds-shadow-card-flat)',
                                }}
                            >
                                <IconStar size={12} stroke={1.5} className="fill-[var(--ds-brand)] text-[var(--ds-brand)]" aria-hidden="true" />
                                <span>{formatRating(rating.average)}</span>
                                {rating.count > 0 && <span className="font-normal text-[var(--ds-text-muted)]">({rating.count})</span>}
                            </span>
                        )}
                        {topLeft}
                    </div>
                )}

                {topRight && (
                    <div className="pointer-events-none absolute right-3 top-3 flex items-center gap-1.5">
                        {topRight}
                    </div>
                )}
            </div>

            <div className="flex min-w-0 flex-1 flex-col gap-2.5 p-4">
                <div className="min-w-0 space-y-1">
                    <h3 className="line-clamp-2 break-words font-sans text-[15px] font-semibold leading-snug text-[var(--ds-text-primary)]">
                        <Link to={to} className="after:absolute after:inset-0 focus-visible:outline-none">
                            {title}
                        </Link>
                    </h3>

                    {subtitle && (
                        <p className="line-clamp-2 break-words text-[13px] leading-[18px] text-[var(--ds-text-secondary)]">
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
                        <div className="h-1 overflow-hidden rounded-full bg-[var(--ds-fill-secondary)]">
                            <span
                                className="block h-full rounded-full bg-[var(--ds-brand)] transition-all duration-300"
                                style={{ width: `${pct}%` }}
                            />
                        </div>
                        <div className="flex items-center justify-between gap-2 text-xs text-[var(--ds-text-muted)]">
                            <span className="truncate">{progress.label}</span>
                            <span className="shrink-0 font-medium tabular-nums text-[var(--ds-text-primary)]">{pct}%</span>
                        </div>
                    </div>
                )}

                {visibleStats.length > 0 && (
                    <div className="mt-auto pt-3">
                        <div className="flex items-center divide-x divide-[var(--ds-border-divider)] border-t border-[var(--ds-border-divider)] pt-3 text-xs text-[var(--ds-text-secondary)]">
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
                                        {Icon && <Icon size={14} stroke={1.5} className="shrink-0 text-[var(--ds-text-muted)]" aria-hidden="true" />}
                                        <span className="truncate tabular-nums">{stat.label}</span>
                                    </span>
                                );
                                return stat.tooltip ? (
                                    <Tooltip key={stat.key || idx} label={stat.tooltip} side="top">{cell}</Tooltip>
                                ) : (
                                    <span key={stat.key || idx} className="contents">{cell}</span>
                                );
                            })}
                        </div>
                    </div>
                )}
            </div>

            <div className="flex items-center justify-between gap-3 border-t border-[var(--ds-border-divider)] bg-[var(--ds-surface-0)] px-4 py-3">
                <div className="min-w-0">
                    {ctaMeta ? (
                        <span className="block truncate text-sm font-semibold tabular-nums text-[var(--ds-text-primary)]">
                            {ctaMeta}
                        </span>
                    ) : (
                        <span className="block truncate text-xs font-medium text-[var(--ds-text-secondary)]">
                            {ctaLabel}
                        </span>
                    )}
                </div>

                <div className="flex shrink-0 items-center gap-1.5">
                    {actions && <div className="relative z-10 flex items-center">{actions}</div>}
                    <span className="inline-flex h-7 shrink-0 items-center gap-1.5 rounded-[var(--ds-radius-base)] border border-[var(--ds-border)] bg-[var(--ds-surface-2)] px-2.5 text-xs font-medium text-[var(--ds-text-primary)] transition-colors duration-[var(--ds-dur-hover)] group-hover/card:bg-[var(--ds-fill-ghost-hover)]">
                        {ctaMeta && <span>{ctaLabel}</span>}
                        <CtaIcon size={14} stroke={1.5} className="text-[var(--ds-text-secondary)] group-hover/card:text-[var(--ds-text-primary)]" aria-hidden="true" />
                    </span>
                </div>
            </div>
        </div>
    );
}

export function CourseCardPill({ tone = 'neutral', icon: Icon = null, children, className }) {
    const tones = {
        neutral: 'text-[var(--ds-text-primary)]',
        primary: 'text-[var(--ds-brand)]',
        success: 'text-[var(--ds-green)]',
        warning: 'text-[var(--ds-yellow)]',
        destructive: 'text-[var(--ds-danger)]',
        muted: 'text-[var(--ds-text-secondary)]',
    };

    return (
        <span
            className={cn(
                'inline-flex max-w-full items-center gap-1.5 rounded-full px-2.5 py-0.5 text-[11px] font-medium',
                tones[tone] || tones.neutral,
                className,
            )}
            style={{
                backgroundColor: 'var(--ds-surface-glass)',
                backdropFilter: 'blur(8px)',
                boxShadow: 'var(--ds-shadow-card-flat)',
            }}
        >
            {Icon && <Icon size={12} stroke={1.5} className="shrink-0" aria-hidden="true" />}
            <span className="truncate">{children}</span>
        </span>
    );
}
