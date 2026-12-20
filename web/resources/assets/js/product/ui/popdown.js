/**
 * Shared viewport-adaptive positioning helper for custom floating popdowns
 * (TipTap SlashCommand, BubbleBar menus, ChatComposerPanel, SearchWithSuggestions).
 *
 * Automatically flips below <-> above and clamps horizontally with >= 12 px margin,
 * respecting `[data-popover-boundary="true"]` containers (e.g. mobile previews).
 */
export const POPDOWN_GAP = 6;
export const POPDOWN_MARGIN = 12;

export function computePopdownPlacement(anchorRect, {
    width = 240,
    height = 280,
    maxHeight = 320,
    preferredSide = 'bottom',
    gap = POPDOWN_GAP,
    margin = POPDOWN_MARGIN,
    boundaryRect = null,
} = {}) {
    const bounds = boundaryRect || {
        left: 0,
        top: 0,
        right: typeof window !== 'undefined' ? window.innerWidth : 1280,
        bottom: typeof window !== 'undefined' ? window.innerHeight : 800,
    };

    const minX = bounds.left + margin;
    const maxX = bounds.right - margin;
    const minY = bounds.top + margin;
    const maxY = bounds.bottom - margin;

    const spaceBelow = Math.max(0, maxY - anchorRect.bottom - gap);
    const spaceAbove = Math.max(0, anchorRect.top - minY - gap);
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
    const top = Math.max(minY, Math.min(rawTop, Math.max(minY, maxY - actualHeight)));
    const left = Math.max(minX, Math.min(anchorRect.left, Math.max(minX, maxX - width)));

    return {
        top: Math.round(top),
        left: Math.round(left),
        maxHeight: clampedMaxHeight,
        side,
        origin: side === 'bottom' ? 'top left' : 'bottom left',
    };
}
