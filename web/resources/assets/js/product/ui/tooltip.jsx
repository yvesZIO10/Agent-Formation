import { cloneElement, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';

const GAP = 8;
const MARGIN = 8;

/**
 * The tooltip of the platform (docs/DESIGN.md): drawn above the whole page, so
 * no sidebar or card cuts it, below its element when there is room, above it
 * otherwise, and always inside the screen. It fades in after a short pause.
 */
export function Tooltip({ label, side = 'bottom', children }) {
    const [anchor, setAnchor] = useState(null);
    const [place, setPlace] = useState(null);
    const tip = useRef(null);
    const timer = useRef(null);

    const show = (event) => {
        const target = event.currentTarget;
        clearTimeout(timer.current);
        timer.current = setTimeout(() => setAnchor(target.getBoundingClientRect()), 300);
    };
    const hide = () => {
        clearTimeout(timer.current);
        setAnchor(null);
        setPlace(null);
    };

    useLayoutEffect(() => {
        if (!anchor || !tip.current) {
            return;
        }
        const { width, height } = tip.current.getBoundingClientRect();
        const below = anchor.bottom + GAP;
        const above = anchor.top - GAP - height;
        const fitsBelow = below + height <= window.innerHeight - MARGIN;
        const top = side === 'top' ? (above >= MARGIN ? above : below) : (fitsBelow ? below : above);
        const centred = anchor.left + anchor.width / 2 - width / 2;
        const left = Math.min(Math.max(centred, MARGIN), window.innerWidth - width - MARGIN);
        setPlace({ top, left });
    }, [anchor, side]);

    if (!label) {
        return children;
    }

    const handlers = {
        onMouseEnter: (e) => { children.props.onMouseEnter?.(e); show(e); },
        onMouseLeave: (e) => { children.props.onMouseLeave?.(e); hide(); },
        onFocus: (e) => { children.props.onFocus?.(e); if (e.currentTarget.matches(':focus-visible')) show(e); },
        onBlur: (e) => { children.props.onBlur?.(e); hide(); },
        onClick: (e) => { children.props.onClick?.(e); hide(); },
    };

    return (
        <>
            {cloneElement(children, handlers)}
            {anchor && createPortal(
                <span
                    ref={tip}
                    role="tooltip"
                    className="pointer-events-none fixed z-[100] whitespace-nowrap rounded-sm bg-label-1 px-2 py-1 text-xs text-surface shadow-float transition-opacity duration-300"
                    style={{ top: place?.top ?? -9999, left: place?.left ?? -9999, opacity: place ? 1 : 0 }}
                >
                    {label}
                </span>,
                document.body,
            )}
        </>
    );
}
