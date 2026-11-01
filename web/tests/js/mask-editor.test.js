import { describe, expect, it, vi } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';

vi.mock('alpinejs', () => ({ default: { data: vi.fn() } }));
vi.mock('../../resources/assets/js/app/api.js', () => ({
    default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
}));
vi.mock('../../resources/assets/js/base/toast.js', () => ({
    toast: { show: vi.fn(), success: vi.fn(), error: vi.fn() },
}));

import {
    ERASER_OVERSHOOT,
    MASK_ALPHA_THRESHOLD,
    maskHasPaintedArea,
    writeBinaryMask,
} from '../../resources/assets/js/app/imagine.js';

const root = path.resolve(__dirname, '../..');
const read = relative => fs.readFileSync(path.join(root, relative), 'utf8');

/** One pixel per alpha value, as a canvas hands them over. */
function pixels(...alphas) {
    const data = new Uint8ClampedArray(alphas.length * 4);
    alphas.forEach((alpha, index) => {
        data[index * 4 + 3] = alpha;
    });

    return data;
}

/**
 * The eraser paints in `destination-out`, and its edges leave an anti-aliasing
 * residue of one or two out of 255. Counted as painted, that residue kept the
 * selection alive after a full erase and went back out pure white in the mask:
 * erasing changed nothing to the generation.
 */
describe('erasing really empties the selection', () => {
    it('does not take an anti-aliasing residue for a painted area', () => {
        // Measured on the preview after a full erase: 171 pixels left along
        // the stroke edge, at 49 out of 255 at most.
        expect(maskHasPaintedArea(pixels(0, 1, 2, 49))).toBe(false);
        expect(maskHasPaintedArea(pixels(0, 0, MASK_ALPHA_THRESHOLD))).toBe(false);
    });

    it('erases a little wider than it paints', () => {
        // At equal geometry, erasing always leaves the stroke's fringe behind.
        const source = read('resources/assets/js/app/imagine.js');

        expect(ERASER_OVERSHOOT).toBeGreaterThan(0);
        expect(source).toContain('(erasing ? ERASER_OVERSHOOT : 0)');
    });

    it('still sees a real stroke, however faint the model made it', () => {
        expect(maskHasPaintedArea(pixels(0, MASK_ALPHA_THRESHOLD + 1))).toBe(true);
        expect(maskHasPaintedArea(pixels(184))).toBe(true);
    });

    it('sends black where the residue lies, white where the stroke is', () => {
        const source = pixels(0, 2, 180, 255);
        const target = writeBinaryMask(source, new Uint8ClampedArray(source.length));
        const channel = index => target[index * 4];

        expect([channel(0), channel(1), channel(2), channel(3)]).toEqual([0, 0, 255, 255]);
        // The mask is opaque everywhere: it is read as black and white, not as
        // a transparency.
        expect([target[3], target[7], target[11], target[15]]).toEqual([255, 255, 255, 255]);
    });

    it('reads the screen and the sent mask through the same threshold', () => {
        const source = read('resources/assets/js/app/imagine.js');

        expect(source).toContain('this.targetEditHasSelection = maskHasPaintedArea(data);');
        expect(source).toContain('writeBinaryMask(source.data, target.data);');
        // The two old readings counted any non-zero alpha.
        expect(source).not.toContain('source.data[i + 3] > 0');
    });
});

describe('the editor fits above the composer', () => {
    it('sizes the image to leave the composer its room', () => {
        // The editor is a view of the content column (V5), with the shared
        // composer below it: the image is capped in height, not the page.
        expect(read('resources/views/templates/app/imagine.twig')).toContain('image-mask-editor.twig');
        expect(read('resources/views/snippets/image-mask-editor.twig')).toContain('data-mask-editor');
        expect(read('resources/assets/js/app/imagine.js')).toContain('calc(55vh * ${ratio})');
    });
});
