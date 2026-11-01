// @vitest-environment jsdom

import { describe, expect, it } from 'vitest';

import { attachZoom } from '../../resources/assets/js/base/preview-zoom.js';

// 28/10: the viewer's picture zooms as far as one wants, towards the pointer.
function viewer() {
    document.body.innerHTML = `
        <div class="zoom" hidden>
            <button data-zoom="out"></button><button data-zoom="reset">100 %</button><button data-zoom="in"></button>
        </div>
        <img>`;
    const img = document.querySelector('img');
    img.getBoundingClientRect = () => ({ left: 0, top: 0, width: 200, height: 200 });
    const bar = document.querySelector('.zoom');
    const detach = attachZoom(img, bar);
    return { img, bar, detach, level: () => bar.querySelector('[data-zoom="reset"]').textContent };
}

describe('zoom in the viewer', () => {
    it('zooms with the wheel towards the pointer, far beyond the screen', () => {
        const { img, bar, level } = viewer();
        expect(bar.hidden).toBe(false);

        for (let i = 0; i < 20; i++) {
            img.dispatchEvent(new WheelEvent('wheel', { deltaY: -300, clientX: 150, clientY: 100, cancelable: true }));
        }

        expect(parseInt(level(), 10)).toBeGreaterThan(1000);
        expect(img.style.transform).toMatch(/scale\((\d+\.?\d*)\)/);
    });

    it('goes in on a double click, back to fitted on the next, and the bar steps', () => {
        const { img, bar, level } = viewer();

        img.dispatchEvent(new MouseEvent('dblclick', { clientX: 100, clientY: 100 }));
        expect(level()).toBe('250 %');
        img.dispatchEvent(new MouseEvent('dblclick', { clientX: 100, clientY: 100 }));
        expect(level()).toBe('100 %');
        expect(img.style.transform).toBe('translate(0px, 0px) scale(1)');

        bar.querySelector('[data-zoom="in"]').click();
        expect(level()).toBe('150 %');
        bar.querySelector('[data-zoom="out"]').click();
        bar.querySelector('[data-zoom="out"]').click();
        expect(level()).toBe('100 %');
    });

    it('puts the bar away when the picture goes', () => {
        const { bar, detach } = viewer();
        detach();
        expect(bar.hidden).toBe(true);
    });
});
