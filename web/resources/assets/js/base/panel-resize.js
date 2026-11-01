'use strict';

/**
 * A side panel the person sizes with the handle on its edge (the Canvas's handle): the montage
 * editor's right panel (t24) and the document editor's chat (02/10). The width goes in a CSS
 * variable, is kept per browser, and leaves the rest of the page `free` pixels at least; arrows
 * move it by 32 px. A panel never sized keeps the width its CSS gives it. `active` says whether
 * it is the one on screen, where other panes share the handle and the variable (the Canvas).
 */
export function resizablePanel({ handle, property, key, min = 320, free = 560, initial = null, root = document.documentElement, active = () => true }) {
    const clamp = (w) => Math.round(Math.min(Math.max(w, min), Math.max(min, window.innerWidth - free)));
    const paint = (w) => { root.style.setProperty(property, `${clamp(w)}px`); return clamp(w); };
    let wanted = initial;
    try { wanted = parseInt(localStorage.getItem(key), 10) || initial; } catch { /* no storage */ }
    if (wanted) paint(wanted);
    window.addEventListener('resize', () => { if (wanted && active()) paint(wanted); });
    const keep = () => { try { localStorage.setItem(key, String(wanted)); } catch { /* no storage */ } };
    // Measured from the panel's far edge, so another pane beside it (the Details) changes nothing.
    const panel = () => handle.parentElement.getBoundingClientRect();
    const start = (event) => {
        if (!active()) return;
        event.preventDefault();
        root.dataset.sidebarResizing = 'true';
        const rtl = root.dir === 'rtl';
        const { left, right } = panel();
        const move = (e) => { const x = e.touches ? e.touches[0].clientX : e.clientX; wanted = paint(rtl ? x - left : right - x); };
        const stop = () => {
            delete root.dataset.sidebarResizing;
            keep();
            ['mousemove', 'touchmove'].forEach((n) => window.removeEventListener(n, move));
            ['mouseup', 'touchend'].forEach((n) => window.removeEventListener(n, stop));
        };
        ['mousemove', 'touchmove'].forEach((n) => window.addEventListener(n, move));
        ['mouseup', 'touchend'].forEach((n) => window.addEventListener(n, stop));
    };
    handle?.addEventListener('mousedown', start);
    handle?.addEventListener('touchstart', start, { passive: false });
    handle?.addEventListener('keydown', (e) => {
        if ((e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') || !active()) return;
        e.preventDefault();
        wanted = paint((wanted || panel().width) + (e.key === 'ArrowLeft' ? 32 : -32));
        keep();
    });
}
