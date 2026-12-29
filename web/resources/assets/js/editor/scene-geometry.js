/**
 * Pure geometry, multi-selection, alignment, snapping, dynamic connector routing,
 * freehand ink smoothing, and universal clipboard utilities shared across ALL
 * DesignCanvas surfaces (16:9 Presentations, Atelier Visuel, inline TipTap visuals).
 *
 * Pure JS (no JSX / DOM required) so it runs seamlessly in `node --test` and browser.
 */

import {
    sketchArrowheadPath,
    sketchCurvePath,
    sketchLinePath,
} from './visuals/visual-sketch.js';

const CLIPBOARD_STORAGE_KEY = 'demobox:canvas-clipboard:v1';
let memoryClipboard = null;

function r1(n) {
    return Math.round(n * 10) / 10;
}

/** Resolve an element's live bounding box (including bound connectors). */
export function getElementBounds(el, elementsById = null) {
    if (!el) return { x: 0, y: 0, w: 0, h: 0 };
    if (el.type === 'connector') {
        const ep = resolveConnectorEndpoints(el, elementsById);
        const minX = Math.min(ep.x1, ep.x2);
        const minY = Math.min(ep.y1, ep.y2);
        const maxX = Math.max(ep.x1, ep.x2);
        const maxY = Math.max(ep.y1, ep.y2);
        return {
            x: minX,
            y: minY,
            w: Math.max(12, maxX - minX),
            h: Math.max(12, maxY - minY),
        };
    }
    return {
        x: Number(el.x) || 0,
        y: Number(el.y) || 0,
        w: Math.max(8, Number(el.w) || 0),
        h: Math.max(8, Number(el.h) || 0),
    };
}

/** Build a lookup Map of elements by id (applying optional live position overrides). */
export function buildElementMap(elements, liveOverrides = null) {
    const map = new Map();
    for (const el of elements || []) {
        const ov = liveOverrides?.get?.(el.id);
        map.set(el.id, ov ? { ...el, ...ov } : el);
    }
    return map;
}

/** Compute the unified bounding box around all selected elements. */
export function getSelectionBounds(elements, selectedIds, liveOverrides = null) {
    if (!selectedIds || selectedIds.length === 0) return null;
    const idSet = new Set(selectedIds);
    const byId = buildElementMap(elements, liveOverrides);
    let minX = Infinity;
    let minY = Infinity;
    let maxX = -Infinity;
    let maxY = -Infinity;
    let count = 0;

    for (const el of byId.values()) {
        if (!idSet.has(el.id)) continue;
        const b = getElementBounds(el, byId);
        minX = Math.min(minX, b.x);
        minY = Math.min(minY, b.y);
        maxX = Math.max(maxX, b.x + b.w);
        maxY = Math.max(maxY, b.y + b.h);
        count += 1;
    }
    if (count === 0) return null;
    const w = Math.max(1, maxX - minX);
    const h = Math.max(1, maxY - minY);
    return { x: minX, y: minY, w, h, cx: minX + w / 2, cy: minY + h / 2 };
}

/**
 * Compute a tight, content-hugging viewport `{ viewX, viewY, viewW, viewH, isEmpty }`
 * around all scene elements (including bound/unbound connectors and thick strokes),
 * trimming unwanted empty margins while preserving clean breathing room for selection
 * handles and Napkin drag-to-connect midpoint ports.
 */
export function computeTightVisualFrame(
    elements,
    nominalW = 1120,
    nominalH = 630,
    {
        padX = 36,
        padTop = 34,
        padBottom = 34,
        minW = 300,
        minH = 140,
        blankHeight = 360,
    } = {},
) {
    const list = Array.isArray(elements) ? elements.filter(Boolean) : [];
    if (list.length === 0) {
        return {
            viewX: 0,
            viewY: 0,
            viewW: nominalW,
            viewH: Math.min(nominalH, blankHeight),
            isEmpty: true,
        };
    }

    const byId = buildElementMap(list);
    let minX = Infinity;
    let minY = Infinity;
    let maxX = -Infinity;
    let maxY = -Infinity;

    for (const el of list) {
        const b = getElementBounds(el, byId);
        const extra = (el.type === 'freehand' || el.type === 'connector')
            ? Math.ceil((Number(el.strokeWidth) || 3) / 2) + 4
            : 0;
        minX = Math.min(minX, b.x - extra);
        minY = Math.min(minY, b.y - extra);
        maxX = Math.max(maxX, b.x + b.w + extra);
        maxY = Math.max(maxY, b.y + b.h + extra);
    }

    if (!Number.isFinite(minX) || !Number.isFinite(minY)) {
        return {
            viewX: 0,
            viewY: 0,
            viewW: nominalW,
            viewH: Math.min(nominalH, blankHeight),
            isEmpty: true,
        };
    }

    let viewX = Math.floor(minX - padX);
    let viewY = Math.floor(minY - padTop);
    let viewW = Math.ceil((maxX - minX) + padX * 2);
    let viewH = Math.ceil((maxY - minY) + padTop + padBottom);

    if (viewW < minW) {
        const diff = minW - viewW;
        viewX -= Math.floor(diff / 2);
        viewW = minW;
    }
    if (viewH < minH) {
        const diff = minH - viewH;
        viewY -= Math.floor(diff / 2);
        viewH = minH;
    }

    return { viewX, viewY, viewW, viewH, isEmpty: false };
}

/** Return true if two axis-aligned boxes overlap. */
export function rectsIntersect(a, b) {
    return a.x <= b.x + b.w
        && a.x + a.w >= b.x
        && a.y <= b.y + b.h
        && a.y + a.h >= b.y;
}

/** Return all element IDs intersecting a marquee selection rectangle (expanding groups cleanly). */
export function findIntersectingElementIds(elements, marqueeRect, { expandGroups = true } = {}) {
    if (!marqueeRect || marqueeRect.w < 2 && marqueeRect.h < 2) return [];
    const byId = buildElementMap(elements);
    const hit = [];
    for (const el of elements || []) {
        const b = getElementBounds(el, byId);
        if (rectsIntersect(marqueeRect, b)) {
            hit.push(el.id);
        }
    }
    return expandGroups ? expandSelectionWithGroups(elements, hit) : hit;
}

/** Expand a list of element IDs so every sibling sharing a `groupId` is included. */
export function expandSelectionWithGroups(elements, ids) {
    const idSet = new Set(ids || []);
    if (idSet.size === 0) return [];
    const groupIds = new Set();
    for (const el of elements || []) {
        if (idSet.has(el.id) && el.groupId) {
            groupIds.add(el.groupId);
        }
    }
    if (groupIds.size === 0) return [...idSet];
    for (const el of elements || []) {
        if (el.groupId && groupIds.has(el.groupId)) {
            idSet.add(el.id);
        }
    }
    return [...idSet];
}

/** Scale all selected elements proportionally from `origBounds` into `nextBounds`. */
export function scaleElementsInBounds(elements, selectedIds, origBounds, nextBounds, { scaleFonts = false } = {}) {
    if (!origBounds || !nextBounds || origBounds.w <= 0 || origBounds.h <= 0) return elements;
    const idSet = new Set(selectedIds);
    const sx = nextBounds.w / origBounds.w;
    const sy = nextBounds.h / origBounds.h;
    const fontScale = Math.sqrt(Math.max(0.25, Math.abs(sx * sy)));

    return (elements || []).map((el) => {
        if (!idSet.has(el.id)) return el;
        if (el.type === 'connector') {
            // Bound endpoints automatically re-anchor to their scaled shapes; scale any free endpoints.
            const next = { ...el };
            if (!el.fromId && Number.isFinite(el.x1) && Number.isFinite(el.y1)) {
                next.x1 = Math.round(nextBounds.x + (el.x1 - origBounds.x) * sx);
                next.y1 = Math.round(nextBounds.y + (el.y1 - origBounds.y) * sy);
            }
            if (!el.toId && Number.isFinite(el.x2) && Number.isFinite(el.y2)) {
                next.x2 = Math.round(nextBounds.x + (el.x2 - origBounds.x) * sx);
                next.y2 = Math.round(nextBounds.y + (el.y2 - origBounds.y) * sy);
            }
            return next;
        }
        const x = Math.round(nextBounds.x + (el.x - origBounds.x) * sx);
        const y = Math.round(nextBounds.y + (el.y - origBounds.y) * sy);
        const minW = el.type === 'freehand' || el.type === 'icon' ? 16 : 24;
        const minH = el.type === 'freehand' || el.type === 'icon' ? 16 : 18;
        const w = Math.max(minW, Math.round(el.w * sx));
        const h = Math.max(minH, Math.round(el.h * sy));
        const patched = { ...el, x, y, w, h };
        if (scaleFonts && typeof el.fontSize === 'number') {
            patched.fontSize = Math.max(10, Math.min(120, Math.round(el.fontSize * fontScale)));
        }
        return patched;
    });
}

/**
 * Align selected elements (`left`, `center`, `right`, `top`, `middle`, `bottom`).
 * - If 1 element is selected, aligns it against the stage bounds.
 * - If ≥ 2 elements are selected, aligns them relative to their shared selection bounding box.
 */
export function alignElements(elements, selectedIds, mode, { stageW = 1280, stageH = 720 } = {}) {
    const ids = (selectedIds || []).filter((id) => {
        const el = elements.find((e) => e.id === id);
        return el && el.type !== 'connector';
    });
    if (ids.length === 0) return elements;

    const targetBox = ids.length === 1
        ? { x: 0, y: 0, w: stageW, h: stageH }
        : getSelectionBounds(elements, ids);
    if (!targetBox) return elements;

    const idSet = new Set(ids);
    return elements.map((el) => {
        if (!idSet.has(el.id)) return el;
        let { x, y } = el;
        if (mode === 'left') x = targetBox.x;
        else if (mode === 'center') x = targetBox.x + (targetBox.w - el.w) / 2;
        else if (mode === 'right') x = targetBox.x + targetBox.w - el.w;
        else if (mode === 'top') y = targetBox.y;
        else if (mode === 'middle') y = targetBox.y + (targetBox.h - el.h) / 2;
        else if (mode === 'bottom') y = targetBox.y + targetBox.h - el.h;
        return { ...el, x: Math.round(x), y: Math.round(y) };
    });
}

/** Distribute ≥ 3 selected elements with equal whitespace gaps along `horizontal` or `vertical` axis. */
export function distributeElements(elements, selectedIds, axis = 'horizontal') {
    const selected = (elements || []).filter((el) => selectedIds.includes(el.id) && el.type !== 'connector');
    if (selected.length < 3) return elements;

    const horizontal = axis === 'horizontal';
    const sorted = [...selected].sort((a, b) => (horizontal ? a.x - b.x : a.y - b.y));
    const first = sorted[0];
    const last = sorted[sorted.length - 1];
    const span = horizontal
        ? (last.x + last.w) - first.x
        : (last.y + last.h) - first.y;
    const totalSize = sorted.reduce((acc, el) => acc + (horizontal ? el.w : el.h), 0);
    const gap = (span - totalSize) / (sorted.length - 1);

    const posMap = new Map();
    let cursor = horizontal ? first.x : first.y;
    for (const el of sorted) {
        posMap.set(el.id, Math.round(cursor));
        cursor += (horizontal ? el.w : el.h) + gap;
    }

    return elements.map((el) => {
        if (!posMap.has(el.id)) return el;
        return horizontal
            ? { ...el, x: posMap.get(el.id) }
            : { ...el, y: posMap.get(el.id) };
    });
}

/**
 * Smart Canva-style magnetic snapping + equal-spacing guide detection.
 * Returns `{ x, y, guideX, guideY, spacingGuides }`.
 */
export function computeSmartSnap(movingBox, siblings, stageW = 1280, stageH = 720, threshold = 9) {
    const padX = Math.round(stageW * 0.065);
    const padY = Math.round(stageH * 0.088);
    const xTargets = [0, padX, stageW / 2, stageW - padX, stageW];
    const yTargets = [0, padY, stageH / 2, stageH - padY, stageH];

    const solidSiblings = (siblings || []).filter((s) => s.type !== 'connector');
    for (const s of solidSiblings) {
        xTargets.push(s.x, s.x + s.w / 2, s.x + s.w);
        yTargets.push(s.y, s.y + s.h / 2, s.y + s.h);
    }

    let snappedX = movingBox.x;
    let bestDx = threshold + 1;
    let guideX = null;
    for (const edge of [0, movingBox.w / 2, movingBox.w]) {
        for (const t of xTargets) {
            const d = Math.abs(movingBox.x + edge - t);
            if (d < bestDx) {
                bestDx = d;
                snappedX = t - edge;
                guideX = t;
            }
        }
    }

    let snappedY = movingBox.y;
    let bestDy = threshold + 1;
    let guideY = null;
    for (const edge of [0, movingBox.h / 2, movingBox.h]) {
        for (const t of yTargets) {
            const d = Math.abs(movingBox.y + edge - t);
            if (d < bestDy) {
                bestDy = d;
                snappedY = t - edge;
                guideY = t;
            }
        }
    }

    const finalX = bestDx <= threshold ? Math.round(snappedX) : Math.round(movingBox.x);
    const finalY = bestDy <= threshold ? Math.round(snappedY) : Math.round(movingBox.y);
    const spacingGuides = [];

    // Equal horizontal spacing check among vertically overlapping siblings
    const rowSiblings = solidSiblings
        .filter((s) => !(s.y + s.h < finalY || s.y > finalY + movingBox.h))
        .sort((a, b) => a.x - b.x);
    if (rowSiblings.length >= 2) {
        const leftSib = [...rowSiblings].reverse().find((s) => s.x + s.w <= finalX + 4);
        const rightSib = rowSiblings.find((s) => s.x >= finalX + movingBox.w - 4);
        if (leftSib && rightSib) {
            const gapL = finalX - (leftSib.x + leftSib.w);
            const gapR = rightSib.x - (finalX + movingBox.w);
            if (gapL > 4 && gapR > 4 && Math.abs(gapL - gapR) <= threshold) {
                const eqX = Math.round(leftSib.x + leftSib.w + (rightSib.x - (leftSib.x + leftSib.w) - movingBox.w) / 2);
                const gap = Math.round(eqX - (leftSib.x + leftSib.w));
                const midY = Math.round(finalY + movingBox.h / 2);
                spacingGuides.push(
                    { axis: 'h', start: leftSib.x + leftSib.w, end: eqX, pos: midY, gap },
                    { axis: 'h', start: eqX + movingBox.w, end: rightSib.x, pos: midY, gap },
                );
                return {
                    x: eqX,
                    y: finalY,
                    guideX: bestDx <= threshold ? guideX : null,
                    guideY: bestDy <= threshold ? guideY : null,
                    spacingGuides,
                };
            }
        }
    }

    return {
        x: finalX,
        y: finalY,
        guideX: bestDx <= threshold ? guideX : null,
        guideY: bestDy <= threshold ? guideY : null,
        spacingGuides,
    };
}

/** Return the 4 cardinal port coordinates of a node. */
export function getNodePorts(el) {
    const x = Number(el.x) || 0;
    const y = Number(el.y) || 0;
    const w = Math.max(8, Number(el.w) || 0);
    const h = Math.max(8, Number(el.h) || 0);
    return {
        top: { x: x + w / 2, y, side: 'top' },
        right: { x: x + w, y: y + h / 2, side: 'right' },
        bottom: { x: x + w / 2, y: y + h, side: 'bottom' },
        left: { x, y: y + h / 2, side: 'left' },
    };
}

/** Resolve the exact anchor point on `el` for a given port (`auto | top | right | bottom | left`). */
export function resolvePortPoint(el, port = 'auto', towardsPoint = null) {
    const ports = getNodePorts(el);
    if (port && port !== 'auto' && ports[port]) {
        return ports[port];
    }
    if (!towardsPoint) return ports.right;
    const cx = (el.x || 0) + (el.w || 0) / 2;
    const cy = (el.y || 0) + (el.h || 0) / 2;
    const dx = towardsPoint.x - cx;
    const dy = towardsPoint.y - cy;
    // Slight horizontal bias for cleaner left-to-right diagrams (Napkin style)
    if (Math.abs(dx) * 0.92 >= Math.abs(dy)) {
        return dx >= 0 ? ports.right : ports.left;
    }
    return dy >= 0 ? ports.bottom : ports.top;
}

/** Resolve live `{ x1, y1, side1, x2, y2, side2 }` for a connector element. */
export function resolveConnectorEndpoints(connector, elementsById = null) {
    const fromEl = connector.fromId ? elementsById?.get?.(connector.fromId) : null;
    const toEl = connector.toId ? elementsById?.get?.(connector.toId) : null;

    const fallbackStart = { x: Number(connector.x1) || 200, y: Number(connector.y1) || 300, side: 'right' };
    const fallbackEnd = { x: Number(connector.x2) || 440, y: Number(connector.y2) || 300, side: 'left' };

    const toCenter = toEl
        ? { x: toEl.x + toEl.w / 2, y: toEl.y + toEl.h / 2 }
        : fallbackEnd;
    const fromCenter = fromEl
        ? { x: fromEl.x + fromEl.w / 2, y: fromEl.y + fromEl.h / 2 }
        : fallbackStart;

    const p1 = fromEl ? resolvePortPoint(fromEl, connector.fromPort || 'auto', toCenter) : fallbackStart;
    const p2 = toEl ? resolvePortPoint(toEl, connector.toPort || 'auto', fromCenter) : fallbackEnd;

    // Tiny visual breathing gap so arrowheads sit crisply just outside node borders
    const nudgeOut = (pt, dist, enabled) => {
        if (!enabled) return pt;
        if (pt.side === 'right') return { ...pt, x: pt.x + dist };
        if (pt.side === 'left') return { ...pt, x: pt.x - dist };
        if (pt.side === 'bottom') return { ...pt, y: pt.y + dist };
        if (pt.side === 'top') return { ...pt, y: pt.y - dist };
        return pt;
    };

    const s1 = nudgeOut(p1, 3, Boolean(fromEl));
    const s2 = nudgeOut(p2, connector.arrowEnd !== false ? 5 : 3, Boolean(toEl));

    return {
        x1: s1.x,
        y1: s1.y,
        side1: s1.side,
        x2: s2.x,
        y2: s2.y,
        side2: s2.side,
    };
}

function sideVector(side) {
    if (side === 'right') return { x: 1, y: 0 };
    if (side === 'left') return { x: -1, y: 0 };
    if (side === 'bottom') return { x: 0, y: 1 };
    if (side === 'top') return { x: 0, y: -1 };
    return { x: 1, y: 0 };
}

/**
 * Compile a live connector into crisp or hand-drawn SVG path strings + arrowhead + midpoint label position.
 */
export function buildConnectorPaths(connector, elementsById = null) {
    let ep = resolveConnectorEndpoints(connector, elementsById);
    let channel = null;
    let column = null;
    const from = elementsById?.get(connector.fromId);
    const to = elementsById?.get(connector.toId);
    // For automatic flow diagrams, keep long arrows in the gutter between rows.
    if (from && to && from !== to && (connector.fromPort || 'auto') === 'auto'
        && (connector.toPort || 'auto') === 'auto' && connector.curve !== 'straight') {
        const top = from.y <= to.y ? from : to;
        const bottom = top === from ? to : from;
        const gap = bottom.y - (top.y + top.h);
        const left = from.x <= to.x ? from : to;
        const right = left === from ? to : from;
        const obstacles = [...elementsById.values()].filter(el => el !== from && el !== to
            && el.type === 'shape' && el.h >= Math.min(from.h, to.h) * 0.5
            && el.x < right.x && el.x + el.w > left.x + left.w);
        let ports;
        if (gap >= 24 && Math.abs(from.x - to.x) > Math.min(from.w, to.w) && obstacles.length) {
            channel = bottom.y - gap / 2;
            ports = top === from ? ['bottom', 'top'] : ['top', 'bottom'];
        } else if (Math.abs(ep.y1 - ep.y2) < 12 && obstacles.some(el => el.y < ep.y1 && el.y + el.h > ep.y1)) {
            const rowBottom = Math.max(from.y + from.h, to.y + to.h);
            const rowTop = Math.min(from.y, to.y);
            const free = y => y > 0 && !obstacles.some(el => el.y - 4 < y && el.y + el.h + 4 > y);
            if (free(rowBottom + 16)) {
                channel = rowBottom + 16;
                ports = ['bottom', 'bottom'];
            } else if (free(rowTop - 16)) {
                channel = rowTop - 16;
                ports = ['top', 'top'];
            }
        }
        // Check all three segments, including the two legs leading to a free gutter.
        const cards = [...elementsById.values()].filter(el => el !== from && el !== to && el.type === 'shape'
            && el.w > 0 && el.h > 0 && el.w * el.h < Math.max(from.w * from.h, to.w * to.h) * 8);
        const hits = (a, b, c, d) => cards.some(el =>
            Math.min(a, c) < el.x + el.w + 4 && Math.max(a, c) > el.x - 4 &&
            Math.min(b, d) < el.y + el.h + 4 && Math.max(b, d) > el.y - 4);
        const ax = from.x + from.w / 2, bx = to.x + to.w / 2;
        const ay = from.y + from.h / 2, by = to.y + to.h / 2;
        const clearRow = y => !hits(ax, ay, ax, y) && !hits(ax, y, bx, y) && !hits(bx, y, bx, by);
        const clearColumn = x => !hits(ax, ay, x, ay) && !hits(x, ay, x, by) && !hits(x, by, bx, by);
        if ((channel !== null && !clearRow(channel)) ||
            (channel === null && hits(ep.x1, ep.y1, ep.x2, ep.y2) && (gap >= 0 || right.x >= left.x + left.w))) {
            const rows = [from, to, ...cards].flatMap(el => [el.y - 16, el.y + el.h + 16]);
            const cols = [from, to, ...cards].flatMap(el => [el.x - 16, el.x + el.w + 16]);
            const byDistance = (a, b) => (x, y) => Math.abs(x - a) + Math.abs(x - b) - Math.abs(y - a) - Math.abs(y - b);
            const x = cols.filter(v => v > 0 && v < 1280 && [from, to].every(n => v <= n.x - 8 || v >= n.x + n.w + 8))
                .sort(byDistance(ax, bx)).find(clearColumn);
            const y = rows.filter(v => v > 0 && v < 720 && [from, to].every(n => v <= n.y - 8 || v >= n.y + n.h + 8))
                .sort(byDistance(ay, by)).find(clearRow);
            if (x !== undefined && (y === undefined || Math.abs(by - ay) > Math.abs(bx - ax))) {
                channel = null;
                column = x;
                ports = [x < ax ? 'left' : 'right', x < bx ? 'left' : 'right'];
            } else if (y !== undefined) {
                channel = y;
                ports = [y < ay ? 'top' : 'bottom', y < by ? 'top' : 'bottom'];
            }
        }
        if (ports) {
            ep = resolveConnectorEndpoints({ ...connector, fromPort: ports[0], toPort: ports[1] }, elementsById);
        }
    }
    const { x1, y1, side1, x2, y2, side2 } = ep;
    const roughness = connector.sketch ? 0.95 : 0;
    const curve = connector.curve || 'curved';
    const seed = connector.id || 'conn';
    let path = '';
    let endAngle = Math.atan2(y2 - y1, x2 - x1);
    let startAngle = Math.atan2(y1 - y2, x1 - x2);
    let midX = (x1 + x2) / 2;
    let midY = (y1 + y2) / 2;

    if (column !== null) {
        path = `M ${r1(x1)} ${r1(y1)} H ${r1(column)} V ${r1(y2)} H ${r1(x2)}`;
        startAngle = x1 > column ? 0 : Math.PI;
        endAngle = x2 > column ? 0 : Math.PI;
        midX = column;
    } else if (channel !== null) {
        path = `M ${r1(x1)} ${r1(y1)} V ${r1(channel)} H ${r1(x2)} V ${r1(y2)}`;
        startAngle = y1 > channel ? Math.PI / 2 : -Math.PI / 2;
        endAngle = y2 > channel ? Math.PI / 2 : -Math.PI / 2;
        midY = channel;
    } else if (curve === 'straight') {
        path = sketchLinePath(x1, y1, x2, y2, seed, roughness);
    } else if (curve === 'elbow') {
        const horiz = side1 === 'left' || side1 === 'right' || Math.abs(x2 - x1) >= Math.abs(y2 - y1);
        if (horiz) {
            const mx = (x1 + x2) / 2;
            path = `M ${r1(x1)} ${r1(y1)} L ${r1(mx)} ${r1(y1)} L ${r1(mx)} ${r1(y2)} L ${r1(x2)} ${r1(y2)}`;
            endAngle = x2 >= mx ? 0 : Math.PI;
            startAngle = mx >= x1 ? Math.PI : 0;
            midX = mx;
            midY = (y1 + y2) / 2;
        } else {
            const my = (y1 + y2) / 2;
            path = `M ${r1(x1)} ${r1(y1)} L ${r1(x1)} ${r1(my)} L ${r1(x2)} ${r1(my)} L ${r1(x2)} ${r1(y2)}`;
            endAngle = y2 >= my ? Math.PI / 2 : -Math.PI / 2;
            startAngle = my >= y1 ? -Math.PI / 2 : Math.PI / 2;
            midX = (x1 + x2) / 2;
            midY = my;
        }
    } else {
        // Napkin-style smooth cubic S-curve honoring exit/entry port directions
        const dist = Math.hypot(x2 - x1, y2 - y1);
        const handle = Math.max(36, Math.min(180, dist * 0.42));
        const v1 = sideVector(side1);
        const v2 = sideVector(side2);
        const cx1 = x1 + v1.x * handle;
        const cy1 = y1 + v1.y * handle;
        const cx2 = x2 + v2.x * handle;
        const cy2 = y2 + v2.y * handle;
        path = sketchCurvePath(x1, y1, cx1, cy1, cx2, cy2, x2, y2, seed, roughness);
        endAngle = Math.atan2(y2 - cy2, x2 - cx2);
        startAngle = Math.atan2(y1 - cy1, x1 - cx1);
        // Evaluate cubic Bezier at t = 0.5 for midpoint label
        midX = 0.125 * x1 + 0.375 * cx1 + 0.375 * cx2 + 0.125 * x2;
        midY = 0.125 * y1 + 0.375 * cy1 + 0.375 * cy2 + 0.125 * y2;
    }

    const arrowEndPath = connector.arrowEnd !== false
        ? sketchArrowheadPath(x2, y2, endAngle, 10, `${seed}_ae`, roughness)
        : '';
    const arrowStartPath = connector.arrowStart
        ? sketchArrowheadPath(x1, y1, startAngle, 10, `${seed}_as`, roughness)
        : '';

    return {
        ...ep,
        path,
        arrowEndPath,
        arrowStartPath,
        labelPoint: { x: r1(midX), y: r1(midY) },
    };
}

/**
 * Simplify raw pointer points and normalize them into a resizable `{ x, y, w, h, points }` box.
 * `points` are stored in `[0..1, 0..1]` local coordinates so resizing works cleanly at any ratio.
 */
export function normalizeFreehandPoints(rawPoints, minDist = 3.5) {
    if (!Array.isArray(rawPoints) || rawPoints.length === 0) {
        return null;
    }
    const simplified = [rawPoints[0]];
    for (let i = 1; i < rawPoints.length; i += 1) {
        const prev = simplified[simplified.length - 1];
        const cur = rawPoints[i];
        if (Math.hypot(cur.x - prev.x, cur.y - prev.y) >= minDist || i === rawPoints.length - 1) {
            simplified.push(cur);
        }
    }
    if (simplified.length === 1) {
        simplified.push({ x: simplified[0].x + 2, y: simplified[0].y + 2 });
    }

    let minX = Infinity;
    let minY = Infinity;
    let maxX = -Infinity;
    let maxY = -Infinity;
    for (const p of simplified) {
        minX = Math.min(minX, p.x);
        minY = Math.min(minY, p.y);
        maxX = Math.max(maxX, p.x);
        maxY = Math.max(maxY, p.y);
    }
    const pad = 6;
    const x = Math.round(minX - pad);
    const y = Math.round(minY - pad);
    const w = Math.max(18, Math.round(maxX - minX + pad * 2));
    const h = Math.max(18, Math.round(maxY - minY + pad * 2));

    const points = simplified.map((p) => [
        Math.round(((p.x - x) / w) * 1000) / 1000,
        Math.round(((p.y - y) / h) * 1000) / 1000,
    ]);
    return { x, y, w, h, points };
}

/**
 * Render normalized `[0..1, 0..1]` points into a silky quadratic Bezier SVG path
 * scaled to `(w, h)`.
 */
export function buildSmoothFreehandPath(points, w, h) {
    if (!Array.isArray(points) || points.length === 0) return '';
    const pts = points.map(([nx, ny]) => ({ x: nx * w, y: ny * h }));
    if (pts.length === 1) {
        return `M ${r1(pts[0].x)} ${r1(pts[0].y)} L ${r1(pts[0].x + 1)} ${r1(pts[0].y + 1)}`;
    }
    if (pts.length === 2) {
        return `M ${r1(pts[0].x)} ${r1(pts[0].y)} L ${r1(pts[1].x)} ${r1(pts[1].y)}`;
    }
    const d = [`M ${r1(pts[0].x)} ${r1(pts[0].y)}`];
    for (let i = 1; i < pts.length - 1; i += 1) {
        const mx = (pts[i].x + pts[i + 1].x) / 2;
        const my = (pts[i].y + pts[i + 1].y) / 2;
        d.push(`Q ${r1(pts[i].x)} ${r1(pts[i].y)} ${r1(mx)} ${r1(my)}`);
    }
    const last = pts[pts.length - 1];
    d.push(`L ${r1(last.x)} ${r1(last.y)}`);
    return d.join(' ');
}

/** Build a live SVG path directly from absolute `{ x, y }` points during pen drawing. */
export function buildLiveFreehandPath(rawPoints) {
    if (!Array.isArray(rawPoints) || rawPoints.length === 0) return '';
    if (rawPoints.length === 1) {
        return `M ${r1(rawPoints[0].x)} ${r1(rawPoints[0].y)} L ${r1(rawPoints[0].x + 0.5)} ${r1(rawPoints[0].y + 0.5)}`;
    }
    const d = [`M ${r1(rawPoints[0].x)} ${r1(rawPoints[0].y)}`];
    for (let i = 1; i < rawPoints.length - 1; i += 1) {
        const mx = (rawPoints[i].x + rawPoints[i + 1].x) / 2;
        const my = (rawPoints[i].y + rawPoints[i + 1].y) / 2;
        d.push(`Q ${r1(rawPoints[i].x)} ${r1(rawPoints[i].y)} ${r1(mx)} ${r1(my)}`);
    }
    const last = rawPoints[rawPoints.length - 1];
    d.push(`L ${r1(last.x)} ${r1(last.y)}`);
    return d.join(' ');
}

/**
 * Ungroup selected elements cleanly:
 * - If `deep` is true (or no element has `subGroupId`), strips ALL grouping (`groupId: null, subGroupId: null`)
 *   so every frame, icon, text, badge, and connector becomes 100% independent.
 * - Otherwise promotes `subGroupId` -> `groupId` (breaking a diagram group into individual cards first).
 */
export function ungroupElements(elements, selectedIds, { deep = false } = {}) {
    if (!selectedIds || selectedIds.length === 0) return elements;
    const set = new Set(selectedIds);
    const hasSubGroups = !deep && (elements || []).some((el) => set.has(el.id) && el.subGroupId);
    return (elements || []).map((el) => {
        if (!set.has(el.id)) return el;
        if (hasSubGroups) {
            return { ...el, groupId: el.subGroupId || null, subGroupId: null };
        }
        return { ...el, groupId: null, subGroupId: null };
    });
}

/**
 * Deep-clone a set of elements for Paste / Duplicate / Insert-from-Atelier:
 * - Generates fresh IDs, fresh `groupId`s, and fresh `subGroupId`s
 * - When `forceGroupId` wraps an entire diagram for grouped slide insertion, existing card `groupId`s
 *   are preserved in `subGroupId` so first Dissocier yields cards and second Dissocier yields raw atoms!
 * - Remaps every `connector.fromId` / `connector.toId` pointing inside the cloned set
 * - Shifts positions cleanly by `(offsetX, offsetY)` and clamps within stage bounds
 */
export function cloneElementsForPaste(
    sourceElements,
    {
        makeIdFn,
        offsetX = 24,
        offsetY = 24,
        maxZ = 1,
        stageW = 1280,
        stageH = 720,
        forceGroupId = null,
    } = {},
) {
    if (!Array.isArray(sourceElements) || sourceElements.length === 0) return [];
    const genId = makeIdFn || ((prefix) => `${prefix}_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 7)}`);

    const idMap = new Map();
    const groupMap = new Map();
    const subGroupMap = new Map();
    for (const el of sourceElements) {
        idMap.set(el.id, genId((el.type || 'el').slice(0, 3)));
        if (el.groupId && !groupMap.has(el.groupId)) {
            groupMap.set(el.groupId, genId('grp'));
        }
        if (el.subGroupId && !subGroupMap.has(el.subGroupId)) {
            subGroupMap.set(el.subGroupId, genId('card'));
        }
    }

    // Clamp group shift so pasted items stay visible on stage
    const bounds = getSelectionBounds(sourceElements, sourceElements.map((e) => e.id));
    let dx = offsetX;
    let dy = offsetY;
    if (bounds) {
        if (bounds.x + dx + bounds.w > stageW - 12) dx = Math.max(-bounds.x + 12, stageW - 12 - bounds.w - bounds.x);
        if (bounds.y + dy + bounds.h > stageH - 12) dy = Math.max(-bounds.y + 12, stageH - 12 - bounds.h - bounds.y);
        if (bounds.x + dx < 12) dx = 12 - bounds.x;
        if (bounds.y + dy < 12) dy = 12 - bounds.y;
    }

    return sourceElements.map((el, idx) => {
        const nextId = idMap.get(el.id);
        let nextGroupId;
        let nextSubGroupId;
        if (forceGroupId !== null) {
            nextGroupId = forceGroupId;
            // Preserve card-level group inside `subGroupId` so diagram ungroups cleanly into cards -> atoms!
            nextSubGroupId = el.subGroupId
                ? subGroupMap.get(el.subGroupId)
                : (el.groupId ? groupMap.get(el.groupId) : null);
        } else {
            nextGroupId = el.groupId ? groupMap.get(el.groupId) : null;
            nextSubGroupId = el.subGroupId ? subGroupMap.get(el.subGroupId) : null;
        }

        const copy = {
            ...el,
            id: nextId,
            slot: null,
            groupId: nextGroupId,
            subGroupId: nextSubGroupId,
            zIndex: maxZ + idx + 1,
        };

        if (el.type === 'connector') {
            copy.fromId = el.fromId && idMap.has(el.fromId) ? idMap.get(el.fromId) : null;
            copy.toId = el.toId && idMap.has(el.toId) ? idMap.get(el.toId) : null;
            copy.x1 = Math.round((Number(el.x1) || 0) + dx);
            copy.y1 = Math.round((Number(el.y1) || 0) + dy);
            copy.x2 = Math.round((Number(el.x2) || 0) + dx);
            copy.y2 = Math.round((Number(el.y2) || 0) + dy);
            return copy;
        }

        copy.x = Math.round((Number(el.x) || 0) + dx);
        copy.y = Math.round((Number(el.y) || 0) + dy);
        if (el.type === 'table' && Array.isArray(el.rows)) {
            copy.rows = el.rows.map((r) => [...r]);
        }
        if (el.type === 'freehand' && Array.isArray(el.points)) {
            copy.points = el.points.map((pt) => [...pt]);
        }
        if (el.type === 'visual' && el.spec) {
            copy.spec = JSON.parse(JSON.stringify(el.spec));
        }
        return copy;
    });
}

/**
 * Scale & fit an entire diagram (elements from a source `srcW × srcH` board) cleanly into a target rectangle
 * on a destination slide/canvas (used when inserting an Atelier Visuel composition onto a 16:9 slide!).
 */
export function fitElementsIntoBox(sourceElements, targetBox, { makeIdFn, maxZ = 1, groupId = null } = {}) {
    if (!Array.isArray(sourceElements) || sourceElements.length === 0) return [];
    const bounds = getSelectionBounds(sourceElements, sourceElements.map((e) => e.id));
    if (!bounds || bounds.w <= 0 || bounds.h <= 0) return [];

    const scale = Math.min(targetBox.w / bounds.w, targetBox.h / bounds.h, 1.08);
    const placedW = bounds.w * scale;
    const placedH = bounds.h * scale;
    const nextBounds = {
        x: targetBox.x + (targetBox.w - placedW) / 2,
        y: targetBox.y + (targetBox.h - placedH) / 2,
        w: placedW,
        h: placedH,
    };

    const cloned = cloneElementsForPaste(sourceElements, {
        makeIdFn,
        offsetX: 0,
        offsetY: 0,
        maxZ,
        stageW: 10000,
        stageH: 10000,
        forceGroupId: groupId,
    });
    return scaleElementsInBounds(cloned, cloned.map((e) => e.id), bounds, nextBounds, { scaleFonts: true });
}

/** Store elements into the shared cross-view canvas clipboard (works across Atelier Visuel, Slides, and Docs). */
export function setCanvasClipboard(elements) {
    if (!Array.isArray(elements) || elements.length === 0) return;
    const payload = {
        version: 1,
        copiedAt: Date.now(),
        elements: JSON.parse(JSON.stringify(elements)),
    };
    memoryClipboard = payload;
    try {
        if (typeof window !== 'undefined' && window.localStorage) {
            window.localStorage.setItem(CLIPBOARD_STORAGE_KEY, JSON.stringify(payload));
        }
    } catch {
        // Quota or private mode: memory clipboard still works seamlessly.
    }
}

/** Read elements from the shared cross-view canvas clipboard. */
export function getCanvasClipboard() {
    try {
        if (typeof window !== 'undefined' && window.localStorage) {
            const raw = window.localStorage.getItem(CLIPBOARD_STORAGE_KEY);
            if (raw) {
                const parsed = JSON.parse(raw);
                if (parsed && Array.isArray(parsed.elements) && parsed.elements.length > 0) {
                    if (!memoryClipboard || (parsed.copiedAt || 0) >= (memoryClipboard.copiedAt || 0)) {
                        return parsed.elements;
                    }
                }
            }
        }
    } catch {
        // Fallback to in-memory copy
    }
    return memoryClipboard?.elements || null;
}

/**
 * The elements of a slide after a gesture: it started from `from` and gives `next`, while `current` may already carry what
 * others did meanwhile. Only the values the gesture changed are ours.
 */
export function mergeElements(current, from, next) {
    if (current === from) return next;
    const was = new Map(from.map((el) => [el.id, el]));
    const now = new Map(next.map((el) => [el.id, el]));
    const merged = current.filter((el) => !was.has(el.id) || now.has(el.id)).map((el) => {
        const [old, ours] = [was.get(el.id), now.get(el.id)];
        return !old || ours === old ? el : { ...el, ...Object.fromEntries(Object.entries(ours).filter(([key, value]) => value !== old[key])) };
    });
    return [...merged, ...next.filter((el) => !was.has(el.id))];
}
