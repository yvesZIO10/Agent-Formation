import { TAU, clamp, ease, grain } from './drawing.mjs';

export function landscape(pen, palette, t, v, slug) {
    const { disk, box, line, alpha, poly, local, dots } = pen;
    const { ink, accent, second, paper } = palette;
    const gilded = slug === 'gilded-illumination', inkWash = slug === 'ink-wash';
    const xSun = 430 + Math.sin(v * 2.7) * 70, ySun = 177 - 98 * ease(t, 0, 0.78);
    const sun = inkWash ? accent : (v % 2 ? second : accent);
    if (gilded || slug === 'paper-lantern') {
        for (let i = 0; i < 78; i++) {
            alpha(0.65 + 0.3 * Math.sin(i + t * TAU), () => {
                disk(grain(i) * 628, 7 + grain(i + 23) * 180, 0.7 + grain(i + 7) * 1.6, ink);
            });
        }
    }
    local(xSun, ySun, t * 0.4, () => {
        disk(0, 0, 41, sun);
        if (gilded || slug === 'stained-glass' || slug === 'crayon-book') {
            disk(0, 0, 45, sun, 1);
            for (let i = 0; i < 44; i++) local(0, 0, TAU * i / 44, () => {
                poly([[45, -2], [i % 2 ? 57 : 67, 0], [45, 2]], sun);
            });
        }
    });
    for (let layer = 0; layer < 4; layer++) {
        const shift = (layer + 1) ** 2 * (t - 0.4) * 6;
        const ridge = [];
        const step = ['papercut-red', 'stained-glass'].includes(slug) ? 32 : 4;
        for (let x = -100; x <= 785; x += step) {
            const high = 36 * Math.sin(x / 105 + layer * 2 + v) + 17 * Math.cos(x / 32 + v * 3 + layer);
            const y = 151 + layer * 42 + high + (grain(x + layer * 20) - 0.5) * (inkWash ? 7 : 3);
            ridge.push([x - shift, y]);
        }
        const tint = layer % 2 && !inkWash ? second : ink;
        const shape = [[-120, 365], ...ridge, [805, 365]];
        poly(shape, paper);
        alpha((layer + 1) * (inkWash ? 0.12 : 0.17), () => poly(shape, tint));
        line(ridge, tint, slug === 'ukiyoe' ? 2.5 : 1);
        if (inkWash || slug === 'colored-pencil' || slug === 'urban-sketch') {
            alpha(0.24, () => ridge.forEach(([x, y], i) => line([[x, y], [x - 12, y + 8 + 27 * grain(i)]], tint, 0.8)));
        }
        if (layer === 2) {
            for (let i = 0; i < 10; i++) {
                const [x, y] = ridge[Math.floor((0.18 + grain(i * 37) * 0.64) * ridge.length)];
                local(x, y, 0.03 * Math.sin(i + t * TAU), () => {
                    const h = 28 + grain(i + 11) * 54;
                    box(-1, -h, 2, h + 2, ink);
                    for (let j = 0; j < 3; j++) {
                        const base = -h * (0.64 - j * 0.19);
                        poly([[-7 - j * 3, base], [0, base - h * 0.43], [7 + j * 3, base]], ink);
                    }
                });
            }
        }
    }
    if (slug === 'stained-glass') {
        for (let x = -192; x < 695; x += 76) line([[x, 0], [x + 180, 360]], ink, 3);
    }
    if (slug === 'paper-lantern') {
        for (let i = 0; i < 5; i++) {
            local(55 + i * 128 + 14 * Math.sin(i + t * 4), 270 - ((t * 172 + i * 91) % 286), 0, () => {
                box(-14, -18, 28, 36, accent, 10);
                box(-10, 15, 20, 4, ink);
                disk(0, 2, 6, paper);
            });
        }
    } else {
        for (let i = 0; i < 3; i++) local(72 + i * 35 + 253 * t, 110 - i * 16 + 6 * Math.sin(t * TAU + i), 0, () => {
            const wing = 5 * Math.cos(t * TAU * 3 + i);
            line([[-9, wing], [-4, wing * 0.7], [0, 2], [5, wing * 0.6], [10, wing]], ink, 2);
        });
    }
    if (gilded) {
        for (const y of [6, 354]) {
            box(0, y - 3, 640, 6, sun);
            for (let x = 10; x < 640; x += 18) disk(x, y, 2, ink);
        }
        for (const x of [6, 634]) box(x - 2, 6, 4, 348, sun);
    }
    if (slug === 'impasto' || slug === 'crayon-book' || slug === 'watercolor') {
        alpha(0.19, () => {
            for (let i = 1; i < 380; i++) {
                const x = grain(i) * 640, y = grain(i + 8) * 360;
                line([[x, y], [x + 8, y - 4], [x + 13, y - 4]], i % 3 ? paper : ink, slug === 'impasto' ? 6 : 1.5);
            }
        });
    }
    dots(840, ink, 0.1);
}

export function sketch(pen, { paper, ink, accent, second }, t, v, slug) {
    const { trace, box, grid, disk, dots, line, local, label, alpha } = pen;
    const chalk = slug === 'chalkboard';
    if (['ipad-sketch', 'sketchnote'].includes(slug)) grid(21, ink, 0.08);
    if (chalk) {
        box(0, 348, 640, 12, second);
        box(510, 341, 28, 6, ink, 2);
        dots(2200, ink, 0.17);
    }
    const points = [[90, 279], [169, 279], [169, 195], [126, 195], [258, 69], [399, 195],
        [354, 195], [354, 279], [278, 279], [278, 208], [242, 208], [242, 279], [169, 279]];
    if (slug !== 'one-line') points.push([396, 279], [468, 279], [468, 126]);
    const width = slug === 'marker-paper' ? 7 : slug === 'one-line' ? 2 : 4;
    if (chalk || slug === 'marker-paper') {
        alpha(0.42, () => {
            for (let i = 0; i < 4; i++) trace(points.map(([x, y], j) =>
                [x + 5 * (grain(i * 18 + j) - 0.5), y + grain(i + j) * 4]), ease(t, 0, 0.7), ink, 1);
        });
    }
    const [x, y] = trace(points, ease(t, 0, 0.7), ink, width);
    alpha(ease(t, 0.45, 0.72), () => {
        for (let k = 0; k < 8; k++) line([[177, 220 + 7 * k], [212, 193 + 7 * k]], second, 1.5);
    });
    if (t < 0.7) local(x, y, v % 2 ? -0.18 : 0.23, () => {
        disk(0, 0, 5, accent);
        if (slug !== 'one-line') {
            line([[3, -4], [16, -16], [16, -9], [3, -4]], ink, 1.6);
            line([[16, -14], [58, -47]], accent, 10);
        }
    });
    const reveal = ease(t, 0.63, 0.92);
    if (slug === 'stick-explainer') {
        local(470, 231, 0, () => {
            disk(0, -42, 18, paper);
            disk(0, -42, 18, ink, 3);
            line([[0, -24], [0, 17], [-16, 47]], ink, 4);
            line([[0, 17], [19, 47]], ink, 4);
            line([[-48, 20 - 54 * reveal], [0, -7], [29, 8]], ink, 4);
        });
    } else if (reveal > 0) {
        disk(468, 130, 50, second, width, -1.58, -1.58 + TAU * reveal);
        disk(468, 130, 44 * reveal, paper);
        trace([[444, 132], [462, 149], [493, 106]], ease(t, 0.75, 0.98), accent, 7);
    }
    if (slug === 'sketchnote') label('01', 64, 87, 32, accent, 'Newsreader');
    trace([[113, 294], [282, 291], [412, 295]], ease(t, 0.72, 1), accent, 3);
}

export function panels(pen, { paper, ink, accent, second }, t, v, slug) {
    const { ctx, box, disk, line, local, alpha, poly } = pen;
    const manga = slug === 'manga-panels';
    const cols = manga ? 3 : (slug === 'comic-history' ? 2 : 1);
    for (let i = 0; i < cols; i++) {
        const w = 608 / cols, u = clamp(t * cols - i);
        local(16 + i * w, 16, 0, () => {
            box(0, 0, w - 6, 328, ink);
            ctx.beginPath();
            ctx.rect(4, 4, w - 14, 320);
            ctx.clip();
            box(4, 4, w - 14, 320, paper);
            alpha(0.27, () => {
                disk(w * 0.72, 99, 75, second);
                for (let j = 0; j < 42; j++) {
                    const x = grain(j) * w - (t * 190 + 8 * j) % 100;
                    line([[x, j * 8], [x + 17 + grain(j + 6) * 79, j * 8]], j % 3 ? accent : ink, 1.5);
                }
            });
            box(0, 265, w, 65, second);
            const travel = ease(u, 0.06, 0.93);
            const y = 219 - (74 + v * 5) * Math.sin(travel * Math.PI);
            local(w * (0.28 + 0.44 * travel), y, Math.sin(u * TAU) * 0.12, () => {
                for (const side of [-1, 1]) {
                    const stride = Math.sin(u * Math.PI) * side;
                    line([[side * 10, 14], [side * 16 + stride * 9, 28], [side * 13 + stride * 19, 42]], ink, 7);
                    line([[side * 13 + stride * 19, 42], [side * 13 + stride * 19 + 7, 42]], ink, 10);
                    line([[side * 22, 4], [side * 35, 14 - Math.abs(stride) * 34], [side * 47, 5 - Math.abs(stride) * 28]], ink, 6);
                }
                const brows = 2 + 5 * ease(u, 0.25, 0.6);
                box(-35, -38, 70, 64, ink, v === 1 ? 32 : 12);
                box(-31, -34, 62, 56, accent === ink ? paper : accent, v === 1 ? 29 : 9);
                box(-20, -25, 46, 29, paper, 12);
                for (const x of [-7, 14]) {
                    disk(x, -9, 4, ink);
                    line([[x - 4, -13 - brows], [x + 5, -13 - brows]], ink, 2);
                }
                if (slug === 'scifi-toon') {
                    line([[0, -39], [0, -57]], ink, 3);
                    disk(0, -57, 6, second);
                }
                if (u > 0.75) for (let j = 0; j < 4; j++) {
                    const x = 41 + j * 10;
                    poly([[31, -36], [x - 4, -85 + j * 12], [x + 4, -80 + j * 12]], ink);
                }
            });
        });
    }
}

export function poster(pen, { paper, ink, accent, second }, t, v, slug) {
    const { ctx, local, line, box, disk, dots, label, alpha, poly } = pen;
    const press = ease(t, 0, 0.55);
    local(197 - 40 * press, 164, -0.1 + 0.1 * press, () => {
        disk(0, 0, 114, accent);
        ctx.beginPath();
        ctx.arc(0, 0, 109, 0, TAU);
        ctx.clip();
        alpha(0.64, () => {
            const print = ['woodcut', 'engraving'].includes(slug);
            if (print) {
                for (let i = -180; i <= 190; i += slug === 'engraving' ? 4 : 7) {
                    line([[-135, i + 77], [4, i + Math.sin(i / 31) * 16], [144, i - 88]], paper, 2);
                }
            } else {
                for (let i = -11; i <= 11; i++) for (let j = -11; j <= 11; j++) {
                    disk(i * 10, j * 10, 1.1 + (i + 11) / 8, paper);
                }
            }
        });
    });
    const offset = 192 * (1 - ease(t, 0.13, 0.77));
    local(-offset, 0, 0, () => {
        poly([[0, 288], [175, 177], [240, 210], [336, 88], [456, 258], [581, 186], [640, 263], [640, 370], [0, 370]], second);
        for (let i = 0; i < 20; i++) {
            const y = 260 + i * 5;
            line([[0, y + 27], [292, y - 11], [650, y + Math.sin(i / 3) * 9]], i % 2 ? ink : paper, i % 4 ? 1 : 3);
        }
    });
    local(350, 102 - (1 - ease(t, 0.32, 0.86)) * 180, v === 1 || v === 7 ? -0.1 : 0, () => {
        box(-11, -57, 258, 78, paper);
        if (slug === 'risograph' || slug === 'pop-art') label('HORIZON', 4, 3, 48, accent);
        label('HORIZON', 0, 0, 48, ink, v % 2 ? 'Inter' : 'Newsreader');
        box(0, 12, 227 * ease(t, 0.52, 1), 4, ink);
    });
    dots(1400, ink, 0.15);
}

export function shapes(pen, { paper, ink, accent, second }, t, v, slug) {
    const { local, box, disk, label, line, alpha } = pen;
    const turn = ease(t, 0.1, 0.92);
    const deco = slug === 'art-deco', space = slug === 'flat-space-explainer';
    for (let i = 0; i < 4; i++) {
        const x = 145 + 46 * i;
        local(x, 167, (i + 1) * turn * Math.PI / 2, () => {
            if (deco) {
                for (let j = 0; j < 7; j++) line([[-86, 72 - j * 10], [0, -92 + j * 12], [86, 72 - j * 10]], ink, 1);
            } else if (space || slug === 'spy-titles') {
                disk(0, 0, 60 + i * 18, ink, 1.7);
                disk(0, 60 + i * 18, 7 + i, i % 2 ? second : accent);
            } else {
                alpha(i > 0 ? 0.76 : 1, () => {
                    const s = 56 + 27 * ease(t, i * 0.12, 0.64 + i * 0.1);
                    disk(0, 0, s, [ink, accent, second, ink][i], 0, 0, Math.PI);
                    if (i % 2) box(-s, -s * 0.58, s, s * 0.58, paper);
                });
            }
        });
    }
    local(383, 127 + (1 - ease(t, 0, 0.49)) * 64, 0, () => {
        const font = deco ? 'Newsreader' : 'Inter';
        box(0, -32, 18 + 156 * turn, 5, accent);
        label('EN', 0, 22, 48, ink, font);
        label('VUE', 0, 92, 86, ink, font);
        for (let j = 0; j < 9; j++) {
            box(j * 20, 117, 12, 4 + 24 * Math.abs(Math.sin(j * 0.53 + t * 6 + v)), j === 0 ? accent : ink);
        }
    });
}
