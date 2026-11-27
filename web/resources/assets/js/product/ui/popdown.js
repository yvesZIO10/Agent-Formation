/**
 * Shared viewport-adaptive positioning helper for custom floating popdowns
 * (TipTap SlashCommand, BubbleBar menus, ChatComposerPanel, etc.).
 *
 * Automatically flips below <-> above whenever the preferred side does not have
 * enough room and the opposite side has more, clamps horizontally inside the
 * viewport, and caps maxHeight so a menu is never cut off by screen edges.
 */
export const POPDOWN_GAP = 6;
export const POPDOWN_MARGIN = 10;

/**
 * Computes fixed viewport coordinates and maxHeight for a popdown anchored to `anchorRect`.
 *
 * @param {DOMRect} anchorRect Bounding box of the caret, trigger, or composer.
 * @param {{ width: number, height: number, maxHeight?: number, preferredSide?: 'bottom' | 'top', gap?: number, margin?: number }} opts
 * @returns {{ top: number, left: number, maxHeight: number, side: 'bottom' | 'top', origin: string }}
 */
export function computePopdownPlacement(anchorRect, {
    width = 240,
    height = 280,
    maxHeight = 320,
    preferredSide = 'bottom',
    gap = POPDOWN_GAP,
    margin = POPDOWN_MARGIN,
} = {}) {
    const vw = typeof window !== 'undefined' ? window.innerWidth : 1280;
    const vh = typeof window !== 'undefined' ? window.innerHeight : 800;

    const spaceBelow = Math.max(0, vh - anchorRect.bottom - gap - margin);
    const spaceAbove = Math.max(0, anchorRect.top - gap - margin);
    const desired = Math.min(maxHeight, Math.max(height, 120));

    let side = preferredSide;
    if (preferredSide === 'bottom') {
        if (spaceBelow < desired && spaceAbove > spaceBelow) {
            side = 'top';
        }
    } else if (spaceAbove < desired && spaceBelow > spaceAbove) {
        side = 'bottom';
    }

    const available = side === 'bottom' ? spaceBelow : spaceAbove;
    const clampedMaxHeight = Math.max(100, Math.min(maxHeight, Math.floor(available)));
    const actualHeight = Math.min(height || clampedMaxHeight, clampedMaxHeight);

    const rawTop = side === 'bottom'
        ? anchorRect.bottom + gap
        : anchorRect.top - gap - actualHeight;
    const top = Math.max(margin, Math.min(rawTop, vh - actualHeight - margin));
    const left = Math.max(margin, Math.min(anchorRect.left, vw - width - margin));

    return {
        top: Math.round(top),
        left: Math.round(left),
        maxHeight: clampedMaxHeight,
        side,
        origin: side === 'bottom' ? 'top left' : 'bottom left',
    };
}
