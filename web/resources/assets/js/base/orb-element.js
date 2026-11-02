`use strict`;

import { resolvePreset, MODE_DRAWS } from 'thinking-orbs/engine';

// The only two tuned presets that ship. resolvePreset() indexes its table
// by these directly and throws on anything else.
const PRESETS = [20, 64];

// Which preset an arbitrary size belongs to. The geometric mean rather than
// the midpoint, because these are ratios: 40 is better served by shrinking
// the 64 design to 0.63x than by stretching the 20 one to 2x.
const CROSSOVER = Math.sqrt(PRESETS[0] * PRESETS[1]);

// Canvas pixels to draw per device pixel.
//
// The design packs a few hundred small dots into a 64-unit box, so at one
// canvas pixel per device pixel adjacent dots land on the same pixel and
// smear into streaks -- which is what reads as "not sharp" at 64. Drawing
// into a larger buffer and letting the browser box-filter it down to the
// element's real size separates them again.
//
// The library's own component samples at the device ratio and stops there.
// It is the right default for a component that might be rendered large; for
// an orb this size the extra pixels are nothing -- a 64px orb on a 2x screen
// goes from 128x128 to 256x256, still only 65k pixels a frame.
const SUPERSAMPLE = 2;

// Ceiling on the combined ratio, so a 3x phone screen does not quadruple the
// work for a difference nobody can see.
const MAX_PIXEL_SCALE = 4;

// Dotted "thinking orb" loading indicator, drawn onto a canvas.
//
// Only the engine subpath of `thinking-orbs` is imported: the package root
// ships a React component and declares react as a peer dependency, which
// this project has no use for. The engine is pure geometry plus a 2D-canvas
// painter, so driving it by hand is a rAF loop and nothing more.
export class OrbElement extends HTMLCanvasElement {
    connectedCallback() {
        // Any size renders: the nearer preset supplies the tuning and the
        // transform scales its design into the requested box. Dots are
        // rasterised after that scale, so this stays crisp -- it is the same
        // mechanism the pixel-scale handling already relies on. What
        // it cannot do is add dots, so far from a preset the orb reads as
        // zoomed rather than redesigned; keep within ~0.75x-1.5x.
        const requested = Number(this.dataset.size);

        this.size = Number.isFinite(requested) && requested > 0 ? requested : 64;
        this.preset = this.size < CROSSOVER ? PRESETS[0] : PRESETS[1];
        this.scale = this.size / this.preset;

        this.state = this.dataset.state || 'working';
        this.speed = Number(this.dataset.speed) || 1;

        // Canvas pixels per CSS pixel. Named for what it is rather than for
        // the device ratio it is built from -- it is deliberately larger.
        this.pixelScale = Math.min(
            MAX_PIXEL_SCALE,
            (window.devicePixelRatio || 1) * SUPERSAMPLE
        );

        this.width = Math.round(this.size * this.pixelScale);
        this.height = Math.round(this.size * this.pixelScale);
        this.style.width = this.style.height = `${this.size}px`;

        this.ctx = this.getContext('2d');
        if (!this.ctx) {
            return;
        }

        const { mode, speed, opts } = resolvePreset(this.state, this.preset);
        this.draw = MODE_DRAWS[mode];
        this.opts = opts;
        this.rate = speed * this.speed;

        this.dark = this.resolveDark();

        // The library resolves dark mode from a `data-theme` attribute or a
        // `dark` class. This app uses neither -- it flips `data-mode` on the
        // html element -- so the substrate is resolved here instead.
        this.themeObserver = new MutationObserver(() => {
            this.dark = this.resolveDark();

            if (this.frameId === null) {
                this.render(this.staticFrame);
            }
        });

        this.themeObserver.observe(document.documentElement, {
            attributes: true,
            attributeFilter: ['data-mode'],
        });

        this.frameId = null;
        this.running = false;
        this.visible = true;
        this.staticFrame = 0.6;

        this.render(this.staticFrame);

        // Reduced-motion users get one frozen frame and no loop at all.
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return;
        }

        this.onVisibilityChange = () => {
            if (document.visibilityState === 'hidden') {
                this.stop();
            } else if (this.visible) {
                this.start();
            }
        };

        document.addEventListener('visibilitychange', this.onVisibilityChange);

        this.intersectionObserver = new IntersectionObserver(([entry]) => {
            this.visible = entry.isIntersecting;

            if (this.visible && document.visibilityState !== 'hidden') {
                this.start();
            } else {
                this.stop();
            }
        });

        this.intersectionObserver.observe(this);
    }

    disconnectedCallback() {
        this.stop();

        this.themeObserver?.disconnect();
        this.intersectionObserver?.disconnect();

        if (this.onVisibilityChange) {
            document.removeEventListener('visibilitychange', this.onVisibilityChange);
        }
    }

    resolveDark() {
        return document.documentElement.dataset.mode === 'dark';
    }

    render(t) {
        // Draw in preset units; the transform maps them onto the real box.
        // clearRect uses the same units, where the canvas is exactly `preset`
        // wide: (size * pixelScale) / (pixelScale * scale) === preset.
        const k = this.pixelScale * this.scale;

        this.ctx.setTransform(k, 0, 0, k, 0, 0);
        this.ctx.clearRect(0, 0, this.preset, this.preset);
        this.draw(this.ctx, this.preset, t, this.dark, this.opts);
    }

    start() {
        if (this.running) {
            return;
        }

        this.running = true;

        const loop = () => {
            this.render(performance.now() / 1000 * this.rate);

            if (this.running) {
                this.frameId = requestAnimationFrame(loop);
            }
        };

        this.frameId = requestAnimationFrame(loop);
    }

    stop() {
        this.running = false;

        if (this.frameId !== null) {
            cancelAnimationFrame(this.frameId);
            this.frameId = null;
        }
    }
}
