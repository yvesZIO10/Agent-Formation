import { forwardRef, useState } from 'react';
import { Link } from 'react-router-dom';
import { IconDots, IconPin } from '@tabler/icons-react';
import { cn } from '../../lib/ui.js';
import { Icon } from './Icon';
import { AdaptiveContextMenu, ClickOutsidePopover, createContextAnchor } from './Overlays';

/**
 * En-tête flottant 48 px sans bordure basse avec fondu progressif obligatoire 76 px (.ds-header-feather).
 */
export function FloatingHeader({ icon, title, left, right, surfaceVar, className, sticky = false }) {
    return (
        <header
            className={cn(
                sticky ? 'sticky top-0 z-25' : 'pointer-events-none absolute inset-x-0 top-0 z-25',
                className,
            )}
            style={surfaceVar ? { '--ds-feather-bg': surfaceVar } : undefined}
        >
            <div
                aria-hidden="true"
                className="ds-header-feather pointer-events-none absolute inset-x-0 top-0"
                style={{ height: 'var(--ds-header-feather-h)' }}
            />
            <div
                className="pointer-events-auto relative flex items-center justify-between gap-2 px-4 sm:px-6"
                style={{ height: 'var(--ds-header-h)' }}
            >
                <div className="flex min-w-0 flex-1 items-center gap-2">
                    {left}
                    {icon && <Icon name={icon} size={18} color="var(--ds-text-primary)" className="shrink-0" />}
                    {title && (
                        <span className="truncate text-sm font-medium leading-5 text-[var(--ds-text-primary)]">
                            {title}
                        </span>
                    )}
                </div>
                {right && <div className="flex shrink-0 items-center gap-1.5">{right}</div>}
            </div>
        </header>
    );
}

/**
 * Zone défilante avec fondus haut et/ou bas automatiques assortis à la couleur de surface.
 */
export const FadeScrollView = forwardRef(function FadeScrollView({
    fadeTop = true,
    fadeBottom = false,
    surfaceColor = 'var(--ds-surface-1)',
    topHeight = 18,
    bottomHeight = 20,
    variant = 'auto',
    containerClassName,
    className,
    children,
    ...rest
}, ref) {
    const scrollClass = variant === 'subtle' ? 'subtle-scroll' : variant === 'hidden' ? 'no-scrollbar' : 'chat-scroll';
    return (
        <div className={cn('relative flex min-h-0 flex-1 flex-col', containerClassName)}>
            <div
                ref={ref}
                className={cn('min-h-0 flex-1 overflow-y-auto overflow-x-hidden overscroll-contain', scrollClass, className)}
                {...rest}
            >
                {children}
            </div>
            {fadeTop && (
                <div
                    aria-hidden="true"
                    className="pointer-events-none absolute inset-x-0 top-0 z-10"
                    style={{
                        height: topHeight,
                        backgroundImage: `linear-gradient(to bottom, ${surfaceColor} 0%, transparent 100%)`,
                    }}
                />
            )}
            {fadeBottom && (
                <div
                    aria-hidden="true"
                    className="pointer-events-none absolute inset-x-0 bottom-0 z-10"
                    style={{
                        height: bottomHeight,
                        backgroundImage: `linear-gradient(to top, ${surfaceColor} 0%, transparent 100%)`,
                    }}
                />
            )}
        </div>
    );
});

/**
 * Carte canonique de la suite :
 * - `flat` (défaut) : filet interne 1 px à 10 % sans ombre portée (--ds-shadow-card-flat)
 * - `elevated` : élévation légère (--ds-shadow-panel-sm) uniquement pour ce qui flotte
 * - `tinted` : fond doux surface-0 avec filet plat
 */
export const Card = forwardRef(function Card({
    as: Component = 'section',
    variant = 'flat',
    padding,
    radius,
    className,
    style,
    children,
    ...rest
}, ref) {
    const bg = variant === 'tinted'
        ? 'var(--ds-surface-0)'
        : variant === 'elevated'
            ? 'var(--ds-surface-popover)'
            : 'var(--ds-surface-1)';
    const shadow = variant === 'elevated' ? 'var(--ds-shadow-panel-sm)' : 'var(--ds-shadow-card-flat)';

    return (
        <Component
            ref={ref}
            className={cn('text-[var(--ds-text-primary)]', className)}
            style={{
                borderRadius: radius !== undefined ? radius : 'var(--ds-radius-card)',
                padding: padding !== undefined ? padding : undefined,
                backgroundColor: bg,
                boxShadow: shadow,
                ...style,
            }}
            {...rest}
        >
            {children}
        </Component>
    );
});

/**
 * Bannière héro arrondie (14 px, fond --ds-surface-hero) avec emplacements leftPeek / rightPeek.
 */
export function HeroBanner({ title, height = 244, leftPeek, rightPeek, children, className, style }) {
    return (
        <div
            className={cn('relative flex w-full flex-col items-center overflow-hidden', className)}
            style={{
                minHeight: height,
                borderRadius: 'var(--ds-radius-menu)',
                backgroundColor: 'var(--ds-surface-hero)',
                ...style,
            }}
        >
            <div
                className="relative z-10 flex w-full flex-col items-center px-5 text-center"
                style={{ paddingTop: height >= 220 ? 48 : 28, paddingBottom: 24 }}
            >
                <h2
                    className="font-semibold tracking-[-0.015em] text-[var(--ds-text-primary)]"
                    style={{ fontSize: height >= 220 ? 20 : 18, lineHeight: '28px' }}
                >
                    {title}
                </h2>
                {children}
            </div>
            {leftPeek}
            {rightPeek}
        </div>
    );
}

/**
 * Tuile de galerie canonique (TileCard) :
 * - halo gris unifié --ds-tile-halo-hover (5 % / 6 %) autour de la vignette + du texte au survol
 * - vignette pure sans voile gris ni rebond vertical
 * - bouton `•••` carré blanc/popover 28×28 sans bordure au survol (align="start", auto-flip)
 * - titre 14 px à fondu droit progressif (.ds-fade-right) + clic droit AdaptiveContextMenu.
 */
export function TileCard({
    title,
    subtitle,
    pinned = false,
    thumbnail,
    menuContent,
    to,
    href,
    onPress,
    onClick,
    thumbHeight = 132,
    aspectRatio,
    badge,
    bottomRightPill,
    topLeftBadge,
    progress,
    muted = false,
    testId,
    className,
    footerExtra,
}) {
    const [hov, setHov] = useState(false);
    const [menuOpen, setMenuOpen] = useState(false);
    const [ctxAnchor, setCtxAnchor] = useState(null);

    const active = hov || menuOpen || Boolean(ctxAnchor);
    const handleAction = onPress || onClick;
    const pct = progress && progress.total > 0
        ? Math.min(100, Math.round((100 * progress.done) / progress.total))
        : null;

    const thumbBox = (
        <div
            className="relative w-full overflow-hidden"
            style={{
                height: aspectRatio ? undefined : thumbHeight,
                aspectRatio: aspectRatio || undefined,
                borderRadius: 'var(--ds-radius-tile)',
                border: '1px solid var(--ds-border-tile)',
                backgroundColor: 'var(--ds-surface-2)',
                boxShadow: 'var(--ds-shadow-tile)',
            }}
        >
            {thumbnail}
            {topLeftBadge && (
                <div className="pointer-events-none absolute left-2 top-2 z-10 flex items-center gap-1">
                    {topLeftBadge}
                </div>
            )}
            {bottomRightPill && (
                <span
                    className="pointer-events-none absolute bottom-2 right-2 z-10 inline-flex items-center gap-1 px-2 py-0.5 text-[12px] font-medium tabular-nums"
                    style={{
                        borderRadius: 'var(--ds-radius-xs)',
                        backgroundColor: 'var(--ds-surface-glass)',
                        backdropFilter: 'blur(8px)',
                        color: 'var(--ds-text-primary)',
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

    const wrapLink = (content, extraClass = '') => {
        if (to) {
            return <Link to={to} className={cn('block w-full text-left focus-visible:outline-none', extraClass)}>{content}</Link>;
        }
        if (href) {
            return <a href={href} target="_blank" rel="noreferrer" className={cn('block w-full text-left focus-visible:outline-none', extraClass)}>{content}</a>;
        }
        return <button type="button" onClick={handleAction} className={cn('block w-full text-left focus-visible:outline-none', extraClass)}>{content}</button>;
    };

    return (
        <article
            data-testid={testId}
            onPointerEnter={() => setHov(true)}
            onPointerLeave={() => {
                if (!menuOpen) setHov(false);
            }}
            onContextMenu={menuContent ? (e) => setCtxAnchor(createContextAnchor(e)) : undefined}
            className={cn('ds-rise relative flex min-w-0 flex-col', muted && 'opacity-65', className)}
            style={{
                padding: 6,
                margin: -6,
                borderRadius: 'var(--ds-radius-tile-halo)',
                backgroundColor: active ? 'var(--ds-tile-halo-hover)' : 'transparent',
                transition: 'background-color var(--ds-dur-hover) ease',
            }}
        >
            <div className="relative">
                {wrapLink(thumbBox)}

                {menuContent && (hov || menuOpen) && (
                    <div className="absolute right-2 top-2 z-15">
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
                                className="grid hit size-7 place-items-center transition-opacity"
                                style={{
                                    borderRadius: 'var(--ds-radius-base)',
                                    backgroundColor: 'var(--ds-surface-popover)',
                                    color: 'var(--ds-text-primary)',
                                    boxShadow: 'var(--ds-shadow-tile-more)',
                                }}
                            >
                                <IconDots size={16} stroke={1.5} aria-hidden="true" />
                            </button>
                        </ClickOutsidePopover>
                    </div>
                )}
            </div>

            <div className="flex min-w-0 flex-col gap-0.5 px-1.5 pb-1 pt-2.5">
                {wrapLink(
                    <div className="flex min-w-0 items-center gap-1">
                        {pinned && <IconPin size={12} stroke={1.5} className="shrink-0 text-[var(--ds-text-muted)]" aria-hidden="true" />}
                        <span className="ds-fade-right block w-0 min-w-full flex-1 overflow-hidden whitespace-nowrap text-sm font-normal leading-5 text-[var(--ds-text-primary)]">
                            {title}
                        </span>
                    </div>,
                )}
                {subtitle && (
                    <p className="truncate text-[13px] font-normal leading-[18px] text-[var(--ds-text-secondary)]">
                        {subtitle}
                    </p>
                )}
                {badge && <div className="pt-1">{badge}</div>}
                {footerExtra}
            </div>

            {menuContent && (
                <AdaptiveContextMenu anchor={ctxAnchor} onClose={() => setCtxAnchor(null)}>
                    {menuContent(() => setCtxAnchor(null))}
                </AdaptiveContextMenu>
            )}
        </article>
    );
}

export function Divider({ className, style }) {
    return (
        <div
            role="separator"
            className={className}
            style={{
                height: 1,
                backgroundColor: 'var(--ds-border-divider)',
                ...style,
            }}
        />
    );
}

export function ToastBanner({ message, className }) {
    if (!message) return null;
    return (
        <div
            role="status"
            aria-live="polite"
            className={cn('ds-pop pointer-events-none fixed bottom-16 left-1/2 z-[110] -translate-x-1/2 px-3.5 py-2 text-[13px] font-medium leading-[17px]', className)}
            style={{
                borderRadius: 'var(--ds-radius-full)',
                backgroundColor: 'var(--ds-fill-primary)',
                color: 'var(--ds-text-on-primary)',
                boxShadow: 'var(--ds-shadow-popover)',
            }}
        >
            {message}
        </div>
    );
}
