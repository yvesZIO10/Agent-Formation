import { describe, expect, it } from 'vitest';
import {
    extractPalette,
    harmonyColors,
    hexToHsv,
    hsvToHex,
    hsvToWheel,
    isHex,
    palettePrompt,
    randomPalette,
    readableOn,
    sampleColor,
    wheelToHs,
} from '../../resources/assets/js/app/studio-palette.js';

/** Une image RGBA de w×h dont chaque bande verticale a sa couleur. */
function stripes(colors, w = 40, h = 10) {
    const data = new Uint8ClampedArray(w * h * 4);
    for (let y = 0; y < h; y++) {
        for (let x = 0; x < w; x++) {
            const [r, g, b] = colors[Math.floor((x / w) * colors.length)];
            data.set([r, g, b, 255], (y * w + x) * 4);
        }
    }
    return data;
}

describe('palette de couleurs', () => {
    it('convertit hex ↔ HSV sans dérive', () => {
        for (const hex of ['#F4F2F0', '#776C50', '#1B1464', '#E63946', '#000000', '#FFFFFF']) {
            expect(hsvToHex(hexToHsv(hex))).toBe(hex);
        }
        expect(isHex('#a1b2c3')).toBe(true);
        expect(isHex('a1b2c3')).toBe(false);
    });

    it('place la teinte sur la roue : rouge en haut, sens horaire, blanc au centre', () => {
        expect(hsvToWheel({ h: 0, s: 1 })).toEqual({ x: 0.5, y: 0 });
        const cyan = hsvToWheel({ h: 180, s: 1 });
        expect(cyan.x).toBeCloseTo(0.5);
        expect(cyan.y).toBeCloseTo(1);
        const back = wheelToHs(...Object.values(hsvToWheel({ h: 75, s: 0.6 })));
        expect(back.h).toBeCloseTo(75);
        expect(back.s).toBeCloseTo(0.6);
        expect(wheelToHs(0.5, 0.5).s).toBe(0);
        expect(wheelToHs(2, 0.5).s).toBe(1);
    });

    it('décline une harmonie autour de la couleur principale', () => {
        const [main, complement] = harmonyColors({ h: 0, s: 1, v: 1 }, [0, 180]);
        expect(main).toBe('#FF0000');
        expect(complement).toBe('#00FFFF');
        expect(harmonyColors({ h: 0, s: 1, v: 1 }, [0, 120, 240])).toEqual(['#FF0000', '#00FF00', '#0000FF']);
    });

    it('tire une palette au hasard de la taille de l’harmonie', () => {
        let seed = 1;
        const rand = () => ((seed = (seed * 16807) % 2147483647) / 2147483647);
        expect(randomPalette('custom', rand)).toHaveLength(5);
        expect(randomPalette('square', rand)).toHaveLength(4);
        expect(randomPalette('triad', rand).every(isHex)).toBe(true);
    });

    it('retrouve les couleurs dominantes d’une image et où les piocher', () => {
        const colors = [[240, 240, 235], [200, 40, 50], [30, 60, 120]];
        const found = extractPalette(stripes(colors), 40, 10, 3);

        expect(found.map(c => c.hex)).toEqual(['#F0F0EB', '#C82832', '#1E3C78']);
        // La pipette du rouge tombe dans la bande du milieu.
        expect(found[1].x).toBeGreaterThan(0.33);
        expect(found[1].x).toBeLessThan(0.67);
        expect(sampleColor(stripes(colors), 40, 10, found[1].x, found[1].y)).toBe('#C82832');
    });

    it('ne demande pas plus de couleurs que l’image n’en a', () => {
        expect(extractPalette(stripes([[10, 20, 30]]), 40, 10, 5).map(c => c.hex)).toEqual(['#0A141E']);
    });

    it('écrit la palette de l’utilisateur dans l’invite', () => {
        expect(palettePrompt(['#F4F2F0', '#776C50'])).toBe('colour palette limited to #F4F2F0, #776C50');
        expect(palettePrompt([])).toBe('');
        expect(readableOn('#F4F2F0')).toBe('#000000');
        expect(readableOn('#1B1464')).toBe('#FFFFFF');
    });
});
