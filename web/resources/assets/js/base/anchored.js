'use strict';

/**
 * Lifts a popover out of a panel that would clip it.
 *
 * The floating brainstorm panel and the editor sidebar both carry
 * `overflow: hidden`, so anything anchored inside them is cut at their edge —
 * the model picker lost half its list, and the thread history lost its right
 * side. Sizing the popover down was the wrong answer: a 26rem picker does not
 * belong in a 30rem panel, and the next popover would have hit the same wall.
 *
 * So it leaves. `position: fixed` escapes every scroll container and every
 * `overflow: hidden` — provided no ancestor sets `transform`, `filter` or
 * `will-change`, none of which the panel does.
 *
 * The element keeps its own width; this only decides where it lands, flipping
 * and clamping so it always stays fully on screen.
 */

const MARGIN = 8;

/** Nearest ancestor that establishes a containing block for fixed children. */
function trapped(element) {
    for (let node = element.parentElement; node; node = node.parentElement) {
        const style = getComputedStyle(node);

        if (
            style.transform !== 'none'
            || style.filter !== 'none'
            || style.perspective !== 'none'
            || ['transform', 'filter', 'perspective'].some((p) => style.willChange.includes(p))
        ) {
            return node;
        }
    }

    return null;
}

/**
 * @param {HTMLElement} element the popover
 * @param {HTMLElement} reference the trigger it belongs to
 * @param {{placement?: 'top'|'bottom', align?: 'start'|'center'|'end', gap?: number}} options
 */
export function position(element, reference, options = {}) {
    const anchor = reference.getBoundingClientRect();

    positionAtRect(element, anchor, options);
}

/**
 * Positions a popover against a viewport rectangle rather than a DOM element.
 * Text selections expose a Range rectangle, so they can share the same flip
 * and viewport clamping rules as ordinary anchored menus.
 *
 * @param {HTMLElement} element the popover
 * @param {DOMRect|DOMRectReadOnly} anchor the viewport-space anchor
 * @param {{placement?: 'top'|'bottom', align?: 'start'|'center'|'end', gap?: number}} options
 */
export function positionAtRect(element, anchor, options = {}) {
    const { placement = 'top', align = 'start', gap = MARGIN } = options;

    // Measured with the element already fixed, so its size is the one it will
    // actually have on screen.
    const box = element.getBoundingClientRect();
    const viewport = {
        width: document.documentElement.clientWidth,
        height: document.documentElement.clientHeight,
    };

    const above = anchor.top - box.height - gap;
    const below = anchor.bottom + gap;

    // Flip only when the preferred side genuinely has no room.
    let top = placement === 'top'
        ? (above >= MARGIN ? above : below)
        : (below + box.height <= viewport.height - MARGIN ? below : above);

    top = Math.min(
        Math.max(top, MARGIN),
        Math.max(MARGIN, viewport.height - box.height - MARGIN)
    );

    let left = align === 'end'
        ? anchor.right - box.width
        : align === 'center'
            ? anchor.left + (anchor.width - box.width) / 2
            : anchor.left;

    left = Math.min(
        Math.max(left, MARGIN),
        Math.max(MARGIN, viewport.width - box.width - MARGIN)
    );

    element.style.position = 'fixed';
    element.style.left = `${Math.round(left)}px`;
    element.style.top = `${Math.round(top)}px`;
    element.style.right = 'auto';
    element.style.bottom = 'auto';
    element.style.margin = '0';
}

/**
 * `x-anchored` on the popover: it positions itself against its own wrapper,
 * which is the element holding the trigger. Once the popover is fixed, that
 * wrapper's box is the trigger's box.
 *
 * Modifiers: `.bottom` opens downwards, `.end` right-aligns on the trigger.
 */
export function registerAnchored(Alpine) {
    Alpine.directive('anchored', (el, { modifiers }, { cleanup }) => {
        const reference = el.parentElement;

        if (!reference) {
            return;
        }

        const options = {
            placement: modifiers.includes('bottom') ? 'bottom' : 'top',
            align: modifiers.includes('end') ? 'end' : 'start',
        };

        const place = () => {
            // A menu that is merely hidden still runs this directive. Measuring
            // it closed would pin it to the top-left corner, and it would open
            // there.
            if (el.offsetWidth === 0 && el.offsetHeight === 0) {
                return;
            }

            position(el, reference, options);
        };

        // The panel is draggable and the page scrolls under it, so a popover
        // pinned once would drift away from the control that opened it.
        const onScroll = () => place();
        const onResize = () => place();

        place();
        // A second pass after layout settles: web fonts and lazily rendered
        // rows change the popover's height between these two frames.
        requestAnimationFrame(place);

        window.addEventListener('scroll', onScroll, true);
        window.addEventListener('resize', onResize);

        // Covers both a popover that is toggled rather than mounted — going
        // from no box to a box — and one whose list grows as threads load.
        const observer = new ResizeObserver(() => place());
        observer.observe(el);

        cleanup(() => {
            observer.disconnect();
            window.removeEventListener('scroll', onScroll, true);
            window.removeEventListener('resize', onResize);
        });

        if (trapped(el)) {
            // Not fatal — the popover still shows — but it will be clipped
            // again, and silence would make that very hard to track down.
            console.warn(
                '[anchored] an ancestor creates a containing block; '
                + 'fixed positioning will not escape it',
                el
            );
        }
    });
}
