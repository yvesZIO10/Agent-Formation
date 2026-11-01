'use strict';

import Alpine from 'alpinejs';
import '../../css/studio-cinema.css';

let registered = false;

/**
 * The notch wheel of the Studios' Cinéma (studio-cinema.css), shared (01/10): the edit editor's settings and
 * the chat's agent modes turn the same component. `options` [{value, label, big?, icon?}], `read()` the value
 * shown, `write(value)` a new one. Wheel, drag, its steps or the arrow keys turn it one notch.
 */
export function cinemaWheelView() {
    if (registered) return;
    registered = true;
    Alpine.data('cinemaWheel', (options, read, write) => ({
        options,
        drag: null,
        dragged: false,
        index() {
            const value = read();
            let best = 0;
            this.options.forEach((o, i) => { if (Math.abs(Number(o.value) - Number(value)) < Math.abs(Number(this.options[best].value) - Number(value))) best = i; });
            return this.options.findIndex((o) => o.value === value) >= 0 ? this.options.findIndex((o) => o.value === value) : best;
        },
        step(delta) {
            const next = this.options[this.index() + delta];
            if (next) write(next.value);
        },
        pick(value) { write(value); },
        start(event) { this.drag = { y: event.clientY, dy: 0, id: event.pointerId }; this.dragged = false; },
        move(event) {
            if (!this.drag) return;
            this.drag.dy = event.clientY - this.drag.y;
            if (Math.abs(this.drag.dy) > 4 && !this.dragged) { this.dragged = true; event.currentTarget?.setPointerCapture?.(this.drag.id); }
        },
        offset() { return this.drag && this.dragged ? this.drag.dy : null; },
        end(slot) {
            const drag = this.drag;
            this.drag = null;
            if (!drag || !slot || !this.dragged) return;
            const target = Math.min(this.options.length - 1, Math.max(0, this.index() - Math.round(drag.dy / slot)));
            write(this.options[target].value);
        },
    }));

}
