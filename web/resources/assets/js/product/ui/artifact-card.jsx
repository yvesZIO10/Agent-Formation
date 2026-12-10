import { Link } from 'react-router-dom';
import { Award, GraduationCap, Play, Radio, Route as PathIcon } from 'lucide-react';
import { cn } from '../lib';

const DOT_TONES = {
    success: 'bg-success',
    warning: 'bg-amber-500',
    primary: 'bg-primary',
    destructive: 'bg-destructive',
    muted: 'bg-label-3/50',
};

const FALLBACK_WASHES = {
    course: 'bg-sky-100/65 text-sky-800 dark:bg-sky-950/35 dark:text-sky-200',
    path: 'bg-violet-100/65 text-violet-800 dark:bg-violet-950/35 dark:text-violet-200',
    progress: 'bg-orange-100/60 text-orange-800 dark:bg-orange-950/30 dark:text-orange-200',
    media: 'bg-fill-2 text-label-2',
    live: 'bg-orange-100/60 text-orange-800 dark:bg-orange-950/30 dark:text-orange-200',
    certificate: 'bg-amber-100/65 text-amber-900 dark:bg-amber-950/35 dark:text-amber-200',
};

/**
 * Sticky horizontal sub-toolbar matching `/app/sops` and `/app/knowledge`:
 * left segmented tabs + right utility icon controls.
 */
export function ArtifactSubToolbar({ tabs = [], value, onChange, ariaLabel, right = null, className }) {
    return (
        <div
            className={cn(
                'sticky top-0 z-10 -mx-1 flex h-11 items-center justify-between gap-2 border-b border-hairline bg-surface/95 px-1 backdrop-blur-sm',
                className,
            )}
        >
            <div className="relative min-w-0 flex-1">
                <div aria-hidden="true" className="pointer-events-none absolute inset-y-0 right-0 z-10 w-7 bg-gradient-to-l from-surface to-transparent sm:hidden" />
                <div className="subtle-scroll flex items-center gap-1 overflow-x-auto pr-5 sm:pr-0" role="tablist" aria-label={ariaLabel}>
                {tabs.map((t) => {
                    const active = value === t.key;
                    return (
                        <button
                            key={t.key}
                            type="button"
                            role="tab"
                            aria-selected={active}
                            onClick={() => onChange(t.key)}
                            data-testid={t.testId}
                            className={cn(
                                'inline-flex h-8 items-center gap-1.5 whitespace-nowrap rounded-lg px-3 text-[13px] font-medium transition-colors',
                                active
                                    ? 'bg-fill-2 text-label-1'
                                    : 'text-label-2 hover:bg-fill-1 hover:text-label-1',
                            )}
                        >
                            <span>{t.label}</span>
                            {typeof t.count === 'number' && (
                                <span
                                    className={cn(
                                        'tabular-nums text-[11.5px]',
                                        t.tone === 'accent' && t.count > 0
                                            ? 'font-semibold text-primary'
                                            : active
                                                ? 'text-label-2'
                                                : 'text-label-3',
                                    )}
                                >
                                    {t.count}
                                </span>
                            )}
                        </button>
                    );
                })}
                </div>
            </div>
            {right && <div className="flex shrink-0 items-center gap-1">{right}</div>}
        </div>
    );
}

/**
 * Unified Claude Artifacts–inspired card primitive for DemoBox.
 * Supports functional variants:
 *  - `course`: 16:10 cover + subtle bottom-right pill + 2-line footer + hover `⋯`
 *  - `path`: subtle stacked-deck edge behind the 16:10 frame (signals multi-course collection)
 *  - `progress`: 3px integrated bottom progress bar + hover `Reprendre ▶` pill
 *  - `media`: full-bleed video poster + duration pill + hover play button
 *  - `live`: pastel live-agent card with custom artwork slot + live dot
 *  - `certificate`: framed mini-diploma preview on ivory pastel wash
 */
export function ArtifactCard({
    variant = 'course',
    to = null,
    onClick = null,
    href = null,
    title,
    posterUrl = null,
    artwork = null,
    fallbackIcon: FallbackIcon = null,
    fallbackSubtitle = null,
    stacked = false,
    progress = null, // { done, total } | null
    bottomRightPill = null,
    topLeftBadge = null,
    hoverBadge = null,
    showPlayOnHover = false,
    statusDot = null, // 'success' | 'warning' | 'primary' | 'destructive' | 'muted' | null
    statusDotPulse = false,
    metaParts = [],
    notice = null,
    actions = null,
    muted = false,
    titleClamp = 1,
    testId = undefined,
    className,
}) {
    const isStacked = stacked || variant === 'path';
    const pct = progress && progress.total > 0
        ? Math.min(100, Math.round((100 * progress.done) / progress.total))
        : null;
    const DefaultIcon = FallbackIcon || (
        variant === 'path' ? PathIcon
            : variant === 'live' ? Radio
                : variant === 'certificate' ? Award
                    : GraduationCap
    );
    const wash = FALLBACK_WASHES[variant] || FALLBACK_WASHES.course;
    const cleanMeta = metaParts.filter(Boolean);

    const coverContent = (
        <div
            className={cn(
                'relative aspect-[16/10] w-full overflow-hidden rounded-2xl border border-black/[0.04] transition-all duration-200 group-hover:shadow-[0_10px_28px_-14px_rgba(15,23,42,0.22)] dark:border-white/[0.06]',
                !posterUrl && wash,
                posterUrl && 'bg-fill-1',
            )}
        >
            {artwork ? (
                artwork
            ) : posterUrl ? (
                <img
                    src={posterUrl}
                    alt=""
                    loading="lazy"
                    className="size-full object-cover transition-transform duration-300 ease-out group-hover:scale-[1.025]"
                />
            ) : (
                <div className="relative flex size-full flex-col items-center justify-center gap-2 overflow-hidden p-5 text-center">
                    <span
                        aria-hidden="true"
                        className="pointer-events-none absolute inset-0 opacity-[0.07]"
                        style={{
                            backgroundImage: 'radial-gradient(circle at 22% 28%, currentColor 1px, transparent 1px), radial-gradient(circle at 78% 74%, currentColor 1px, transparent 1px)',
                            backgroundSize: '20px 20px',
                        }}
                    />
                    <span className="relative grid size-10 place-items-center rounded-xl bg-surface/85 shadow-2xs backdrop-blur-sm">
                        <DefaultIcon className="size-5 stroke-[1.75]" aria-hidden />
                    </span>
                    <p
                        style={{ fontFamily: 'var(--font-editorial)' }}
                        className="relative line-clamp-2 max-w-[85%] text-[13.5px] font-medium leading-snug text-label-1"
                    >
                        {title}
                    </p>
                    {fallbackSubtitle && (
                        <p className="relative line-clamp-1 max-w-[80%] text-[11px] text-label-2">
                            {fallbackSubtitle}
                        </p>
                    )}
                </div>
            )}

            {/* Subtle top-left badge ONLY when strictly needed (e.g. Locked or Freshness update) */}
            {topLeftBadge && (
                <div className="pointer-events-none absolute left-2.5 top-2.5 z-10 flex items-center gap-1">
                    {topLeftBadge}
                </div>
            )}

            {/* Hover-only play / resume cue */}
            {showPlayOnHover && (
                <div
                    aria-hidden="true"
                    className="pointer-events-none absolute inset-0 grid place-items-center bg-black/0 transition-colors duration-200 group-hover:bg-black/15"
                >
                    <span className="grid size-10 scale-90 place-items-center rounded-full bg-surface/95 text-label-1 opacity-0 shadow-md backdrop-blur-sm transition-all duration-200 group-hover:scale-100 group-hover:opacity-100">
                        <Play className="ml-0.5 size-4 fill-current" />
                    </span>
                </div>
            )}

            {hoverBadge && (
                <div className="pointer-events-none absolute bottom-3 left-2.5 z-10 translate-y-1 opacity-0 transition-all duration-150 group-hover:translate-y-0 group-hover:opacity-100">
                    <span className="inline-flex items-center gap-1 rounded-full bg-surface/95 px-2.5 py-1 text-[11.5px] font-medium text-label-1 shadow-sm backdrop-blur-sm">
                        {hoverBadge}
                    </span>
                </div>
            )}

            {/* Subtle bottom-right micro-pill (duration / lessons / courses / registrants) */}
            {bottomRightPill && (
                <span className="pointer-events-none absolute bottom-2.5 right-2.5 z-10 inline-flex items-center gap-1 rounded-md bg-black/65 px-2 py-0.5 text-[11px] font-medium tabular-nums text-white backdrop-blur-sm">
                    {bottomRightPill}
                </span>
            )}

            {/* Integrated 3px progress bar along the bottom edge */}
            {pct !== null && (
                <div
                    aria-hidden="true"
                    className="pointer-events-none absolute inset-x-0 bottom-0 z-10 h-[3px] bg-black/15 dark:bg-white/15"
                >
                    <span
                        className="block h-full bg-primary transition-all duration-300"
                        style={{ width: `${pct}%` }}
                    />
                </div>
            )}
        </div>
    );

    const frameNode = (
        <div className={cn('relative', isStacked && 'pt-2.5')}>
            {isStacked && (
                <>
                    <span
                        aria-hidden="true"
                        className="pointer-events-none absolute inset-x-6 top-0 h-3 rounded-t-xl border border-b-0 border-black/[0.06] bg-fill-2/75 dark:border-white/[0.07] dark:bg-fill-2/40"
                    />
                    <span
                        aria-hidden="true"
                        className="pointer-events-none absolute inset-x-3 top-1.5 h-3 rounded-t-xl border border-b-0 border-black/[0.07] bg-fill-1 dark:border-white/[0.08] dark:bg-fill-1/70"
                    />
                </>
            )}
            {coverContent}
        </div>
    );

    const interactiveClass = 'block w-full text-left focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary rounded-2xl';
    const triggerCover = to ? (
        <Link to={to} className={interactiveClass}>
            {frameNode}
        </Link>
    ) : href ? (
        <a href={href} target="_blank" rel="noreferrer" className={interactiveClass}>
            {frameNode}
        </a>
    ) : (
        <button type="button" onClick={onClick} className={interactiveClass}>
            {frameNode}
        </button>
    );

    const titleClass = cn(
        'text-[14px] font-medium leading-snug text-label-1 transition-colors group-hover:text-primary',
        titleClamp === 2 ? 'line-clamp-2' : 'truncate',
    );
    const titleNode = to ? (
        <Link to={to} aria-label={title} className={cn('block focus-visible:outline-none', titleClass)}>
            {title}
        </Link>
    ) : href ? (
        <a href={href} target="_blank" rel="noreferrer" aria-label={title} className={cn('block focus-visible:outline-none', titleClass)}>
            {title}
        </a>
    ) : (
        <button type="button" onClick={onClick} aria-label={title} className={cn('block w-full text-left focus-visible:outline-none', titleClass)}>
            {title}
        </button>
    );

    return (
        <article
            className={cn('group flex min-w-0 flex-col gap-2.5', muted && 'opacity-65', className)}
            data-testid={testId}
        >
            <div className="relative">
                {triggerCover}
                {actions && (
                    <div
                        className={cn(
                            'absolute right-2.5 z-20 opacity-0 transition-opacity duration-150 group-hover:opacity-100 group-focus-within:opacity-100 [&:has([data-state=open])]:opacity-100',
                            isStacked ? 'top-5' : 'top-2.5',
                        )}
                    >
                        {actions}
                    </div>
                )}
            </div>

            <div className="grid min-w-0 gap-0.5 px-0.5">
                {titleNode}
                {cleanMeta.length > 0 && (
                    <p className="flex min-w-0 items-center gap-1.5 truncate text-[12px] text-label-3">
                        {statusDot && DOT_TONES[statusDot] && (
                            <span className="relative flex size-1.5 shrink-0" aria-hidden>
                                {statusDotPulse && (
                                    <span className={cn('absolute inline-flex size-full animate-ping rounded-full opacity-60', DOT_TONES[statusDot])} />
                                )}
                                <span className={cn('relative inline-flex size-1.5 rounded-full', DOT_TONES[statusDot])} />
                            </span>
                        )}
                        <span className="truncate">{cleanMeta.join(' · ')}</span>
                    </p>
                )}
                {notice && <div className="pt-1">{notice}</div>}
            </div>
        </article>
    );
}
