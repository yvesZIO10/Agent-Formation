import { describe, expect, it } from 'vitest';
import fs from 'node:fs';
import path from 'node:path';
import { positionAtRect } from '../../resources/assets/js/base/anchored.js';

const root = path.resolve(__dirname, '../..');

function read(relative) {
    return fs.readFileSync(path.join(root, relative), 'utf8');
}

/**
 * anchored.js still places the citation cards; the chat's own popovers are
 * gone (V5 `models` modal, V5 `.menu`).
 *
 * Popovers leave the panel rather than being squeezed into it.
 *
 * The floating panel and the editor sidebar both carry `overflow: hidden`, so
 * anything anchored inside them is cut at their edge — the model picker lost
 * half its list, the thread history lost its right side.
 *
 * Shrinking the popover was the first attempt and it was wrong twice over: a
 * 26rem picker does not belong in a 30rem panel, and the override sat in
 * `@layer components` where Tailwind's utilities layer beat it, so it changed
 * nothing at all. `position: fixed` escapes every clipping ancestor instead.
 */
describe('a popover in a clipping panel', () => {
    const anchored = read('resources/assets/js/base/anchored.js');
    const widget = read('resources/views/snippets/chat/floating-widget.twig');

    it('is positioned against the viewport', () => {
        expect(anchored).toContain("element.style.position = 'fixed'");
    });

    it('keeps the panel history menu inside the panel', () => {
        // The chat now uses V5's model modal and a V5 `.menu` for the thread
        // history: the menu drops from the header and is capped below the
        // panel's 320px minimum height, so the panel never clips it.
        expect(widget).toContain('class="menu w-64 max-h-64"');
        expect(widget).not.toContain('x-anchored');
        expect(read('resources/assets/js/app/brainstorm.js')).toContain('const MIN_HEIGHT = 320;');
    });

    it('stays on screen when the side it prefers has no room', () => {
        expect(anchored).toContain('Flip only when the preferred side genuinely has no room');
        expect(anchored).toMatch(/Math\.min\(\s*Math\.max\(top/);
        expect(anchored).toMatch(/Math\.min\(\s*Math\.max\(left/);
    });

    it('also centers and clamps toolbars anchored to a text selection', () => {
        expect(anchored).toContain('export function positionAtRect');
        expect(anchored).toContain("align === 'center'");
        expect(anchored).toContain('anchor.left + (anchor.width - box.width) / 2');
    });

    it('keeps a wide selection toolbar clear of the left viewport edge', () => {
        const previousDocument = globalThis.document;
        const element = {
            style: {},
            getBoundingClientRect: () => ({ width: 420, height: 24 }),
        };

        globalThis.document = {
            documentElement: { clientWidth: 650, clientHeight: 400 },
        };

        try {
            positionAtRect(element, {
                left: 20,
                right: 170,
                top: 70,
                bottom: 90,
                width: 150,
                height: 20,
            }, {
                placement: 'top',
                align: 'center',
                gap: 8,
            });

            expect(element.style.left).toBe('8px');
            expect(element.style.top).toBe('38px');
            expect(element.style.position).toBe('fixed');
        } finally {
            if (previousDocument === undefined) {
                delete globalThis.document;
            } else {
                globalThis.document = previousDocument;
            }
        }
    });

    it('follows its trigger when the panel is dragged or the page scrolls', () => {
        expect(anchored).toContain("window.addEventListener('scroll', onScroll, true)");
        expect(anchored).toContain("window.addEventListener('resize', onResize)");
    });

    it('waits until it has a box before deciding where to put it', () => {
        // The history menu is toggled by CSS, not mounted: measured closed it
        // would be pinned to the corner and open there.
        expect(anchored).toContain('el.offsetWidth === 0 && el.offsetHeight === 0');
        expect(anchored).toContain('new ResizeObserver');
    });

    it('unbinds everything it bound', () => {
        const teardown = anchored.slice(anchored.indexOf('cleanup(() => {'));

        expect(teardown).toContain('observer.disconnect()');
        expect(teardown).toContain("removeEventListener('scroll'");
        expect(teardown).toContain("removeEventListener('resize'");
    });

    it('says so when an ancestor would trap it anyway', () => {
        // A transformed ancestor makes `fixed` behave like `absolute`; silence
        // would make that very hard to track down.
        expect(anchored).toContain('trapped(el)');
        expect(anchored).toContain('console.warn');
    });

    it('is registered before Alpine starts', () => {
        const index = read('resources/assets/js/app/index.js');
        const registration = index.indexOf('registerAnchored(Alpine)');

        expect(registration).toBeGreaterThan(-1);
        expect(registration).toBeLessThan(index.indexOf('Alpine.start()'));
    });
});
