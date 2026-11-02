'use strict';

/**
 * Zoom and pan for the viewer's picture (28/10): as far as one wants, with
 * the wheel or a pinch towards the pointer, a double click (in, then back),
 * a drag once zoomed, and the − % + bar. 100 % is the picture fitted to the
 * screen.
 */
const MIN = 1;
const MAX = 40;

export function attachZoom(img, bar) {
    const level = bar.querySelector('[data-zoom="reset"]');
    const pointers = new Map();
    let scale = 1;
    let x = 0;
    let y = 0;
    let pinch = null;
    let drag = null;

    const apply = () => {
        img.style.transform = `translate(${x}px, ${y}px) scale(${scale})`;
        img.style.cursor = scale > 1 ? (drag ? 'grabbing' : 'grab') : 'zoom-in';
        level.textContent = `${Math.round(scale * 100)} %`;
    };

    // The picture's own centre, untransformed, is the origin of every zoom.
    const fromCentre = (clientX, clientY) => {
        const rect = img.getBoundingClientRect();
        return [
            clientX - (rect.left + rect.width / 2) + x,
            clientY - (rect.top + rect.height / 2) + y,
        ];
    };

    const zoomAt = (clientX, clientY, next) => {
        next = Math.min(MAX, Math.max(MIN, next));
        const [px, py] = fromCentre(clientX, clientY);
        const ratio = next / scale;
        x = px - (px - x) * ratio;
        y = py - (py - y) * ratio;
        scale = next;
        if (scale === 1) {
            x = 0;
            y = 0;
        }
        apply();
    };

    const centre = () => {
        const rect = img.getBoundingClientRect();
        return [rect.left + rect.width / 2, rect.top + rect.height / 2];
    };

    const onWheel = (e) => {
        e.preventDefault();
        zoomAt(e.clientX, e.clientY, scale * Math.exp(-e.deltaY * 0.0015));
    };

    const onDoubleClick = (e) => {
        zoomAt(e.clientX, e.clientY, scale > 1 ? 1 : 2.5);
    };

    const onDown = (e) => {
        img.setPointerCapture?.(e.pointerId);
        pointers.set(e.pointerId, [e.clientX, e.clientY]);
        if (pointers.size === 2) {
            const [a, b] = [...pointers.values()];
            pinch = { distance: Math.hypot(a[0] - b[0], a[1] - b[1]), scale };
            drag = null;
        } else if (scale > 1) {
            drag = { from: [e.clientX, e.clientY], at: [x, y] };
            apply();
        }
    };

    const onMove = (e) => {
        if (!pointers.has(e.pointerId)) return;
        pointers.set(e.pointerId, [e.clientX, e.clientY]);

        if (pinch && pointers.size === 2) {
            const [a, b] = [...pointers.values()];
            const distance = Math.hypot(a[0] - b[0], a[1] - b[1]);
            zoomAt((a[0] + b[0]) / 2, (a[1] + b[1]) / 2, pinch.scale * distance / pinch.distance);
        } else if (drag) {
            x = drag.at[0] + e.clientX - drag.from[0];
            y = drag.at[1] + e.clientY - drag.from[1];
            apply();
        }
    };

    const onUp = (e) => {
        pointers.delete(e.pointerId);
        if (pointers.size < 2) pinch = null;
        if (pointers.size === 0) drag = null;
        apply();
    };

    const onBar = (e) => {
        const button = e.target.closest('[data-zoom]');
        if (!button) return;
        e.stopPropagation();
        const [cx, cy] = centre();
        const step = { in: scale * 1.5, out: scale / 1.5, reset: 1 }[button.dataset.zoom];
        zoomAt(cx, cy, step);
    };

    img.style.touchAction = 'none';
    img.style.transition = 'none';
    img.draggable = false;
    img.addEventListener('wheel', onWheel, { passive: false });
    img.addEventListener('dblclick', onDoubleClick);
    img.addEventListener('pointerdown', onDown);
    img.addEventListener('pointermove', onMove);
    img.addEventListener('pointerup', onUp);
    img.addEventListener('pointercancel', onUp);
    bar.addEventListener('click', onBar);
    bar.hidden = false;
    apply();

    return () => {
        bar.removeEventListener('click', onBar);
        bar.hidden = true;
    };
}
