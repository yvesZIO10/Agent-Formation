import { cloneElement, isValidElement, useCallback, useEffect, useId, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { cn } from '../lib';

const GAP = 8;
const MARGIN = 12;
const DEFAULT_DELAY = 240;

function computePlacement(anchor, box, side) {
    const clampX = (x) => Math.min(Math.max(x, MARGIN), Math.max(MARGIN, window.innerWidth - box.width - MARGIN));
    const clampY = (y) => Math.min(Math.max(y, MARGIN), Math.max(MARGIN, window.innerHeight - box.height - MARGIN));

    if (side === 'right' || side === 'left') {
        const right = anchor.right + GAP;
        const left = anchor.left - GAP - box.width;
        const fitsRight = right + box.width <= window.innerWidth - MARGIN;
        const fitsLeft = left >= MARGIN;
        const resolved = side === 'right'
            ? (fitsRight || !fitsLeft ? 'right' : 'left')
            : (fitsLeft || !fitsRight ? 'left' : 'right');
        return {
            top: clampY(anchor.top + anchor.height / 2 - box.height / 2),
            left: resolved === 'right' ? clampX(right) : clampX(left),
            side: resolved,
        };
    }

    const below = anchor.bottom + GAP;
    const above = anchor.top - GAP - box.height;
    const fitsBelow = below + box.height <= window.innerHeight - MARGIN;
    const fitsAbove = above >= MARGIN;
    const resolved = side === 'top'
        ? (fitsAbove || !fitsBelow ? 'top' : 'bottom')
        : (fitsBelow || !fitsAbove ? 'bottom' : 'top');

    return {
        top: resolved === 'top' ? clampY(above) : clampY(below),
        left: clampX(anchor.left + anchor.width / 2 - box.width / 2),
        side: resolved,
    };
}

function closedTransform(side) {
    if (side === 'top') return 'translate3d(0, 4px, 0)';
    if (side === 'bottom') return 'translate3d(0, -4px, 0)';
    if (side === 'left') return 'translate3d(4px, 0, 0)';
    if (side === 'right') return 'translate3d(-4px, 0, 0)';
    return 'translate3d(0, 0, 0)';
}

/**
 * Shared floating bubble rendered in a top-layer portal (or the active fullscreen element)
 * so no card, sidebar, dialog, or scroll container ever clips it.
 */
function TooltipBubble({ anchor, label, side = 'bottom', shortcut = null, id, className }) {
    const tip = useRef(null);
    const [place, setPlace] = useState(null);

    useLayoutEffect(() => {
        if (!anchor || !tip.current) {
            setPlace(null);
            return;
        }
        const box = tip.current.getBoundingClientRect();
        setPlace(computePlacement(anchor, box, side));
    }, [anchor, label, side, shortcut]);

    if (!anchor || !label) {
        return null;
    }

    const portalTarget = (typeof document !== 'undefined' && document.fullscreenElement) || document.body;
    const ready = place !== null;

    return createPortal(
        <span
            ref={tip}
            id={id}
            role="tooltip"
            className={cn(
                'pointer-events-none fixed z-[120] inline-flex w-max max-w-[min(22rem,calc(100vw-24px))] items-center gap-1.5 rounded-[var(--ds-radius-base)] bg-[var(--ds-fill-primary)] px-2.5 py-1.5 text-left text-xs font-medium leading-snug text-[var(--ds-text-on-primary)] shadow-[var(--ds-shadow-popover)] transition-[opacity,transform] duration-[var(--ds-dur-hover)] ease-out',
                className,
            )}
            style={{
                top: ready ? place.top : -9999,
                left: ready ? place.left : -9999,
                opacity: ready ? 1 : 0,
                transform: ready ? 'translate3d(0, 0, 0)' : closedTransform(side),
            }}
        >
            <span className="min-w-0 break-words">{label}</span>
            {shortcut?.length > 0 && (
                <span className="inline-flex shrink-0 items-center gap-1">
                    {shortcut.map((key) => (
                        <kbd key={key} className="rounded-[4px] bg-[var(--ds-fill-secondary)] px-1 font-sans text-[11px] leading-4 opacity-85">{key}</kbd>
                    ))}
                </span>
            )}
        </span>,
        portalTarget,
    );
}

/**
 * Project-wide tooltip primitive (docs/DESIGN.md):
 * - Drawn in a portal above the whole UI (and inside native fullscreen video containers).
 * - Supports top / bottom / left / right with automatic viewport flip & clamping.
 * - Wraps long descriptions cleanly instead of overflowing off-screen.
 * - Handles disabled buttons automatically (browser suppresses pointer events on disabled controls).
 * - Dismisses on scroll, resize, click, blur, Escape, or unmount — zero native browser tooltips.
 */
export function Tooltip({
    label,
    side = 'bottom',
    shortcut = null,
    delay = DEFAULT_DELAY,
    disabled = false,
    className,
    wrapperClassName,
    children,
}) {
    const [anchor, setAnchor] = useState(null);
    const timer = useRef(null);
    const id = useId();

    const hide = useCallback(() => {
        clearTimeout(timer.current);
        setAnchor(null);
    }, []);

    const show = useCallback((target) => {
        if (!target) {
            return;
        }
        clearTimeout(timer.current);
        timer.current = setTimeout(() => {
            if (target.isConnected) {
                setAnchor(target.getBoundingClientRect());
            }
        }, delay);
    }, [delay]);

    useEffect(() => () => clearTimeout(timer.current), []);

    useEffect(() => {
        if (!label || disabled) {
            hide();
        }
    }, [label, disabled, hide]);

    useEffect(() => {
        if (!anchor) {
            return undefined;
        }
        const onKey = (e) => {
            if (e.key === 'Escape') {
                hide();
            }
        };
        window.addEventListener('scroll', hide, true);
        window.addEventListener('resize', hide);
        window.addEventListener('pointerdown', hide, true);
        window.addEventListener('keydown', onKey);
        return () => {
            window.removeEventListener('scroll', hide, true);
            window.removeEventListener('resize', hide);
            window.removeEventListener('pointerdown', hide, true);
            window.removeEventListener('keydown', onKey);
        };
    }, [anchor, hide]);

    if (!isValidElement(children)) {
        return children;
    }

    if (!label || disabled) {
        return children.props?.title !== undefined ? cloneElement(children, { title: undefined }) : children;
    }

    const childDisabled = Boolean(children.props?.disabled);
    const describedBy = anchor
        ? [children.props['aria-describedby'], id].filter(Boolean).join(' ')
        : children.props['aria-describedby'];

    if (childDisabled) {
        const fullWidth = /\bw-full\b/.test(String(children.props?.className || ''));
        return (
            <>
                <span
                    className={cn(fullWidth ? 'block w-full' : 'inline-flex max-w-full', 'cursor-not-allowed', wrapperClassName)}
                    aria-describedby={describedBy}
                    onMouseEnter={(e) => show(e.currentTarget)}
                    onMouseLeave={hide}
                >
                    {cloneElement(children, {
                        title: undefined,
                        className: cn(children.props.className, 'pointer-events-none'),
                    })}
                </span>
                <TooltipBubble anchor={anchor} label={label} side={side} shortcut={shortcut} id={id} className={className} />
            </>
        );
    }

    const handlers = {
        title: undefined,
        'aria-describedby': describedBy,
        onMouseEnter: (e) => { children.props.onMouseEnter?.(e); show(e.currentTarget); },
        onMouseLeave: (e) => { children.props.onMouseLeave?.(e); hide(); },
        onFocus: (e) => {
            children.props.onFocus?.(e);
            if (e.currentTarget.matches?.(':focus-visible')) {
                show(e.currentTarget);
            }
        },
        onBlur: (e) => { children.props.onBlur?.(e); hide(); },
        onClick: (e) => { children.props.onClick?.(e); hide(); },
    };

    return (
        <>
            {cloneElement(children, handlers)}
            <TooltipBubble anchor={anchor} label={label} side={side} shortcut={shortcut} id={id} className={className} />
        </>
    );
}

/**
 * Global delegated tooltip host mounted once in App (main.jsx).
 * Enables raw/injected HTML (such as inline Markdown [1] citation pills) to use the exact same
 * Tooltip primitive via `data-tooltip="..."` and optional `data-tooltip-side="top|bottom|left|right"`,
 * eliminating native browser `title` popups everywhere.
 */
export function TooltipHost() {
    const [state, setState] = useState(null);
    const activeEl = useRef(null);
    const timer = useRef(null);
    const id = useId();

    useEffect(() => {
        const detachAria = () => {
            const el = activeEl.current;
            if (el && el.getAttribute('aria-describedby') === id) {
                el.removeAttribute('aria-describedby');
            }
        };

        const hide = () => {
            clearTimeout(timer.current);
            detachAria();
            activeEl.current = null;
            setState(null);
        };

        const schedule = (el) => {
            const label = el?.getAttribute?.('data-tooltip');
            if (!label) {
                hide();
                return;
            }
            if (activeEl.current === el) {
                return;
            }
            detachAria();
            clearTimeout(timer.current);
            activeEl.current = el;
            const side = el.getAttribute('data-tooltip-side') || 'top';
            const customDelay = Number(el.getAttribute('data-tooltip-delay'));
            const wait = Number.isFinite(customDelay) && customDelay >= 0 ? customDelay : 160;
            timer.current = setTimeout(() => {
                if (activeEl.current !== el || !el.isConnected) {
                    return;
                }
                if (!el.getAttribute('aria-describedby')) {
                    el.setAttribute('aria-describedby', id);
                }
                setState({ anchor: el.getBoundingClientRect(), label, side });
            }, wait);
        };

        const findTarget = (node) => (node instanceof Element ? node.closest('[data-tooltip]') : null);

        const onMouseOver = (e) => {
            const target = findTarget(e.target);
            if (!target) {
                if (activeEl.current) {
                    hide();
                }
                return;
            }
            schedule(target);
        };

        const onMouseOut = (e) => {
            const current = activeEl.current;
            if (!current) {
                return;
            }
            const next = e.relatedTarget;
            if (next instanceof Node && current.contains(next)) {
                return;
            }
            hide();
        };

        const onFocusIn = (e) => {
            const target = findTarget(e.target);
            if (target && target.matches?.(':focus-visible')) {
                schedule(target);
            }
        };

        const onFocusOut = () => hide();
        const onKeyDown = (e) => {
            if (e.key === 'Escape') {
                hide();
            }
        };

        document.addEventListener('mouseover', onMouseOver, true);
        document.addEventListener('mouseout', onMouseOut, true);
        document.addEventListener('focusin', onFocusIn, true);
        document.addEventListener('focusout', onFocusOut, true);
        document.addEventListener('pointerdown', hide, true);
        document.addEventListener('click', hide, true);
        window.addEventListener('scroll', hide, true);
        window.addEventListener('resize', hide);
        window.addEventListener('keydown', onKeyDown);

        return () => {
            clearTimeout(timer.current);
            detachAria();
            document.removeEventListener('mouseover', onMouseOver, true);
            document.removeEventListener('mouseout', onMouseOut, true);
            document.removeEventListener('focusin', onFocusIn, true);
            document.removeEventListener('focusout', onFocusOut, true);
            document.removeEventListener('pointerdown', hide, true);
            document.removeEventListener('click', hide, true);
            window.removeEventListener('scroll', hide, true);
            window.removeEventListener('resize', hide);
            window.removeEventListener('keydown', onKeyDown);
        };
    }, [id]);

    return (
        <TooltipBubble
            anchor={state?.anchor || null}
            label={state?.label || null}
            side={state?.side || 'top'}
            id={id}
        />
    );
}
