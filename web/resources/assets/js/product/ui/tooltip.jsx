import { cloneElement, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';

const GAP = 8;
const MARGIN = 8;

/**
 * The tooltip of the platform (docs/DESIGN.md): drawn above the whole page, so
 * no sidebar or card cuts it, below its element when there is room, above it
 * otherwise, and always inside the screen. It fades in after a short pause.
 */
export function Tooltip({ label, side = 'bottom', shortcut, children }) {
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
        const clampX = (x) => Math.min(Math.max(x, MARGIN), window.innerWidth - width - MARGIN);
        const clampY = (y) => Math.min(Math.max(y, MARGIN), window.innerHeight - height - MARGIN);
        if (side === 'right') {
            const right = anchor.right + GAP;
            setPlace({
                top: clampY(anchor.top + anchor.height / 2 - height / 2),
                left: right + width <= window.innerWidth - MARGIN ? right : clampX(anchor.left - GAP - width),
            });
            return;
        }
        const below = anchor.bottom + GAP;
        const above = anchor.top - GAP - height;
        const fitsBelow = below + height <= window.innerHeight - MARGIN;
        const top = side === 'top' ? (above >= MARGIN ? above : below) : (fitsBelow ? below : above);
        setPlace({ top, left: clampX(anchor.left + anchor.width / 2 - width / 2) });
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
                    className="pointer-events-none fixed z-[100] flex items-center gap-1.5 whitespace-nowrap rounded-md bg-label-1 px-2 py-1 text-xs text-surface shadow-float transition-opacity duration-300"
                    style={{ top: place?.top ?? -9999, left: place?.left ?? -9999, opacity: place ? 1 : 0 }}
                >
                    {label}
                    {shortcut && shortcut.map((key) => (
                        <kbd key={key} className="rounded-sm bg-white/20 px-1 font-sans text-[11px] leading-4">{key}</kbd>
                    ))}
                </span>,
                document.body,
            )}
        </>
    );
}
