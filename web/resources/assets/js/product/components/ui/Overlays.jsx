import { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { IconChevronRight, IconX } from '@tabler/icons-react';
import { cn, giveFocusBack } from '../../lib/ui.js';
import { layerElement } from '../../ui/layer.js';
import { Icon } from './Icon';

export const POPOVER_MARGIN = 12;

function getPortalTarget() {
    if (typeof document === 'undefined') return null;
    return layerElement();
}

/**
 * Popover 100 % adaptatif en portail fixed :
 * - bascule automatique haut/bas et gauche/droite
 * - marge minimale >= 12 px des bords (ou d'un conteneur [data-popover-boundary="true"])
 * - fermeture au clic extérieur, sur Échap et au défilement hors champ.
 */
export function ClickOutsidePopover({
    open,
    onClose,
    children,
    popover,
    side = 'bottom',
    align = 'start',
    offset = 6,
    margin = POPOVER_MARGIN,
    className,
    popoverClassName,
    popoverStyle,
}) {
    const triggerRef = useRef(null);
    const popRef = useRef(null);
    const [pos, setPos] = useState({ left: -9999, top: -9999, origin: 'top left', ready: false });

    const computePos = useCallback((closeIfOffscreen = false) => {
        const trig = triggerRef.current;
        const pop = popRef.current;
        if (!trig || !pop || typeof trig.getBoundingClientRect !== 'function') return;

        const tr = trig.getBoundingClientRect();
        const pr = pop.getBoundingClientRect();
        const popW = pop.offsetWidth || pr.width;
        const popH = pop.offsetHeight || pr.height;
        if (popW === 0 || popH === 0) return;

        const boundaryEl = trig.closest?.('[data-popover-boundary="true"]');
        const bounds = boundaryEl
            ? boundaryEl.getBoundingClientRect()
            : { left: 0, top: 0, right: window.innerWidth, bottom: window.innerHeight };

        if (
            closeIfOffscreen
            && (tr.bottom < bounds.top - 8
                || tr.top > bounds.bottom + 8
                || tr.right < bounds.left - 8
                || tr.left > bounds.right + 8)
        ) {
            onClose();
            return;
        }

        const minX = bounds.left + margin;
        const maxX = bounds.right - margin;
        const minY = bounds.top + margin;
        const maxY = bounds.bottom - margin;

        const bottomY = tr.bottom + offset;
        const topY = tr.top - popH - offset;
        const fitsBottom = bottomY + popH <= maxY;
        const fitsTop = topY >= minY;
        const spaceBelow = maxY - tr.bottom;
        const spaceAbove = tr.top - minY;

        let actualSide = side;
        let top = bottomY;
        if (side === 'bottom') {
            if (fitsBottom) {
                actualSide = 'bottom';
                top = bottomY;
            } else if (fitsTop || spaceAbove > spaceBelow) {
                actualSide = 'top';
                top = topY;
            }
        } else if (fitsTop) {
            actualSide = 'top';
            top = topY;
        } else if (fitsBottom || spaceBelow > spaceAbove) {
            actualSide = 'bottom';
            top = bottomY;
        } else {
            actualSide = 'top';
            top = topY;
        }
        top = Math.max(minY, Math.min(top, Math.max(minY, maxY - popH)));

        const startX = tr.left;
        const endX = tr.right - popW;
        const centerX = tr.left + tr.width / 2 - popW / 2;
        const fitsStart = startX >= minX && startX + popW <= maxX;
        const fitsEnd = endX >= minX && endX + popW <= maxX;
        const fitsCenter = centerX >= minX && centerX + popW <= maxX;

        const startOverflow = Math.max(0, minX - startX) + Math.max(0, startX + popW - maxX);
        const endOverflow = Math.max(0, minX - endX) + Math.max(0, endX + popW - maxX);

        let actualAlign = align;
        let left = startX;
        if (align === 'start') {
            if (fitsStart) {
                actualAlign = 'start';
                left = startX;
            } else if (fitsEnd || endOverflow < startOverflow) {
                actualAlign = 'end';
                left = endX;
            }
        } else if (align === 'end') {
            if (fitsEnd) {
                actualAlign = 'end';
                left = endX;
            } else if (fitsStart || startOverflow < endOverflow) {
                actualAlign = 'start';
                left = startX;
            } else {
                actualAlign = 'end';
                left = endX;
            }
        } else if (fitsCenter) {
            actualAlign = 'center';
            left = centerX;
        } else if (fitsStart) {
            actualAlign = 'start';
            left = startX;
        } else if (fitsEnd) {
            actualAlign = 'end';
            left = endX;
        } else {
            actualAlign = 'center';
            left = centerX;
        }
        left = Math.max(minX, Math.min(left, Math.max(minX, maxX - popW)));

        const originY = actualSide === 'bottom' ? 'top' : 'bottom';
        const originX = actualAlign === 'start' ? 'left' : actualAlign === 'end' ? 'right' : 'center';
        setPos({
            left: Math.round(left),
            top: Math.round(top),
            origin: `${originY} ${originX}`,
            ready: true,
        });
    }, [side, align, offset, margin, onClose]);

    useLayoutEffect(() => {
        if (!open) {
            setPos((prev) => (prev.ready ? { left: -9999, top: -9999, origin: 'top left', ready: false } : prev));
            return undefined;
        }
        computePos(false);
        const raf = window.requestAnimationFrame(() => computePos(false));
        return () => window.cancelAnimationFrame(raf);
    }, [open, computePos]);

    useEffect(() => {
        if (!open) return undefined;
        const onPointerDown = (e) => {
            const target = e.target;
            if (triggerRef.current?.contains?.(target)) return;
            if (popRef.current?.contains?.(target)) return;
            if (target?.closest?.('[data-context-menu-tree="true"]')) return;
            onClose();
        };
        const onKey = (e) => {
            if (e.key === 'Escape') {
                e.preventDefault(); // Handled here: nothing under the menu reacts to it.
                onClose();
            }
        };
        const onResize = () => computePos(false);
        const onScroll = () => computePos(true);

        document.addEventListener('mousedown', onPointerDown, true);
        document.addEventListener('touchstart', onPointerDown, true);
        window.addEventListener('keydown', onKey, true);
        window.addEventListener('resize', onResize);
        window.addEventListener('scroll', onScroll, true);
        return () => {
            document.removeEventListener('mousedown', onPointerDown, true);
            document.removeEventListener('touchstart', onPointerDown, true);
            window.removeEventListener('keydown', onKey, true);
            window.removeEventListener('resize', onResize);
            window.removeEventListener('scroll', onScroll, true);
        };
    }, [open, onClose, computePos]);

    const target = getPortalTarget();
    const popoverNode = open ? (
        <div
            ref={popRef}
            data-context-menu-tree="true"
            className={cn(pos.ready && 'ds-pop', popoverClassName)}
            style={{
                position: 'fixed',
                left: pos.left,
                top: pos.top,
                zIndex: 9999,
                opacity: pos.ready ? 1 : 0,
                pointerEvents: pos.ready ? 'auto' : 'none',
                transformOrigin: pos.origin,
                ...popoverStyle,
            }}
        >
            {popover}
        </div>
    ) : null;

    return (
        <div ref={triggerRef} className={cn('relative inline-flex', className)}>
            {children}
            {popoverNode && (target ? createPortal(popoverNode, target) : popoverNode)}
        </div>
    );
}

/** Crée une ancre de menu contextuel à partir d'un événement onContextMenu. */
export function createContextAnchor(e) {
    e.preventDefault();
    e.stopPropagation();
    const boundaryEl = e.currentTarget?.closest?.('[data-popover-boundary="true"]') || null;
    return { x: e.clientX, y: e.clientY, boundaryEl };
}

/**
 * Menu contextuel adaptatif ancré au pointeur (clic droit onContextMenu).
 * Portail fixed, bascule auto 4 directions, marge >= 12 px, remplace tout menu ouvert.
 */
export function AdaptiveContextMenu({ anchor, onClose, children, margin = POPOVER_MARGIN }) {
    const menuRef = useRef(null);
    const [pos, setPos] = useState({ left: -9999, top: -9999, origin: 'top left', ready: false });

    const computePos = useCallback(() => {
        if (!anchor) return;
        const pop = menuRef.current;
        if (!pop) return;
        const pr = pop.getBoundingClientRect();
        const popW = pop.offsetWidth || pr.width;
        const popH = pop.offsetHeight || pr.height;
        if (popW === 0 || popH === 0) return;

        const bounds = anchor.boundaryEl
            ? anchor.boundaryEl.getBoundingClientRect()
            : { left: 0, top: 0, right: window.innerWidth, bottom: window.innerHeight };

        const minX = bounds.left + margin;
        const maxX = bounds.right - margin;
        const minY = bounds.top + margin;
        const maxY = bounds.bottom - margin;

        const flipX = anchor.x + popW > maxX && anchor.x - popW >= minX;
        const flipY = anchor.y + popH > maxY && anchor.y - popH >= minY;

        const rawLeft = flipX ? anchor.x - popW : anchor.x;
        const rawTop = flipY ? anchor.y - popH : anchor.y;

        const left = Math.max(minX, Math.min(rawLeft, Math.max(minX, maxX - popW)));
        const top = Math.max(minY, Math.min(rawTop, Math.max(minY, maxY - popH)));

        setPos({
            left: Math.round(left),
            top: Math.round(top),
            origin: `${flipY ? 'bottom' : 'top'} ${flipX ? 'right' : 'left'}`,
            ready: true,
        });
    }, [anchor, margin]);

    useLayoutEffect(() => {
        if (!anchor) {
            setPos((prev) => (prev.ready ? { left: -9999, top: -9999, origin: 'top left', ready: false } : prev));
            return undefined;
        }
        computePos();
        const raf = window.requestAnimationFrame(computePos);
        return () => window.cancelAnimationFrame(raf);
    }, [anchor, computePos]);

    useEffect(() => {
        if (!anchor) return undefined;
        const isInsideMenuTree = (target) => Boolean(target?.closest?.('[data-context-menu-tree="true"]'));
        const onPointerDown = (e) => {
            if (isInsideMenuTree(e.target)) return;
            onClose();
        };
        const onOutsideContext = (e) => {
            if (isInsideMenuTree(e.target)) return;
            onClose();
        };
        const onKey = (e) => {
            if (e.key === 'Escape') {
                e.preventDefault(); // Handled here: nothing under the menu reacts to it.
                onClose();
            }
        };
        const onScrollOrResize = () => onClose();

        document.addEventListener('mousedown', onPointerDown, true);
        document.addEventListener('touchstart', onPointerDown, true);
        document.addEventListener('contextmenu', onOutsideContext, true);
        window.addEventListener('keydown', onKey, true);
        window.addEventListener('resize', onScrollOrResize);
        window.addEventListener('scroll', onScrollOrResize, true);
        return () => {
            document.removeEventListener('mousedown', onPointerDown, true);
            document.removeEventListener('touchstart', onPointerDown, true);
            document.removeEventListener('contextmenu', onOutsideContext, true);
            window.removeEventListener('keydown', onKey, true);
            window.removeEventListener('resize', onScrollOrResize);
            window.removeEventListener('scroll', onScrollOrResize, true);
        };
    }, [anchor, onClose]);

    if (!anchor) return null;

    const target = getPortalTarget();
    const node = (
        <div
            ref={menuRef}
            data-context-menu-tree="true"
            onContextMenu={(e) => {
                e.preventDefault();
                e.stopPropagation();
            }}
            className={cn(pos.ready && 'ds-pop')}
            style={{
                position: 'fixed',
                left: pos.left,
                top: pos.top,
                zIndex: 10000,
                opacity: pos.ready ? 1 : 0,
                pointerEvents: pos.ready ? 'auto' : 'none',
                transformOrigin: pos.origin,
            }}
        >
            {children}
        </div>
    );

    return target ? createPortal(node, target) : node;
}

/**
 * Conteneur unique de menu de la suite (border-radius: 14 px, padding: 6 px, shadowPopover).
 */
export function MenuPanel({ children, minWidth = 196, className, style, ...rest }) {
    return (
        <div
            role="menu"
            className={cn('chat-scroll max-h-[min(70vh,28rem)] overflow-y-auto overscroll-contain', className)}
            style={{
                backgroundColor: 'var(--ds-surface-popover)',
                borderRadius: 'var(--ds-radius-menu)',
                padding: 6,
                minWidth,
                maxWidth: 320,
                boxShadow: 'var(--ds-shadow-popover)',
                color: 'var(--ds-text-primary)',
                ...style,
            }}
            {...rest}
        >
            {children}
        </div>
    );
}

/**
 * Ligne de menu unifiée (28 px texte seul, 34 px avec icône Tabler 16 px à gauche,
 * sous-menu adaptatif qui bascule à gauche près du bord droit, variante danger rouge plein au survol).
 */
export function MenuRowItem({
    label,
    leftIcon,
    icon: IconComp,
    rightHint,
    rightIcon,
    danger = false,
    disabled = false,
    submenu,
    onPress,
    onClick,
    className,
    ...rest
}) {
    const rowRef = useRef(null);
    const subRef = useRef(null);
    const closeTimer = useRef(null);
    const [hov, setHov] = useState(false);
    const [subOpen, setSubOpen] = useState(false);
    const [subPos, setSubPos] = useState({ left: -9999, top: -9999, origin: 'top left', ready: false });

    const clearCloseTimer = () => {
        if (closeTimer.current) {
            clearTimeout(closeTimer.current);
            closeTimer.current = null;
        }
    };
    const scheduleCloseSub = () => {
        clearCloseTimer();
        closeTimer.current = setTimeout(() => setSubOpen(false), 130);
    };

    useEffect(() => () => clearCloseTimer(), []);

    useLayoutEffect(() => {
        if (!subOpen || !submenu) {
            setSubPos((prev) => (prev.ready ? { left: -9999, top: -9999, origin: 'top left', ready: false } : prev));
            return undefined;
        }
        const row = rowRef.current;
        const sub = subRef.current;
        if (!row || !sub) return undefined;

        const positionSub = () => {
            const rr = row.getBoundingClientRect();
            const sr = sub.getBoundingClientRect();
            const subW = sub.offsetWidth || sr.width;
            const subH = sub.offsetHeight || sr.height;
            if (subW === 0 || subH === 0) return;

            const boundaryEl = row.closest?.('[data-popover-boundary="true"]');
            const bounds = boundaryEl
                ? boundaryEl.getBoundingClientRect()
                : { left: 0, top: 0, right: window.innerWidth, bottom: window.innerHeight };
            const margin = POPOVER_MARGIN;
            const minX = bounds.left + margin;
            const maxX = bounds.right - margin;
            const minY = bounds.top + margin;
            const maxY = bounds.bottom - margin;
            const openLeft = rr.right + 6 + subW > maxX && rr.left - 6 - subW >= minX;
            const rawLeft = openLeft ? rr.left - subW - 6 : rr.right + 6;
            const left = Math.max(minX, Math.min(rawLeft, Math.max(minX, maxX - subW)));
            const top = Math.max(minY, Math.min(rr.top - 6, Math.max(minY, maxY - subH)));
            setSubPos({
                left: Math.round(left),
                top: Math.round(top),
                origin: openLeft ? 'top right' : 'top left',
                ready: true,
            });
        };

        positionSub();
        const raf = window.requestAnimationFrame(positionSub);
        return () => window.cancelAnimationFrame(raf);
    }, [subOpen, submenu]);

    const active = !disabled && (hov || subOpen);
    const hasLeft = Boolean(leftIcon || IconComp);
    const fg = danger
        ? (active ? 'var(--ds-on-brand)' : 'var(--ds-danger)')
        : 'var(--ds-text-primary)';
    const bg = active
        ? (danger ? 'var(--ds-danger)' : 'var(--ds-fill-ghost-selected)')
        : 'transparent';

    const target = getPortalTarget();
    const subNode = subOpen && submenu ? (
        <div
            ref={subRef}
            data-context-menu-tree="true"
            onPointerEnter={() => {
                clearCloseTimer();
                setSubOpen(true);
            }}
            onPointerLeave={scheduleCloseSub}
            onContextMenu={(e) => {
                e.preventDefault();
                e.stopPropagation();
            }}
            className={cn(subPos.ready && 'ds-pop')}
            style={{
                position: 'fixed',
                left: subPos.left,
                top: subPos.top,
                zIndex: 10001,
                opacity: subPos.ready ? 1 : 0,
                pointerEvents: subPos.ready ? 'auto' : 'none',
                transformOrigin: subPos.origin,
            }}
        >
            {submenu}
        </div>
    ) : null;

    const handleTrigger = (e) => {
        if (disabled) return;
        if (submenu) {
            clearCloseTimer();
            setSubOpen((v) => !v);
            return;
        }
        onPress?.(e);
        onClick?.(e);
    };

    return (
        <>
            <button
                ref={rowRef}
                type="button"
                role="menuitem"
                disabled={disabled}
                onClick={handleTrigger}
                onPointerEnter={() => {
                    if (disabled) return;
                    setHov(true);
                    if (submenu) {
                        clearCloseTimer();
                        setSubOpen(true);
                    }
                }}
                onPointerLeave={() => {
                    setHov(false);
                    if (submenu) scheduleCloseSub();
                }}
                className={cn(
                    'flex w-full items-center justify-between gap-3.5 text-left transition-[background-color,color] duration-100 disabled:pointer-events-none disabled:opacity-45',
                    className,
                )}
                style={{
                    height: hasLeft ? 'var(--ds-menu-icon-row-h)' : 'var(--ds-menu-row-h)',
                    paddingInline: 10,
                    borderRadius: 'var(--ds-radius-base)',
                    backgroundColor: bg,
                    color: fg,
                    fontSize: hasLeft ? 14 : 13.5,
                    lineHeight: '20px',
                    fontWeight: 400,
                }}
                {...rest}
            >
                <span className="flex min-w-0 flex-1 items-center gap-2.5">
                    {leftIcon && <Icon name={leftIcon} size={16} color={fg} className="shrink-0" />}
                    {!leftIcon && IconComp && <IconComp size={16} stroke={1.5} className="shrink-0" style={{ color: fg }} aria-hidden="true" />}
                    <span className="truncate">{label}</span>
                </span>
                {(rightHint || submenu || rightIcon) && (
                    <span className="flex shrink-0 items-center gap-1" style={{ color: danger && active ? 'var(--ds-on-brand)' : 'var(--ds-text-secondary)' }}>
                        {rightHint && <span className="text-xs leading-4">{rightHint}</span>}
                        {rightIcon
                            ? <Icon name={rightIcon} size={14} color={danger && active ? 'var(--ds-on-brand)' : 'var(--ds-text-secondary)'} />
                            : submenu && <IconChevronRight size={14} stroke={1.5} aria-hidden="true" />}
                    </span>
                )}
            </button>
            {subNode && (target ? createPortal(subNode, target) : subNode)}
        </>
    );
}

export function MenuDivider({ className }) {
    return (
        <div
            role="separator"
            className={className}
            style={{
                height: 1,
                marginInline: 10,
                marginBlock: 4,
                backgroundColor: 'var(--ds-border-divider)',
            }}
        />
    );
}

export function MenuFooter({ text, className }) {
    return (
        <div
            className={className}
            style={{
                paddingInline: 10,
                paddingBlock: 4,
                fontSize: 13,
                lineHeight: '18px',
                fontWeight: 500,
                color: 'var(--ds-text-secondary)',
            }}
        >
            {text}
        </div>
    );
}

/** Those the server keeps: nothing offered here is lost on reload. */
export const QUICK_REACTIONS = ['👍', '👎'];

export function QuickReactionBar({ activeEmojis = [], onSelect, className }) {
    return (
        <div
            className={cn('inline-flex items-center gap-0.5 p-1', className)}
            style={{
                borderRadius: 'var(--ds-radius-card)',
                backgroundColor: 'var(--ds-surface-popover)',
                boxShadow: 'var(--ds-shadow-popover)',
            }}
        >
            {QUICK_REACTIONS.map((emoji) => {
                const selected = activeEmojis.includes(emoji);
                return (
                    <button
                        key={emoji}
                        type="button"
                        aria-label={`Réagir avec ${emoji}`}
                        onClick={() => onSelect?.(emoji)}
                        className="grid hit size-8 place-items-center text-base leading-none transition-[background-color,transform] duration-100 hover:scale-110"
                        style={{
                            borderRadius: 'var(--ds-radius-base)',
                            backgroundColor: selected ? 'var(--ds-fill-ghost-selected)' : 'transparent',
                        }}
                    >
                        {emoji}
                    </button>
                );
            })}
        </div>
    );
}

/**
 * Ce qui fait apparaître la pilule d'une bulle : la souris, le clavier qui entre dedans, ou son menu ouvert.
 * Un menu qui se ferme disparaît sous la souris sans que le navigateur annonce de sortie : on relit alors l'état réel.
 */
export function usePill(menuOpen) {
    const ref = useRef(null);
    const [over, setOver] = useState(false);
    useEffect(() => {
        if (!menuOpen) {
            setOver(Boolean(ref.current?.matches(':hover, :focus-within')));
        }
    }, [menuOpen]);
    return [over || menuOpen, {
        ref,
        onMouseEnter: () => setOver(true),
        onMouseLeave: () => setOver(false),
        onFocus: () => setOver(true),
        onBlur: (e) => {
            if (!e.currentTarget.contains(e.relatedTarget)) {
                setOver(false);
            }
        },
    }];
}

/**
 * Pilule d'actions flottante : à côté de la bulle quand il y a la place, sinon à cheval sur son bord haut.
 * Elle reste toujours dans la partie visible du fil ([data-thread-bounds="true"] et son défilement .chat-scroll).
 */
export function AdaptiveHoverPill({ side = 'agent', boundaryAttr = 'data-thread-bounds', children, className }) {
    const pillRef = useRef(null);
    const [pos, setPos] = useState({ left: 0, top: 0, ready: false });

    const compute = useCallback(() => {
        const el = pillRef.current;
        const parent = el?.parentElement;
        if (!el || !parent) return;

        const br = parent.getBoundingClientRect();
        const pillW = el.offsetWidth || el.getBoundingClientRect().width || 88;
        const pillH = el.offsetHeight || el.getBoundingClientRect().height || 32;

        const container = parent.closest?.(`[${boundaryAttr}="true"]`);
        const bounds = container
            ? container.getBoundingClientRect()
            : { left: 0, top: 0, right: window.innerWidth, bottom: window.innerHeight };

        const view = parent.closest?.('.chat-scroll')?.getBoundingClientRect() || bounds;
        const beside = side === 'user' ? br.left - bounds.left - 8 >= pillW : bounds.right - br.right - 8 >= pillW;
        const left = beside ? (side === 'user' ? -pillW : br.width) : (side === 'user' ? br.width - pillW : Math.max(0, br.width - pillW));

        // 28 px and 44 px: the fades of the header and of the composer.
        const wished = !beside ? br.top - pillH + 12 : br.height < pillH * 1.6 ? br.top + (br.height - pillH) / 2 : br.top;
        const top = Math.max(view.top + 28, Math.min(wished, view.bottom - 44 - pillH));
        setPos({ left: Math.round(left), top: Math.round(top - br.top), ready: true });
    }, [side, boundaryAttr]);

    useLayoutEffect(() => {
        compute();
        const raf = window.requestAnimationFrame(compute);
        window.addEventListener('resize', compute);
        window.addEventListener('scroll', compute, true);
        return () => {
            window.cancelAnimationFrame(raf);
            window.removeEventListener('resize', compute);
            window.removeEventListener('scroll', compute, true);
        };
    }, [compute]);

    return (
        <div
            ref={pillRef}
            // The margin belongs to the pill: the mouse crosses it without leaving the bubble.
            className={cn('absolute z-40 px-1.5', className)}
            style={{ left: pos.left, top: pos.top, opacity: pos.ready ? 1 : 0 }}
        >
            <div
                className={cn('inline-flex items-center gap-1 whitespace-nowrap p-1', pos.ready && 'ds-pop')}
                style={{
                    borderRadius: 'var(--ds-radius-card)',
                    backgroundColor: 'var(--ds-surface-popover)',
                    boxShadow: 'var(--ds-shadow-popover)',
                    border: '1px solid var(--ds-border)',
                }}
            >
                {children}
            </div>
        </div>
    );
}

/**
 * Boîte de dialogue centrée canonique (border-radius: 14 px, shadowPopover, scrim, fermeture clic fond et Échap).
 */
export function ModalShell({ open, onClose, title, description, width = 680, maxHeight = '86vh', children, className }) {
    const panel = useRef(null);
    // The cursor comes in the box, and goes back where it was.
    const before = useRef(null);
    if (!open || before.current === null) {
        before.current = document.activeElement;
    }
    useEffect(() => {
        if (!open) return undefined;
        if (!panel.current?.contains(document.activeElement)) {
            panel.current?.focus({ preventScroll: true });
        }
        return () => giveFocusBack(before.current);
    }, [open]);
    useEffect(() => {
        if (!open) return undefined;
        const onKey = (e) => {
            if (e.key === 'Escape') {
                e.preventDefault();
                onClose?.();
            }
        };
        window.addEventListener('keydown', onKey, true);
        return () => window.removeEventListener('keydown', onKey, true);
    }, [open, onClose]);

    if (!open) return null;

    const target = getPortalTarget();
    const modalNode = (
        <div
            role="dialog"
            aria-modal="true"
            aria-label={title || undefined}
            className="motion-fade fixed inset-0 z-[100] flex items-center justify-center p-4"
            style={{ backgroundColor: 'var(--ds-scrim)' }}
            onMouseDown={(e) => {
                if (e.target === e.currentTarget) onClose?.();
            }}
        >
            <div
                ref={panel}
                tabIndex={-1}
                className={cn('ds-pop subtle-scroll relative flex w-full flex-col overflow-hidden focus:outline-none', className)}
                style={{
                    maxWidth: width,
                    maxHeight,
                    borderRadius: 'var(--ds-radius-menu)',
                    backgroundColor: 'var(--ds-surface-popover)',
                    color: 'var(--ds-text-primary)',
                    boxShadow: 'var(--ds-shadow-popover)',
                }}
            >
                {(title || description) && (
                    <div className="flex items-start justify-between gap-4 px-6 pb-2 pt-5">
                        <div className="min-w-0">
                            {title && <h2 className="text-[20px] font-semibold leading-[26px] tracking-[-0.01em] text-[var(--ds-text-primary)]">{title}</h2>}
                            {description && <p className="mt-1 text-[13.5px] leading-5 text-[var(--ds-text-secondary)]">{description}</p>}
                        </div>
                        {onClose && (
                            <button
                                type="button"
                                onClick={onClose}
                                aria-label="Fermer"
                                className="inline-flex hit size-7 shrink-0 items-center justify-center rounded-md text-[var(--ds-text-secondary)] transition-colors hover:bg-[var(--ds-fill-ghost-hover)] hover:text-[var(--ds-text-primary)]"
                            >
                                <IconX size={16} stroke={1.5} aria-hidden="true" />
                            </button>
                        )}
                    </div>
                )}
                <div className="subtle-scroll min-h-0 flex-1 overflow-y-auto px-6 pb-5 pt-2">
                    {children}
                </div>
            </div>
        </div>
    );

    return target ? createPortal(modalNode, target) : modalNode;
}
