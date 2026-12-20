/**
 * Deterministic seeded PRNG + dual-pass hand-drawn cubic Bezier SVG path generator
 * inspired by Napkin AI's `data-stroke-treatment="hand"` engine.
 * Zero SVG filters, zero raster textures — pure crisp exportable vector paths.
 */

export function hashSeed(input) {
    const str = String(input ?? '0');
    let h = 2166136261 >>> 0;
    for (let i = 0; i < str.length; i += 1) {
        h ^= str.charCodeAt(i);
        h = Math.imul(h, 16777619) >>> 0;
    }
    return h || 1;
}

export function createRng(seed) {
    let s = (typeof seed === 'number' ? seed : hashSeed(seed)) >>> 0;
    return () => {
        s = (s + 0x6D2B79F5) >>> 0;
        let t = Math.imul(s ^ (s >>> 15), 1 | s);
        t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
        return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
    };
}

function r1(n) {
    return Math.round(n * 10) / 10;
}

/** Generate a single slightly organic cubic Bezier segment between two points. */
function wobblySegment(x1, y1, x2, y2, rng, roughness) {
    const dx = x2 - x1;
    const dy = y2 - y1;
    const len = Math.hypot(dx, dy);
    if (len < 1) return `L ${r1(x2)} ${r1(y2)}`;
    const nx = -dy / len;
    const ny = dx / len;
    const amp = Math.min(roughness * 1.45, Math.max(0.5, len * 0.014 * roughness));
    const bow1 = (rng() - 0.5) * 2 * amp;
    const bow2 = (rng() - 0.5) * 2 * amp;
    const t1 = 0.28 + rng() * 0.12;
    const t2 = 0.62 + rng() * 0.12;
    const c1x = x1 + dx * t1 + nx * bow1;
    const c1y = y1 + dy * t1 + ny * bow1;
    const c2x = x1 + dx * t2 + nx * bow2;
    const c2y = y1 + dy * t2 + ny * bow2;
    const ex = x2 + (rng() - 0.5) * roughness * 0.9;
    const ey = y2 + (rng() - 0.5) * roughness * 0.9;
    return `C ${r1(c1x)} ${r1(c1y)}, ${r1(c2x)} ${r1(c2y)}, ${r1(ex)} ${r1(ey)}`;
}

/** Clean SVG rounded rectangle path. */
export function cleanRoundedRectPath(x, y, w, h, rx = 14) {
    const r = Math.max(0, Math.min(rx, w / 2, h / 2));
    if (r <= 0.5) {
        return `M ${r1(x)} ${r1(y)} H ${r1(x + w)} V ${r1(y + h)} H ${r1(x)} Z`;
    }
    return [
        `M ${r1(x + r)} ${r1(y)}`,
        `H ${r1(x + w - r)}`,
        `Q ${r1(x + w)} ${r1(y)} ${r1(x + w)} ${r1(y + r)}`,
        `V ${r1(y + h - r)}`,
        `Q ${r1(x + w)} ${r1(y + h)} ${r1(x + w - r)} ${r1(y + h)}`,
        `H ${r1(x + r)}`,
        `Q ${r1(x)} ${r1(y + h)} ${r1(x)} ${r1(y + h - r)}`,
        `V ${r1(y + r)}`,
        `Q ${r1(x)} ${r1(y)} ${r1(x + r)} ${r1(y)}`,
        'Z',
    ].join(' ');
}

/** Dual-pass hand-drawn rounded rectangle stroke (Napkin Whiteboard look). */
export function sketchRoundedRectPaths(x, y, w, h, rx = 14, seed = 'rect', roughness = 1.2) {
    if (roughness <= 0) {
        return [cleanRoundedRectPath(x, y, w, h, rx)];
    }
    const r = Math.max(0, Math.min(rx, w / 2, h / 2));
    const rng = createRng(seed);
    const passes = [];

    for (let p = 0; p < 2; p += 1) {
        const j = roughness * (p === 0 ? 1 : 0.72);
        const ox = (rng() - 0.5) * j * 1.1;
        const oy = (rng() - 0.5) * j * 1.1;
        const x0 = x + ox;
        const y0 = y + oy;
        const x1 = x + w + (rng() - 0.5) * j;
        const y1 = y + h + (rng() - 0.5) * j;

        const pts = [
            // Start top-left after corner
            `M ${r1(x0 + r)} ${r1(y0 + (rng() - 0.5) * j)}`,
            // Top edge
            wobblySegment(x0 + r, y0, x1 - r, y0, rng, j),
            // Top-right corner
            r > 0 ? `Q ${r1(x1 + (rng() - 0.5) * j * 0.7)} ${r1(y0 + (rng() - 0.5) * j * 0.7)} ${r1(x1)} ${r1(y0 + r)}` : '',
            // Right edge
            wobblySegment(x1, y0 + r, x1, y1 - r, rng, j),
            // Bottom-right corner
            r > 0 ? `Q ${r1(x1 + (rng() - 0.5) * j * 0.7)} ${r1(y1 + (rng() - 0.5) * j * 0.7)} ${r1(x1 - r)} ${r1(y1)}` : '',
            // Bottom edge
            wobblySegment(x1 - r, y1, x0 + r, y1, rng, j),
            // Bottom-left corner
            r > 0 ? `Q ${r1(x0 + (rng() - 0.5) * j * 0.7)} ${r1(y1 + (rng() - 0.5) * j * 0.7)} ${r1(x0)} ${r1(y1 - r)}` : '',
            // Left edge
            wobblySegment(x0, y1 - r, x0, y0 + r, rng, j),
            // Top-left corner closing slightly past start for natural ink feel
            r > 0 ? `Q ${r1(x0 + (rng() - 0.5) * j * 0.7)} ${r1(y0 + (rng() - 0.5) * j * 0.7)} ${r1(x0 + r + (rng() - 0.2) * j * 1.5)} ${r1(y0 + (rng() - 0.5) * j)}` : '',
        ].filter(Boolean);

        passes.push(pts.join(' '));
    }
    return passes;
}

/** Clean SVG ellipse path. */
export function cleanEllipsePath(cx, cy, rx, ry) {
    return `M ${r1(cx - rx)} ${r1(cy)} A ${r1(rx)} ${r1(ry)} 0 1 0 ${r1(cx + rx)} ${r1(cy)} A ${r1(rx)} ${r1(ry)} 0 1 0 ${r1(cx - rx)} ${r1(cy)} Z`;
}

/** Dual-pass hand-drawn ellipse stroke. */
export function sketchEllipsePaths(cx, cy, rx, ry, seed = 'ell', roughness = 1.2) {
    if (roughness <= 0) {
        return [cleanEllipsePath(cx, cy, rx, ry)];
    }
    const rng = createRng(seed);
    const passes = [];
    const steps = 16;

    for (let p = 0; p < 2; p += 1) {
        const j = roughness * (p === 0 ? 1 : 0.7);
        const startAngle = rng() * 0.35;
        const pts = [];
        for (let i = 0; i <= steps + 1; i += 1) {
            const a = startAngle + (i / steps) * Math.PI * 2;
            const rJitterX = rx + (rng() - 0.5) * j * 2.1;
            const rJitterY = ry + (rng() - 0.5) * j * 2.1;
            pts.push([cx + Math.cos(a) * rJitterX, cy + Math.sin(a) * rJitterY]);
        }
        let d = `M ${r1(pts[0][0])} ${r1(pts[0][1])}`;
        for (let i = 1; i < pts.length - 1; i += 1) {
            const mx = (pts[i][0] + pts[i + 1][0]) / 2;
            const my = (pts[i][1] + pts[i + 1][1]) / 2;
            d += ` Q ${r1(pts[i][0])} ${r1(pts[i][1])} ${r1(mx)} ${r1(my)}`;
        }
        passes.push(d);
    }
    return passes;
}

/** Clean polygon path (for pyramids, funnels, chevrons, diamonds). */
export function cleanPolygonPath(points) {
    if (!points.length) return '';
    return points.map(([x, y], i) => `${i === 0 ? 'M' : 'L'} ${r1(x)} ${r1(y)}`).join(' ') + ' Z';
}

/** Dual-pass hand-drawn polygon stroke. */
export function sketchPolygonPaths(points, seed = 'poly', roughness = 1.2) {
    if (roughness <= 0 || points.length < 3) {
        return [cleanPolygonPath(points)];
    }
    const rng = createRng(seed);
    const passes = [];
    for (let p = 0; p < 2; p += 1) {
        const j = roughness * (p === 0 ? 1 : 0.72);
        const startX = points[0][0] + (rng() - 0.5) * j;
        const startY = points[0][1] + (rng() - 0.5) * j;
        let d = `M ${r1(startX)} ${r1(startY)}`;
        for (let i = 0; i < points.length; i += 1) {
            const [x1, y1] = points[i];
            const [x2, y2] = points[(i + 1) % points.length];
            d += ' ' + wobblySegment(x1, y1, x2, y2, rng, j);
        }
        passes.push(d);
    }
    return passes;
}

/** Line or cubic Bezier connector path (single or organic hand-drawn wobble). */
export function sketchLinePath(x1, y1, x2, y2, seed = 'line', roughness = 1.1) {
    if (roughness <= 0) {
        return `M ${r1(x1)} ${r1(y1)} L ${r1(x2)} ${r1(y2)}`;
    }
    const rng = createRng(seed);
    return `M ${r1(x1)} ${r1(y1)} ${wobblySegment(x1, y1, x2, y2, rng, roughness)}`;
}

/** Organic cubic Bezier curve connector (for hub-spoke, cycles, flowcharts). */
export function sketchCurvePath(x1, y1, cx1, cy1, cx2, cy2, x2, y2, seed = 'curve', roughness = 1.0) {
    if (roughness <= 0) {
        return `M ${r1(x1)} ${r1(y1)} C ${r1(cx1)} ${r1(cy1)}, ${r1(cx2)} ${r1(cy2)}, ${r1(x2)} ${r1(y2)}`;
    }
    const rng = createRng(seed);
    const j = roughness * 2.2;
    return `M ${r1(x1)} ${r1(y1)} C ${r1(cx1 + (rng() - 0.5) * j)} ${r1(cy1 + (rng() - 0.5) * j)}, ${r1(cx2 + (rng() - 0.5) * j)} ${r1(cy2 + (rng() - 0.5) * j)}, ${r1(x2)} ${r1(y2)}`;
}

/** Hand-drawn open-V arrowhead at tip (x, y) pointing along `angle` radians. */
export function sketchArrowheadPath(tipX, tipY, angle, size = 11, seed = 'arr', roughness = 1.0) {
    const spread = 0.48;
    const rng = createRng(seed);
    const j = roughness > 0 ? roughness * 0.9 : 0;
    const x1 = tipX - Math.cos(angle - spread) * size + (rng() - 0.5) * j;
    const y1 = tipY - Math.sin(angle - spread) * size + (rng() - 0.5) * j;
    const x2 = tipX - Math.cos(angle + spread) * size + (rng() - 0.5) * j;
    const y2 = tipY - Math.sin(angle + spread) * size + (rng() - 0.5) * j;
    return `M ${r1(x1)} ${r1(y1)} L ${r1(tipX)} ${r1(tipY)} L ${r1(x2)} ${r1(y2)}`;
}

/** Subtle diagonal marker hatch lines inside a box (used for Marker Workshop style). */
export function sketchHatchPath(x, y, w, h, seed = 'hatch', spacing = 14) {
    const rng = createRng(seed);
    const lines = [];
    for (let offset = -h; offset < w + h; offset += spacing) {
        const sx = Math.max(x, x + offset);
        const sy = Math.min(y + h, y + h - Math.max(0, -offset));
        const ex = Math.min(x + w, x + offset + h);
        const ey = Math.max(y, y + Math.max(0, offset + h - w));
        if (Math.hypot(ex - sx, ey - sy) > 8) {
            lines.push(`M ${r1(sx + (rng() - 0.5) * 1.5)} ${r1(sy)} L ${r1(ex + (rng() - 0.5) * 1.5)} ${r1(ey)}`);
        }
    }
    return lines.join(' ');
}
