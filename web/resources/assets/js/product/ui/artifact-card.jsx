import { useState } from 'react';
import { Link } from 'react-router-dom';
import { IconAward, IconDots, IconPlayerPlay, IconRadio, IconRoute, IconSchool } from '@tabler/icons-react';
import { cn } from '../lib';
import { AdaptiveContextMenu, ClickOutsidePopover, createContextAnchor } from '../components/ui/Overlays';

const DOT_TONES = {
    success: 'bg-[var(--ds-green)]',
    warning: 'bg-[var(--ds-yellow)]',
    primary: 'bg-[var(--ds-brand)]',
    destructive: 'bg-[var(--ds-danger)]',
    muted: 'bg-[var(--ds-text-muted)]',
};

const FALLBACK_WASHES = {
    course: { bg: 'var(--ds-tint-blue-tile)', fg: 'var(--ds-tint-blue-fg)' },
    path: { bg: 'var(--ds-tint-violet-tile)', fg: 'var(--ds-tint-violet-fg)' },
    progress: { bg: 'var(--ds-tint-orange-tile)', fg: 'var(--ds-tint-orange-fg)' },
    media: { bg: 'var(--ds-surface-0)', fg: 'var(--ds-text-secondary)' },
    live: { bg: 'var(--ds-tint-orange-tile)', fg: 'var(--ds-tint-orange-fg)' },
    certificate: { bg: 'var(--ds-tint-yellow-tile)', fg: 'var(--ds-tint-yellow-fg)' },
};

/**
 * Barre d'onglets flottante sans bordure inférieure dure (fondu progressif .ds-header-feather).
 * Aligne les pages galerie sur PillTabs + FloatingHeader de la suite.
 */
export function ArtifactSubToolbar({ tabs = [], value, onChange, ariaLabel, right = null, className }) {
    return (
        <div className={cn('sticky top-0 z-20 -mx-1', className)}>
            <div
                aria-hidden="true"
                className="ds-header-feather pointer-events-none absolute inset-x-0 top-0"
                style={{ height: 'var(--ds-header-feather-h)' }}
            />
            <div className="relative flex h-12 items-center justify-between gap-2 px-1">
                <div className="relative min-w-0 flex-1">
                    <div
                        className="no-scrollbar flex items-center gap-0.5 overflow-x-auto pr-7 sm:pr-0"
                        role="tablist"
                        aria-label={ariaLabel}
                    >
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
                                        'inline-flex h-7 items-center gap-1.5 whitespace-nowrap rounded-[var(--ds-radius-base)] px-2.5 text-[13.5px] transition-colors duration-[var(--ds-dur-hover)]',
                                        active
                                            ? 'bg-[var(--ds-fill-ghost-selected)] font-medium text-[var(--ds-text-primary)]'
                                            : 'font-normal text-[var(--ds-text-secondary)] hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]',
                                    )}
                                >
                                    <span>{t.label}</span>
                                    {typeof t.count === 'number' && (
                                        <span
                                            className={cn(
                                                'text-xs tabular-nums',
                                                t.tone === 'accent' && t.count > 0
                                                    ? 'font-medium text-[var(--ds-brand)]'
                                                    : 'text-[var(--ds-text-muted)]',
                                            )}
                                        >
                                            {t.count}
                                        </span>
                                    )}
                                </button>
                            );
                        })}
                    </div>
                    <div
                        aria-hidden="true"
                        className="pointer-events-none absolute inset-y-0 right-0 w-8 sm:hidden"
                        style={{
                            background: 'linear-gradient(to right, transparent 0%, var(--ds-surface-1) 85%)',
                        }}
                    />
                </div>
                {right && <div className="flex shrink-0 items-center gap-1.5">{right}</div>}
            </div>
        </div>
    );
}

/**
 * Tuile de galerie canonique alignée 100 % sur TileCard (Suite Design System) :
 * - halo gris unifié --ds-tile-halo-hover englobant vignette + texte au survol
 * - vignette pure (sans voile gris, sans rebond vertical ni zoom brutal)
 * - bouton `•••` carré sans bordure 28×28 au survol + clic droit AdaptiveContextMenu
 * - titre avec fondu droit progressif (.ds-fade-right).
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
    progress = null,
    bottomRightPill = null,
    topLeftBadge = null,
    hoverBadge = null,
    showPlayOnHover = false,
    statusDot = null,
    statusDotPulse = false,
    metaParts = [],
    notice = null,
    actions = null,
    menuContent = null,
    muted = false,
    titleClamp = 1,
    testId = undefined,
    className,
}) {
    const [hov, setHov] = useState(false);
    const [menuOpen, setMenuOpen] = useState(false);
    const [ctxAnchor, setCtxAnchor] = useState(null);

    const isStacked = stacked || variant === 'path';
    const pct = progress && progress.total > 0
        ? Math.min(100, Math.round((100 * progress.done) / progress.total))
        : null;
    const DefaultIcon = FallbackIcon || (
        variant === 'path' ? IconRoute
            : variant === 'live' ? IconRadio
                : variant === 'certificate' ? IconAward
                    : IconSchool
    );
    const wash = FALLBACK_WASHES[variant] || FALLBACK_WASHES.course;
    const cleanMeta = metaParts.filter(Boolean);
    const tileActive = hov || menuOpen || Boolean(ctxAnchor);

    const coverContent = (
        <div
            className="relative aspect-[16/10] w-full overflow-hidden"
            style={{
                borderRadius: 'var(--ds-radius-tile)',
                border: '1px solid var(--ds-border-tile)',
                backgroundColor: posterUrl ? 'var(--ds-surface-2)' : wash.bg,
                color: posterUrl ? 'var(--ds-text-primary)' : wash.fg,
                boxShadow: 'var(--ds-shadow-tile)',
            }}
        >
            {artwork ? (
                artwork
            ) : posterUrl ? (
                <img
                    src={posterUrl}
                    alt=""
                    loading="lazy"
                    className="size-full object-cover"
                />
            ) : (
                <div className="relative flex size-full flex-col items-center justify-center gap-2 overflow-hidden p-5 text-center">
                    <span
                        className="relative grid size-10 place-items-center rounded-[var(--ds-radius-tile)]"
                        style={{
                            backgroundColor: 'var(--ds-surface-2)',
                            color: wash.fg,
                            boxShadow: 'var(--ds-shadow-tile)',
                        }}
                    >
                        <DefaultIcon size={20} stroke={1.5} aria-hidden="true" />
                    </span>
                    <p
                        className="relative line-clamp-2 max-w-[85%] font-serif text-[14px] font-medium leading-snug text-[var(--ds-text-primary)]"
                    >
                        {title}
                    </p>
                    {fallbackSubtitle && (
                        <p className="relative line-clamp-1 max-w-[80%] text-[11.5px] text-[var(--ds-text-secondary)]">
                            {fallbackSubtitle}
                        </p>
                    )}
                </div>
            )}

            {topLeftBadge && (
                <div className="pointer-events-none absolute left-2 top-2 z-10 flex items-center gap-1">
                    {topLeftBadge}
                </div>
            )}

            {showPlayOnHover && (
                <div
                    aria-hidden="true"
                    className="pointer-events-none absolute inset-0 grid place-items-center"
                >
                    <span
                        className="grid size-9 place-items-center rounded-full opacity-0 transition-opacity duration-[var(--ds-dur-hover)] group-hover:opacity-100"
                        style={{
                            backgroundColor: 'var(--ds-surface-glass)',
                            backdropFilter: 'blur(8px)',
                            color: 'var(--ds-text-primary)',
                            boxShadow: 'var(--ds-shadow-panel-sm)',
                        }}
                    >
                        <IconPlayerPlay size={16} stroke={1.5} className="ml-0.5" />
                    </span>
                </div>
            )}

            {hoverBadge && (
                <div className="pointer-events-none absolute bottom-2.5 left-2.5 z-10 opacity-0 transition-opacity duration-[var(--ds-dur-hover)] group-hover:opacity-100">
                    <span
                        className="inline-flex items-center gap-1 rounded-full px-2.5 py-1 text-[11.5px] font-medium text-[var(--ds-text-primary)]"
                        style={{
                            backgroundColor: 'var(--ds-surface-glass)',
                            backdropFilter: 'blur(8px)',
                            boxShadow: 'var(--ds-shadow-panel-sm)',
                        }}
                    >
                        {hoverBadge}
                    </span>
                </div>
            )}

            {bottomRightPill && (
                <span
                    className="pointer-events-none absolute bottom-2 right-2 z-10 inline-flex items-center gap-1 rounded-[var(--ds-radius-xs)] px-2 py-0.5 text-[11px] font-medium tabular-nums text-[var(--ds-text-primary)]"
                    style={{
                        backgroundColor: 'var(--ds-surface-glass)',
                        backdropFilter: 'blur(8px)',
                        boxShadow: 'var(--ds-shadow-card-flat)',
                    }}
                >
                    {bottomRightPill}
                </span>
            )}

            {pct !== null && (
                <div
                    aria-hidden="true"
                    className="pointer-events-none absolute inset-x-0 bottom-0 z-10 h-[3px]"
                    style={{ backgroundColor: 'var(--ds-border)' }}
                >
                    <span
                        className="block h-full transition-all duration-300"
                        style={{ width: `${pct}%`, backgroundColor: 'var(--ds-brand)' }}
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
                        className="pointer-events-none absolute inset-x-6 top-0 h-3 rounded-t-[var(--ds-radius-tile)] border border-b-0 border-[var(--ds-border-tile)] bg-[var(--ds-fill-secondary)]"
                    />
                    <span
                        aria-hidden="true"
                        className="pointer-events-none absolute inset-x-3 top-1.5 h-3 rounded-t-[var(--ds-radius-tile)] border border-b-0 border-[var(--ds-border-tile)] bg-[var(--ds-surface-0)]"
                    />
                </>
            )}
            {coverContent}
        </div>
    );

    const interactiveClass = 'block w-full text-left rounded-[var(--ds-radius-tile)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--ds-border-strong)]';
    const triggerCover = to ? (
        <Link to={to} className={interactiveClass}>{frameNode}</Link>
    ) : href ? (
        <a href={href} target="_blank" rel="noreferrer" className={interactiveClass}>{frameNode}</a>
    ) : (
        <button type="button" onClick={onClick} className={interactiveClass}>{frameNode}</button>
    );

    const titleClass = cn(
        'text-sm font-normal leading-5 text-[var(--ds-text-primary)]',
        titleClamp === 2 ? 'line-clamp-2' : 'ds-fade-right block w-0 min-w-full overflow-hidden whitespace-nowrap',
    );
    const titleNode = to ? (
        <Link to={to} aria-label={title} className={cn('block focus-visible:outline-none', titleClass)}>{title}</Link>
    ) : href ? (
        <a href={href} target="_blank" rel="noreferrer" aria-label={title} className={cn('block focus-visible:outline-none', titleClass)}>{title}</a>
    ) : (
        <button type="button" onClick={onClick} aria-label={title} className={cn('block w-full text-left focus-visible:outline-none', titleClass)}>{title}</button>
    );

    return (
        <article
            onPointerEnter={() => setHov(true)}
            onPointerLeave={() => {
                if (!menuOpen) setHov(false);
            }}
            onContextMenu={menuContent ? (e) => setCtxAnchor(createContextAnchor(e)) : undefined}
            className={cn('ds-rise group flex min-w-0 flex-col', muted && 'opacity-65', className)}
            style={{
                padding: 6,
                margin: -6,
                borderRadius: 'var(--ds-radius-tile-halo)',
                backgroundColor: tileActive ? 'var(--ds-tile-halo-hover)' : 'transparent',
                transition: 'background-color var(--ds-dur-hover) ease',
            }}
            data-testid={testId}
        >
            <div className="relative">
                {triggerCover}
                {menuContent && (hov || menuOpen) && (
                    <div className={cn('absolute right-2 z-20', isStacked ? 'top-4.5' : 'top-2')}>
                        <ClickOutsidePopover
                            open={menuOpen}
                            onClose={() => {
                                setMenuOpen(false);
                                setHov(false);
                            }}
                            side="bottom"
                            align="start"
                            offset={4}
                            popover={menuContent(() => {
                                setMenuOpen(false);
                                setHov(false);
                            })}
                        >
                            <button
                                type="button"
                                onClick={(e) => {
                                    e.preventDefault();
                                    e.stopPropagation();
                                    setMenuOpen((o) => !o);
                                }}
                                aria-label={`Plus d’options pour ${title}`}
                                className="grid size-7 place-items-center rounded-[var(--ds-radius-base)] bg-[var(--ds-surface-popover)] text-[var(--ds-text-primary)]"
                                style={{ boxShadow: 'var(--ds-shadow-tile-more)' }}
                            >
                                <IconDots size={16} stroke={1.5} aria-hidden="true" />
                            </button>
                        </ClickOutsidePopover>
                    </div>
                )}
                {!menuContent && actions && (
                    <div
                        className={cn(
                            'absolute right-2 z-20 opacity-0 transition-opacity duration-[var(--ds-dur-hover)] group-hover:opacity-100 group-focus-within:opacity-100 [&:has([data-state=open])]:opacity-100',
                            isStacked ? 'top-4.5' : 'top-2',
                        )}
                    >
                        {actions}
                    </div>
                )}
            </div>

            <div className="grid grid-cols-1 min-w-0 gap-0.5 px-1.5 pb-1 pt-2.5">
                {titleNode}
                {cleanMeta.length > 0 && (
                    <p className="flex min-w-0 items-center gap-1.5 truncate text-[13px] leading-[18px] text-[var(--ds-text-secondary)]">
                        {statusDot && DOT_TONES[statusDot] && (
                            <span className="relative flex size-1.5 shrink-0" aria-hidden="true">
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

            {menuContent && (
                <AdaptiveContextMenu anchor={ctxAnchor} onClose={() => setCtxAnchor(null)}>
                    {menuContent(() => setCtxAnchor(null))}
                </AdaptiveContextMenu>
            )}
        </article>
    );
}
