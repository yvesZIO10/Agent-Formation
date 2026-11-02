import { sleep } from "../helpers";
import { width } from './scrollbar.js';

`use strict`;

// Bottom-sheet drag gesture is mobile-only; desktop modals are centered cards.
const isMobile = () => window.matchMedia('(max-width: 767px)').matches;

// How far down the sheet's top edge counts as the drag handle (matches the
// pt-11 area where the pill sits).
const HANDLE_ZONE = 56;

export class Modal extends HTMLElement {
    constructor() {
        super();

        let timer = 0;

        this.addEventListener('click', (e) => {
            if (e.target === this) {
                clearTimeout(timer);

                this.setAttribute('clicked', '');
                timer = setTimeout(() => {
                    this.removeAttribute('clicked')
                }, 100);
            }
        });

        this.#initDragHandle();
    }

    // Avatawork: a custom element must not gain attributes in its constructor
    // (document.createElement('modal-element') throws otherwise).
    connectedCallback() {
        this.classList.add('group/modal');
    }

    // Drag-to-dismiss / drag-to-expand on the mobile bottom sheet's top handle.
    // Uses a transform while dragging so nothing reflows and no ancestor ever
    // gains a scrollbar (the scrim is overflow-hidden and clips the sheet).
    #initDragHandle() {
        let drag = null;

        this.addEventListener('touchstart', (e) => {
            if (!isMobile()) return;
            if (this.hasAttribute('data-configuration-panel')) return;

            const sheet = e.target.closest('.modal');

            // Only grab from the top handle zone, and only when the sheet is
            // scrolled to the top — otherwise this is a content scroll.
            if (!sheet || !this.contains(sheet)) return;
            const rect = sheet.getBoundingClientRect();
            if (e.touches[0].clientY - rect.top > HANDLE_ZONE) return;
            if (sheet.scrollTop > 0) return;

            drag = {
                sheet,
                startY: e.touches[0].clientY,
                dy: 0,
                height: rect.height,
                fullscreen: sheet.hasAttribute('data-fullscreen'),
            };

            sheet.style.transition = 'none';
            this.setAttribute('data-dragging', '');
        }, { passive: true });

        this.addEventListener('touchmove', (e) => {
            if (!drag) return;

            // We own this gesture now — stop native scroll / pull-to-refresh.
            e.preventDefault();

            const dy = e.touches[0].clientY - drag.startY;
            drag.dy = dy;

            if (dy > 0) {
                // Follow the finger downward 1:1.
                drag.sheet.style.transform = `translateY(${dy}px)`;

                // Lighten the dark/blur scrim in step with the drag (only when a
                // down-drag would close — not when it collapses full screen).
                // Keep at least 25% so the page never fully shows through.
                if (!drag.fullscreen) {
                    const p = Math.min(dy / (window.innerHeight * 0.45), 1);
                    this.style.setProperty('--scrim-fade', String(1 - p * 0.75));
                }
            } else if (!drag.fullscreen) {
                // Small resisted lift as a hint that up-drag expands.
                drag.sheet.style.transform = `translateY(${Math.max(dy, -40) * 0.3}px)`;
            }
        }, { passive: false });

        const end = () => {
            if (!drag) return;

            const { sheet, dy, height, fullscreen } = drag;
            drag = null;

            sheet.style.transition = '';
            // Re-enable the scrim's opacity transition for the snap/close.
            this.removeAttribute('data-dragging');

            const downThreshold = Math.min(height * 0.25, 140);

            if (dy > downThreshold) {
                if (fullscreen) {
                    // Collapse full screen back to the default sheet height.
                    sheet.removeAttribute('data-fullscreen');
                    sheet.style.transform = '';
                } else {
                    // Slide the sheet down while the scrim fades out with it,
                    // then clear the inline styles once it's hidden (so it never
                    // animates back up). close() intentionally leaves the
                    // transform / --scrim-fade alone; open() resets them.
                    sheet.style.transform = 'translateY(100%)';
                    window.modal.close();
                    setTimeout(() => {
                        sheet.style.transform = '';
                        sheet.style.transition = '';
                        this.style.removeProperty('--scrim-fade');
                    }, 300);
                }
            } else if (dy < -60 && !fullscreen) {
                // Drag up → expand to full screen.
                sheet.setAttribute('data-fullscreen', '');
                sheet.style.transform = '';
                this.style.removeProperty('--scrim-fade');
            } else {
                // Snap back — sheet and scrim both animate to their resting state.
                sheet.style.transform = '';
                this.style.removeProperty('--scrim-fade');
            }
        };

        this.addEventListener('touchend', end, { passive: true });
        this.addEventListener('touchcancel', end, { passive: true });
    }
}

export class ModalController {
    constructor() {
        this.configurationPanel = null;
        this.returnFocus = null;
        document.body.addEventListener('keydown', (e) => {
            if (e.key === "Escape") {
                // The V5 select owns Escape while its portal menu is open.
                if ([...document.querySelectorAll('.select-enhanced-menu:not([hidden])')]
                    .some(menu => menu.dataset.configurationPanel === this.configurationPanel?.getAttribute('name'))) return;
                this.close();
            } else if (e.key === 'Tab' && this.configurationPanel?.classList.contains('open')) {
                const items = this.focusable(this.configurationPanel);
                const first = items[0], last = items.at(-1);
                if (!first) { e.preventDefault(); return; }
                if (!this.configurationPanel.contains(document.activeElement) || (e.shiftKey && document.activeElement === first) || (!e.shiftKey && document.activeElement === last)) {
                    e.preventDefault(); (e.shiftKey ? last : first).focus();
                }
            }
        });
    }

    focusable(el) {
        return [...el.querySelectorAll('button, a[href], input, select, textarea, summary, [tabindex]')]
            .filter(item => !item.disabled && item.tabIndex >= 0 && item.getClientRects().length
                && getComputedStyle(item).visibility !== 'hidden'
                && (!item.checkVisibility || item.checkVisibility({ visibilityProperty: true }))
                && !item.closest('[inert]'));
    }

    focusPanel(el) {
        // A responsive or enhanced control can still have a layout box while it
        // cannot receive focus. Continue to a real target instead of leaving
        // keyboard navigation behind the dialog.
        for (const item of this.focusable(el)) {
            item.focus({ preventScroll: true });
            if (document.activeElement === item) return;
        }
        const heading = el.querySelector('h2');
        if (heading) {
            heading.setAttribute('tabindex', '-1');
            heading.focus({ preventScroll: true });
        }
    }

    async open(name) {
        const trigger = document.activeElement;
        this.close();
        let el = document.querySelector(`modal-element[name="${name}"]`);

        if (!el) {
            return;
        }

        window.getSelection?.()?.removeAllRanges?.();

        // Clear any leftover drag styles so the sheet always opens clean, even
        // if a previous drag-close cleanup hasn't run yet.
        el.removeAttribute('data-dragging');
        el.style.removeProperty('--scrim-fade');
        el.querySelectorAll('.modal').forEach((sheet) => {
            sheet.style.transform = '';
            sheet.style.transition = '';
            sheet.removeAttribute('data-fullscreen');
            if (el.hasAttribute('data-configuration-panel')) sheet.setAttribute('data-fullscreen', '');
        });

        if (document.body.scrollHeight > document.body.clientHeight) {
            document.body.style.setProperty(`--scrollbar-width`, `${width}px`);
        }

        document.body.setAttribute('data-modal', name);
        el.classList.add('open');
        if (el.hasAttribute('data-configuration-panel')) {
            this.configurationPanel = el; this.returnFocus = trigger;
            el.setAttribute('role', 'dialog'); el.setAttribute('aria-modal', 'true');
            const heading = el.querySelector('h2');
            if (heading) { heading.id ||= name + '-heading'; el.setAttribute('aria-labelledby', heading.id); }
        }
        await sleep(100);
        if (!el.classList.contains('open')) return;
        if (this.configurationPanel === el) {
            const enterPanel = () => {
                if (this.configurationPanel === el && el.classList.contains('open') && !el.contains(document.activeElement)) {
                    this.focusPanel(el);
                }
            };
            enterPanel();
            // Wait for an actual paint: a timer can fire while Alpine's new
            // content is still hidden, especially in a background Chrome tab.
            requestAnimationFrame(() => requestAnimationFrame(enterPanel));
            el.addEventListener('transitionend', enterPanel, { once: true });
            return;
        }

        // Find first focusable input or submit button
        let focusable = el.querySelector('input:not([type="hidden"]):not([type="checkbox"]):not([type="radio"])');

        if (!focusable) {
            focusable = el.querySelector('button[type="submit"]');
        }

        if (focusable) {
            // Without preventScroll a long sheet jumps to wherever the focus
            // target sits -- and when there is no input the target is the
            // submit button at the very bottom, so the modal opens scrolled
            // past its own content.
            focusable.focus({ preventScroll: true });
        }
    }

    close() {
        const restore = this.configurationPanel?.classList.contains('open') ? this.returnFocus : null;
        this.configurationPanel = null; this.returnFocus = null;
        document.querySelectorAll(`modal-element`).forEach((modal, index, array) => {
            if (modal.hasAttribute('data-persistent')) {
                return;
            } else {
                modal.classList.remove('open');

                // Drop the full-screen state, but leave any inline transform in
                // place: a drag-close is mid-animation here and must keep sliding
                // down while the scrim fades. open() clears it before showing.
                modal.querySelectorAll('.modal').forEach((sheet) => {
                    sheet.removeAttribute('data-fullscreen');
                });

                if (index === array.length - 1) {
                    document.body.removeAttribute('data-modal');
                }
            }

        });

        if (document.activeElement) {
            document.activeElement.blur();
        }
        if (restore?.isConnected) restore.focus({ preventScroll: true });
    }
}
