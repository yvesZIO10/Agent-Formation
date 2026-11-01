'use strict';

import { __ } from '../base/translate';

/**
 * Les couleurs de l'éditeur de palettes du panneau Cinéma : conversions,
 * extraction depuis une image, harmonies de la roue chromatique, tirage au
 * hasard. Aucune dépendance (ni DOM, ni Alpine) : tout se teste seul.
 *
 * Teinte h en degrés [0, 360), saturation s et valeur v dans [0, 1].
 */

/** Les bornes du serveur (User\Domain\ValueObjects\Preferences). */
export const MAX_PALETTE_COLORS = 12;
export const MAX_COLOR_PALETTES = 24;

/**
 * Les harmonies de la roue : l'écart de teinte de chaque couleur à la
 * principale. « Libre » laisse chaque poignée bouger seule.
 */
// Getters: the label is translated when shown, once the catalogue has loaded.
export const HARMONIES = [
    { key: 'custom', get label() { return __('Freeform'); }, offsets: null },
    { key: 'analogous', get label() { return __('Analogous'); }, offsets: [0, -30, 30] },
    { key: 'complementary', get label() { return __('Complementary'); }, offsets: [0, 180] },
    { key: 'triad', get label() { return __('Triad'); }, offsets: [0, 120, 240] },
    { key: 'square', get label() { return __('Square'); }, offsets: [0, 90, 180, 270] },
    { key: 'split', get label() { return __('Split complementary'); }, offsets: [0, 150, 210] },
];

const clamp = (n, min, max) => Math.min(max, Math.max(min, n));
const wrap = h => ((h % 360) + 360) % 360;

export function isHex(value) {
    return /^#[0-9a-f]{6}$/i.test(String(value || '').trim());
}

export function hexToRgb(hex) {
    const n = parseInt(String(hex).trim().slice(1), 16);

    return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
}

export function rgbToHex(r, g, b) {
    return '#' + [r, g, b]
        .map(c => clamp(Math.round(c), 0, 255).toString(16).padStart(2, '0'))
        .join('')
        .toUpperCase();
}

export function rgbToHsv(r, g, b) {
    r /= 255; g /= 255; b /= 255;
    const max = Math.max(r, g, b);
    const d = max - Math.min(r, g, b);
    let h = 0;

    if (d) {
        if (max === r) h = ((g - b) / d) % 6;
        else if (max === g) h = (b - r) / d + 2;
        else h = (r - g) / d + 4;
    }

    return { h: wrap(h * 60), s: max ? d / max : 0, v: max };
}

export function hsvToHex({ h, s, v }) {
    const f = n => {
        const k = (n + wrap(h) / 60) % 6;
        return v - v * s * Math.max(0, Math.min(k, 4 - k, 1));
    };

    return rgbToHex(f(5) * 255, f(3) * 255, f(1) * 255);
}

export function hexToHsv(hex) {
    return rgbToHsv(...hexToRgb(hex));
}

/** Noir ou blanc, selon ce qui se lit le mieux sur la couleur. */
export function readableOn(hex) {
    const [r, g, b] = hexToRgb(hex);

    return (0.299 * r + 0.587 * g + 0.114 * b) > 150 ? '#000000' : '#FFFFFF';
}

/**
 * Position sur la roue (x, y dans [0, 1]) : le rouge en haut, la teinte
 * tourne dans le sens horaire comme le conic-gradient CSS, la saturation
 * part du centre blanc vers le bord.
 */
export function hsvToWheel({ h, s }) {
    const a = (h * Math.PI) / 180;

    return { x: 0.5 + (s / 2) * Math.sin(a), y: 0.5 - (s / 2) * Math.cos(a) };
}

export function wheelToHs(x, y) {
    const dx = x - 0.5;
    const dy = y - 0.5;

    return {
        h: wrap((Math.atan2(dx, -dy) * 180) / Math.PI),
        s: clamp(Math.sqrt(dx * dx + dy * dy) * 2, 0, 1),
    };
}

/**
 * Les couleurs d'une harmonie autour de la principale : même saturation,
 * teintes décalées ; chaque couleur garde sa valeur si on la connaît.
 */
export function harmonyColors(main, offsets, values = []) {
    return offsets.map((offset, i) => hsvToHex({
        h: main.h + offset,
        s: main.s,
        v: values[i] ?? main.v,
    }));
}

/**
 * Une palette au hasard, agréable plutôt que criarde : saturation et valeur
 * modérées, teintes tirées d'une harmonie (libre = analogue étalée sur 5).
 */
export function randomPalette(harmonyKey = 'custom', rand = Math.random) {
    const harmony = HARMONIES.find(item => item.key === harmonyKey);
    const offsets = harmony?.offsets || [0, -24, 24, -48, 48];
    const main = { h: rand() * 360, s: 0.35 + rand() * 0.4, v: 0.45 + rand() * 0.45 };
    const values = offsets.map((_, i) => (i === 0 ? main.v : clamp(main.v + (rand() - 0.5) * 0.4, 0.2, 0.95)));

    return harmonyColors(main, offsets, values);
}

/** La couleur moyenne d'un carré de 3 px autour d'un point (x, y dans [0, 1]). */
export function sampleColor(data, width, height, x, y) {
    const cx = clamp(Math.round(x * (width - 1)), 0, width - 1);
    const cy = clamp(Math.round(y * (height - 1)), 0, height - 1);
    let r = 0, g = 0, b = 0, n = 0;

    for (let yy = Math.max(0, cy - 1); yy <= Math.min(height - 1, cy + 1); yy++) {
        for (let xx = Math.max(0, cx - 1); xx <= Math.min(width - 1, cx + 1); xx++) {
            const i = (yy * width + xx) * 4;
            r += data[i]; g += data[i + 1]; b += data[i + 2]; n++;
        }
    }

    return rgbToHex(r / n, g / n, b / n);
}

/**
 * Les k couleurs dominantes d'une image (pixels RGBA), par k-moyennes, avec
 * pour chacune le point de l'image qui lui ressemble le plus -- là où l'on
 * pose sa pipette. Départ déterministe (points les plus éloignés), donc la
 * même image donne toujours la même palette. Triées du clair au sombre.
 *
 * @returns {{hex: string, x: number, y: number}[]}
 */
export function extractPalette(data, width, height, k = 5) {
    const step = Math.max(1, Math.floor(Math.sqrt((width * height) / 4000)));
    const pixels = [];

    for (let y = 0; y < height; y += step) {
        for (let x = 0; x < width; x += step) {
            const i = (y * width + x) * 4;
            if (data[i + 3] < 128) continue;
            pixels.push({ c: [data[i], data[i + 1], data[i + 2]], x, y });
        }
    }

    if (pixels.length === 0) {
        return [];
    }

    const dist = (a, b) => (a[0] - b[0]) ** 2 + (a[1] - b[1]) ** 2 + (a[2] - b[2]) ** 2;
    const mean = pixels.reduce((m, p) => [m[0] + p.c[0], m[1] + p.c[1], m[2] + p.c[2]], [0, 0, 0])
        .map(v => v / pixels.length);
    const centers = [];

    // Premier centre : le pixel le plus proche de la moyenne ; les suivants,
    // le plus éloigné de ceux déjà retenus.
    centers.push(pixels.reduce((best, p) => (dist(p.c, mean) < dist(best.c, mean) ? p : best)).c.slice());
    while (centers.length < Math.min(k, pixels.length)) {
        let far = pixels[0], farD = -1;
        for (const p of pixels) {
            const d = Math.min(...centers.map(c => dist(p.c, c)));
            if (d > farD) { far = p; farD = d; }
        }
        if (farD === 0) break;
        centers.push(far.c.slice());
    }

    const owner = new Array(pixels.length).fill(0);
    for (let round = 0; round < 12; round++) {
        const sums = centers.map(() => [0, 0, 0, 0]);
        pixels.forEach((p, i) => {
            let best = 0;
            for (let j = 1; j < centers.length; j++) {
                if (dist(p.c, centers[j]) < dist(p.c, centers[best])) best = j;
            }
            owner[i] = best;
            sums[best][0] += p.c[0]; sums[best][1] += p.c[1]; sums[best][2] += p.c[2]; sums[best][3]++;
        });
        sums.forEach((sum, j) => {
            if (sum[3]) centers[j] = [sum[0] / sum[3], sum[1] / sum[3], sum[2] / sum[3]];
        });
    }

    return centers
        .map((center, j) => {
            const members = pixels.filter((_, i) => owner[i] === j);
            const pool = members.length ? members : pixels;
            // La pipette va au cœur de la zone, pas sur sa frontière : à
            // couleur égale, le pixel le plus proche du centre de la zone.
            const mx = pool.reduce((sum, p) => sum + p.x, 0) / pool.length;
            const my = pool.reduce((sum, p) => sum + p.y, 0) / pool.length;
            const score = p => dist(p.c, center) * 1000 + (p.x - mx) ** 2 + (p.y - my) ** 2;
            const spot = pool.reduce((best, p) => (score(p) < score(best) ? p : best));

            return {
                hex: rgbToHex(...center),
                x: width > 1 ? spot.x / (width - 1) : 0.5,
                y: height > 1 ? spot.y / (height - 1) : 0.5,
                v: rgbToHsv(...center).v,
            };
        })
        .sort((a, b) => b.v - a.v)
        .map(({ hex, x, y }) => ({ hex, x, y }));
}

/** La phrase ajoutée à l'invite pour une palette de l'utilisateur. */
export function palettePrompt(colors = []) {
    return colors.length ? `colour palette limited to ${colors.join(', ')}` : '';
}

export function paletteId() {
    return 'p-' + Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 6);
}
