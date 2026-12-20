import { TAU, clamp, ease, grain } from './drawing.mjs';

export function model(pen, { ink, paper, accent, second }, t, v, slug) {
    const { local, box, disk, line, poly, alpha } = pen;
    const brick = slug === 'brick-toy', glass = slug === 'glass-product';
    const size = 39, step = 18, pitch = 31;
    const offset = Math.sin(t * Math.PI) * 4;
    const tile = (x, y, h, color) => {
        const top = [[x - size, y], [x + offset, y - step], [x + size, y], [x - offset, y + step]];
        const left = [[x - size, y], [x - offset, y + step], [x - offset, y + step + h], [x - size, y + h]];
        const right = [[x + size, y], [x - offset, y + step], [x - offset, y + step + h], [x + size, y + h]];
        for (const face of [left, right, top]) {
            poly(face, color);
            alpha(face === right ? 0.32 : 0.14, () => poly(face, face === top ? paper : ink));
            line([...face, face[0]], glass ? paper : ink, glass ? 1.5 : 0.65);
        }
        if (brick) {
            for (const a of [-1, 1]) for (const b of [-1, 1]) {
                local(x + (a - b) * 9, y + (a + b) * 4.6, 0, () => {
                    pen.ctx.scale(1, 0.5);
                    disk(0, -5, 6, ink);
                    disk(0, -8, 6, color);
                    disk(0, -8, 6, ink, 1);
                });
            }
        }
    };
    local(320, 146, 0, () => {
        alpha(0.16, () => poly([[-222, 90], [0, -13], [232, 88], [0, 193]], ink));
        for (let i = 0; i < 5; i++) for (let j = 0; j < 5; j++) {
            const x = (i - j) * size, y = (i + j) * step;
            const pick = grain(i * 8 + j + v);
            tile(x, y, 12, pick < 0.16 ? second : paper);
            const layers = i === 2 && j === 2 ? 5 : Math.max(0, Math.round((pick - 0.28) * 4));
            for (let k = 0; k < layers; k++) {
                const start = (i + j) * 0.04 + k * 0.114;
                const raised = ease(t, start, start + 0.28);
                if (!raised) continue;
                const bounce = Math.sin(raised * TAU) * (1 - raised) * 5;
                const height = pitch * raised;
                const top = y - pitch * k - height + bounce;
                const color = (i + k + v) % 3 === 0 ? accent : second;
                if (slug === 'lowpoly-island' && k === layers - 1) {
                    poly([[x - size, y - k * pitch], [x, top - height], [x, y - k * pitch + step]], color);
                    poly([[x + size, y - k * pitch], [x, top - height], [x, y - k * pitch + step]], ink);
                } else {
                    alpha(glass ? 0.52 : 1, () => tile(x, top, height - bounce, color));
                }
            }
        }
        if (slug === 'isometric-picture-book') {
            for (let k = 0; k < 4; k++) {
                const x = 192 - k * 25 - t * 125;
                const y = 105 + (192 - x) * 0.44;
                box(x - 3, y - 18, 6, 18, ink, 2);
                disk(x, y - 23, 4, k % 2 ? accent : ink);
            }
        }
    });
    if (slug === 'crayon-world') pen.dots(2200, ink, 0.23);
}

export function mechanism(pen, { ink, accent, second, paper }, t, v, slug) {
    const { local, label, box, disk, line, trace, grid, alpha } = pen;
    grid(slug === 'blueprint' ? 18 : 40, ink, 0.075);
    const takeApart = ['teardown', 'instruction-manual'].includes(slug);
    const q = takeApart ? 1 - ease(t, 0.21, 0.91) : ease(t, 0, 0.55);
    const rotation = (4 + v / 3) * ease(t, 0.31, 1);
    const gear = (x, y, teeth, angle, color) => {
        const r = teeth * 5;
        local(x, y, angle, () => {
            for (let i = 0; i < teeth; i++) local(0, 0, i * TAU / teeth, () => {
                box(-7, r - 9, 14, 16, color, 2);
            });
            disk(0, 0, r - 6, color);
            disk(0, 0, r - 14, paper);
            disk(0, 0, r - 19, color, 1.5);
            for (let i = 0; i < 6; i++) local(0, 0, i * TAU / 6, () => {
                box(-4, 0, 8, r - 12, color);
            });
            disk(0, 0, 19, color);
            disk(0, 0, 9, paper);
        });
        alpha(0.4, () => {
            line([[x - r - 23, y], [x + r + 23, y]], ink);
            line([[x, y - r - 21], [x, y + r + 21]], ink);
        });
    };
    const x1 = 212 - 62 * (1 - q), x2 = 362 + 62 * (1 - q);
    gear(x1, 192, 18, rotation, ink);
    gear(x2, 192, 12, -rotation * 1.5 + Math.PI / 12, accent);
    const lead = [[x2 + 20, 158], [485, 76], [562, 76]];
    trace(lead, ease(t, 0.12, 0.77), second, 1.8);
    alpha(ease(t, 0.48, 0.81), () => {
        label('02', 544, 68, 18, ink, 'JetBrains Mono');
        disk(x2 + 20, 158, 4, second);
    });
    trace([[x1, 303], [x1, 318], [x2, 318], [x2, 304]], ease(t, 0.28, 0.98), ink, 1.5);
}

export function route(pen, { paper, ink, accent, second }, t, v, slug) {
    const { grid, line, box, poly, disk, trace, alpha, label } = pen;
    const graph = slug === 'dataviz' || slug === 'data-physical';
    const nodes = graph ? [[66, 251], [170, 192], [269, 210], [370, 100], [477, 156], [569, 64]]
        : [[53, 246], [161, 246], [223, 184], [342, 184], [439, 87], [572, 87]];
    grid(36, ink, 0.08);
    if (graph) {
        line([[54, 51], [54, 290], [601, 290]], ink, 1.7);
        nodes.forEach(([x, y], i) => {
            const rise = ease(t, i * 0.102, 0.38 + 0.102 * i);
            const head = 286 - (286 - y) * rise;
            alpha(0.48, () => box(x - 12, head, 36, 286 - head, second));
            if (slug === 'data-physical') poly([[x - 12, head], [x - 3, head - 7], [x + 32, head - 7], [x + 24, head]], ink);
        });
    } else {
        const streets = [[[-8, 110], [158, 110], [223, 184], [223, 301], [287, 365]],
            [[162, -4], [268, 92], [268, 184], [378, 294], [653, 294]],
            [[345, -12], [345, 43], [520, 218], [647, 218]],
            [[0, 312], [161, 312], [161, 246], [272, 135], [551, 135], [595, 179]]];
        streets.forEach((pts, i) => {
            alpha(0.34, () => trace(pts, ease(t, i * 0.06, 0.56 + i * 0.09), i % 2 ? ink : second, 5));
        });
    }
    const [x, y] = trace(nodes, ease(t, graph ? 0.15 : 0, 0.95), accent, 7);
    nodes.forEach(([x1, y1], i) => {
        const r = 3 + 5 * ease(t, i * 0.14, 0.19 + i * 0.14);
        disk(x1, y1, r + 2, ink);
        disk(x1, y1, r, paper);
        if (slug === 'transit-map' || i === 0 || i === nodes.length - 1) label(String(i + 1).padStart(2, '0'), x1, y1 - 19, 14, ink, 'JetBrains Mono', 'center');
    });
    disk(x, y, 14 + 6 * Math.sin(t * 4 * Math.PI + v) ** 2, accent, 2.5);
    if (slug === 'pip-simulation') {
        disk(540, 263, 55, ink);
        disk(540, 263, 50, paper);
        disk(540, 263, 35, second, 6, -Math.PI / 2, TAU * t - Math.PI / 2);
    }
}

export function monitor(pen, { paper, ink, accent, second }, t, v, slug) {
    const { box, disk, label, line, local, alpha, grid, poly } = pen;
    const sheet = slug === 'spreadsheet';
    const press = ease(t, 0.32, 0.44);
    if (slug === 'hologram-hud') grid(20, accent, 0.15);
    local(321, 178, slug === 'desktop-flythrough' ? (0.5 - t) * 0.21 : 0, () => {
        box(-248, -139, 496, 278, ink, 13);
        box(-246, -107, 492, 244, paper, 10);
        for (let i = 0; i < 3; i++) disk(-226 + i * 14, -123, 3.7, i ? paper : accent);
        label('01', -216, -61, 20, ink, 'JetBrains Mono');
        if (sheet) {
            for (let i = 0; i < 6; i++) line([[-222 + i * 88, -43], [-222 + i * 88, 109]], ink, 1);
            for (let j = 0; j < 6; j++) line([[-222, -43 + 30 * j], [218, -43 + 30 * j]], ink, 1);
            alpha(0.2 + 0.34 * press, () => box(-134, -43, 88 * (1 + 2 * press), 90, accent));
            for (let i = 0; i < 3; i++) {
                for (let j = 0; j < 3; j++) label(String(5 + 3 * i + j), -99 + i * 88, -22 + j * 30, 15, ink, 'JetBrains Mono');
            }
            if (t > 0.6) label('81', 166, 98, 19, ink, 'JetBrains Mono');
        } else {
            for (let i = 0; i < 4; i++) {
                const y = -26 + 41 * i;
                alpha(0.15, () => box(-212, y - 9, 418, 17, ink, 6));
                box(-212, y - 9, 35 + (320 - 52 * i) * ease(t, 0.36 + i * 0.09, 0.68 + i * 0.09), 17, i === v % 4 ? accent : second, 6);
            }
        }
        box(127, -90, 84, 31, press < 0.6 ? ink : accent, 7);
        line([[151, -75], [181, -75]], paper, 3);
        line([[174, -82], [181, -75], [174, -68]], paper, 2);
        local(52 + 124 * ease(t, 0, 0.34), 39 - 107 * ease(t, 0, 0.34) + 75 * ease(t, 0.55, 1), 0, () => {
            if (press > 0 && press < 1) alpha(1 - press, () => disk(0, 0, 32 * press, second, 3));
            const cursor = [[0, 0], [5, 23], [11, 16], [22, 16], [0, 0]];
            poly(cursor, ink);
            line(cursor, paper, 1.5);
        });
    });
    if (slug === 'one-bit-dither') pen.dots(2700, ink, 0.25, 1);
}

export function scope(pen, { ink, paper, accent, second }, t, v, slug) {
    const { ctx, grid, disk, line, box, alpha, label } = pen;
    grid(v % 2 ? 24 : 32, ink, 0.1);
    const x = 35 + 568 * ease(t, 0, 0.88);
    const scan = slug === 'microscope' || slug === 'thermal-camera';
    for (let k = 0; k < (scan ? 13 : 92); k++) {
        const a = 58 + grain(k + 12) * 524;
        const b = 46 + grain(k + 112) * 261;
        const color = k % 4 ? ink : second;
        alpha(a < x ? 0.73 : 0.17, () => {
            if (scan) {
                const size = 8 + 27 * grain(k + 24) + 2 * Math.sin(k + TAU * t);
                disk(a, b, size, color, 1.6);
                disk(a + 3, b, size * 0.42, k % 2 ? second : accent);
            } else if (slug === 'lidar-survey') {
                for (let j = 0; j < 17; j++) disk(a + j, b + 12 * Math.sin(j / 18 + a), 0.95, color);
            } else {
                box(a, b, 7 + grain(k + v) * 26, 8 + k % 21, color);
            }
        });
    }
    for (const i of [1, -1]) for (const j of [1, -1]) {
        const a = 320 + i * 285, b = 180 + j * 154;
        line([[a - i * 28, b], [a, b], [a, b - j * 28]], ink, 2);
    }
    const focus = ease(t, 0.4, 0.84);
    if (slug === 'archive-lighttable') {
        ctx.save();
        ctx.beginPath();
        ctx.arc(x, 180, 73, 0, TAU);
        ctx.clip();
        alpha(0.4, () => box(0, 0, 640, 360, paper));
        ctx.restore();
    } else {
        box(x, 32, 2, 296, accent);
    }
    const r = 98 - 54 * focus;
    disk(354, 163, r, accent, 2);
    disk(354, 163, 13, ink, 1.5);
    line([[330, 163], [378, 163]], ink);
    line([[354, 139], [354, 187]], ink);
    alpha(focus, () => {
        box(394, 91, 65, 23, ink, 4);
        label('A – 0' + (v + 1), 427, 107, 13, paper, 'JetBrains Mono', 'center');
    });
}

export function flow(pen, { ink, accent, second }, t, v, slug) {
    const { grid, line, disk, trace, alpha, local } = pen;
    const electric = slug === 'circuit-board', field = slug === 'flow-field';
    if (electric || slug === 'oscilloscope-math') grid(25, ink, 0.1);
    const count = field ? 21 : (electric ? 7 : v === 2 ? 2 : 4);
    for (let j = 0; j < count; j++) {
        const y = 180 + (j - (count - 1) / 2) * (field ? 9 : 26);
        const points = electric ? [[-4, y], [132, y], [202, y - 70], [330, y - 70], [462, y + 62], [600, y + 62]]
            : Array.from({ length: 151 }, (_, i) => {
                const u = i / 150;
                const envelope = 12 + 81 * Math.sin(Math.PI * u) ** 2;
                return [u * 650 - 5, y + Math.sin(u * TAU * (v === 2 ? 3.5 : 1.6) - t * 7 + j * 0.3) * envelope];
            });
        const color = [ink, accent, second][j % 3];
        if (slug === 'firefly-pointillism') {
            points.forEach(([x, b], i) => {
                const d = grain(i + 103 * j);
                alpha(0.37 + 0.53 * d, () => disk(x, b + 23 * (d - 0.5), 1 + 2.4 * d, color));
            });
        } else {
            alpha(0.23, () => line(points, color, field ? 0.95 : 3.8));
            if (slug === 'neon-tubes') alpha(0.13, () => line(points, color, 18));
            const [a, b] = trace(points, clamp(1.4 * t - j / count * 0.4), color, field ? 1.3 : 3.1);
            local(a, b, 0, () => {
                disk(0, 0, field ? 2 : 5, color);
                if (electric) disk(0, 0, 8, color, 1.25);
            });
        }
    }
}
