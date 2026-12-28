import { useEffect, useState } from 'react';
import { themeElement } from '../../product/ui/layer.js';

/** Whether a visual style is explicitly authored for dark backgrounds (`dark` or `blueprint`). */
export function isDarkVisualStyle(styleId) {
    return styleId === 'dark' || styleId === 'blueprint';
}

/** Parse `#rgb`, `#rrggbb`, or `#rrggbbaa` into `{ r, g, b, a }` (0..255 RGB, 0..1 alpha). */
export function parseHexRgba(color) {
    if (typeof color !== 'string') return null;
    const hex = color.trim().replace(/^#/, '');
    if (/^[0-9a-f]{3}$/i.test(hex)) {
        return {
            r: parseInt(hex[0] + hex[0], 16),
            g: parseInt(hex[1] + hex[1], 16),
            b: parseInt(hex[2] + hex[2], 16),
            a: 1,
        };
    }
    if (/^[0-9a-f]{6}$/i.test(hex)) {
        return {
            r: parseInt(hex.slice(0, 2), 16),
            g: parseInt(hex.slice(2, 4), 16),
            b: parseInt(hex.slice(4, 6), 16),
            a: 1,
        };
    }
    if (/^[0-9a-f]{8}$/i.test(hex)) {
        return {
            r: parseInt(hex.slice(0, 2), 16),
            g: parseInt(hex.slice(2, 4), 16),
            b: parseInt(hex.slice(4, 6), 16),
            a: parseInt(hex.slice(6, 8), 16) / 255,
        };
    }
    return null;
}

function toHexByte(n) {
    return Math.max(0, Math.min(255, Math.round(n))).toString(16).padStart(2, '0');
}

function rgbToHex(r, g, b, a = 1) {
    const base = `#${toHexByte(r)}${toHexByte(g)}${toHexByte(b)}`;
    return a < 0.995 ? `${base}${toHexByte(a * 255)}` : base;
}

/** Perceived brightness in `[0..1]` for fast neutral threshold checks. */
export function rgbLuminance(r, g, b) {
    return (0.2126 * (r / 255)) + (0.7152 * (g / 255)) + (0.0722 * (b / 255));
}

/** True WCAG 2.1 sRGB relative luminance in `[0..1]` (accurately flags low-contrast deep blues/violets). */
export function wcagLuminance(r, g, b) {
    const lin = (v) => {
        const s = v / 255;
        return s <= 0.03928 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4);
    };
    return (0.2126 * lin(r)) + (0.7152 * lin(g)) + (0.0722 * lin(b));
}

function isNeutralRgb(r, g, b) {
    return (Math.max(r, g, b) - Math.min(r, g, b)) <= 28;
}

/** True when a hex surface color is dark (`luminance < 0.35`). */
export function isDarkHexSurface(color) {
    const p = parseHexRgba(color);
    if (!p || p.a < 0.5) return false;
    return rgbLuminance(p.r, p.g, p.b) < 0.35;
}

/** Read current DemoBox app dark mode (`<html data-mode="dark">`). */
export function isAppDarkMode() {
    if (typeof document === 'undefined') return false;
    return themeElement().getAttribute('data-mode') === 'dark';
}

/** React hook that reactively tracks DemoBox's light/dark theme (`data-mode="dark"`). */
export function useAppDarkMode() {
    const [dark, setDark] = useState(() => isAppDarkMode());
    useEffect(() => {
        if (typeof document === 'undefined' || typeof MutationObserver === 'undefined') return undefined;
        const sync = () => setDark(isAppDarkMode());
        sync();
        const mo = new MutationObserver(sync);
        mo.observe(themeElement(), { attributes: true, attributeFilter: ['data-mode'] });
        return () => mo.disconnect();
    }, []);
    return dark;
}

/**
 * Adapt ink / text / icon / stroke colors for dark surfaces (non-destructive, idempotent).
 * - Dark neutral ink -> warm off-white `#f4f4f2`
 * - Mid neutral muted -> calm light gray `#a8a8a3`
 * - Very dark saturated accents (e.g. deep navy) -> lifted slightly for crisp contrast
 * - Vibrant brand/accent colors & already-light colors -> preserved untouched
 */
export function adaptInkForDarkUi(color) {
    if (!color || color === 'none' || color === 'transparent') return color;
    const p = parseHexRgba(color);
    if (!p) return color;
    const lum = rgbLuminance(p.r, p.g, p.b);
    if (isNeutralRgb(p.r, p.g, p.b)) {
        if (lum < 0.16) return rgbToHex(244, 244, 242, p.a);
        if (lum < 0.48) return rgbToHex(168, 168, 163, p.a);
        return color;
    }
    // Deep saturated colors (e.g. #2563eb cobalt, #7c3aed violet, #1e3a8a navy) get lifted for WCAG AA crispness on charcoal
    if (wcagLuminance(p.r, p.g, p.b) < 0.22) {
        return rgbToHex(
            p.r + (255 - p.r) * 0.36,
            p.g + (255 - p.g) * 0.36,
            p.b + (255 - p.b) * 0.36,
            p.a,
        );
    }
    return color;
}

/**
 * Adapt card / shape / badge fills for dark surfaces (non-destructive, idempotent).
 * - White / ivory neutral fills -> warm elevated charcoal `#2e2e2b` (or `#1f1f24` on dark slides)
 * - Dark-neutral translucent pill tints (`#24292f22`) -> soft light tint `#f4f4f224`
 * - Colored translucent tints (`#2563eb18`) -> slightly boosted translucent glow (`+0.09` alpha)
 * - Ultra-light opaque pastels (`#eff6ff`, `#fff7ed`) -> refined dark tinted card surface
 */
export function adaptFillForDarkUi(fill, { cardDarkBg = '#2e2e2b' } = {}) {
    if (!fill || fill === 'none' || fill === 'transparent') return fill;
    const p = parseHexRgba(fill);
    if (!p) return fill;
    const lum = rgbLuminance(p.r, p.g, p.b);
    const neutral = isNeutralRgb(p.r, p.g, p.b);

    // Translucent tints (like pill badges `#24292f22` or pastel card tints `#2563eb18`)
    if (p.a < 0.5) {
        if (neutral && lum < 0.4) {
            return rgbToHex(244, 244, 242, Math.max(0.14, p.a));
        }
        const lift = wcagLuminance(p.r, p.g, p.b) < 0.22 ? 0.36 : 0;
        const lr = lift ? p.r + (255 - p.r) * lift : p.r;
        const lg = lift ? p.g + (255 - p.g) * lift : p.g;
        const lb = lift ? p.b + (255 - p.b) * lift : p.b;
        return rgbToHex(lr, lg, lb, Math.min(0.32, p.a + 0.09));
    }

    // Opaque white / light neutral card surface -> warm charcoal card
    if (neutral && lum > 0.68) {
        return cardDarkBg;
    }

    // Opaque ultra-light tinted pastel (e.g. #eff6ff, #fff7ed, #ecfdf5) -> dark charcoal tinted with that hue
    if (!neutral && lum > 0.74) {
        const base = parseHexRgba(cardDarkBg) || { r: 46, g: 46, b: 43 };
        const minC = Math.min(p.r, p.g, p.b);
        return rgbToHex(
            base.r + (p.r - minC) * 0.35,
            base.g + (p.g - minC) * 0.35,
            base.b + (p.b - minC) * 0.35,
            p.a,
        );
    }

    return fill;
}

/** Non-destructive render-time color adaptation for a single DesignCanvas element on a dark surface. */
export function adaptElementForDarkUi(el, { cardDarkBg = '#2e2e2b' } = {}) {
    if (!el || typeof el !== 'object') return el;

    if (el.type === 'text') {
        return {
            ...el,
            color: el.color ? adaptInkForDarkUi(el.color) : '#f4f4f2',
            bgColor: el.bgColor ? adaptFillForDarkUi(el.bgColor, { cardDarkBg }) : el.bgColor,
        };
    }

    if (el.type === 'icon') {
        return {
            ...el,
            color: adaptInkForDarkUi(el.color || '#1f2328'),
        };
    }

    if (el.type === 'connector') {
        return {
            ...el,
            stroke: adaptInkForDarkUi(el.stroke || '#57606a'),
        };
    }

    if (el.type === 'freehand') {
        return {
            ...el,
            stroke: el.highlighter ? el.stroke : adaptInkForDarkUi(el.stroke || '#1f2328'),
        };
    }

    if (el.type === 'shape') {
        const isLine = el.shape === 'line' || el.shape === 'arrow';
        return {
            ...el,
            fill: isLine ? el.fill : adaptFillForDarkUi(el.fill, { cardDarkBg }),
            stroke: adaptInkForDarkUi(el.stroke),
            textColor: el.textColor ? adaptInkForDarkUi(el.textColor) : '#f4f4f2',
            iconColor: el.iconColor ? adaptInkForDarkUi(el.iconColor) : el.iconColor,
            badgeColor: el.badgeColor ? adaptInkForDarkUi(el.badgeColor) : el.badgeColor,
        };
    }

    return el;
}

/** Adapt a light `VISUAL_STYLES` entry cleanly for dark UI rendering (Read mode, Chat, Suggestions IA). */
export function adaptVisualStyleForDarkUi(style) {
    if (!style || isDarkVisualStyle(style.id)) return style;
    return {
        ...style,
        bg: '#262624',
        cardBg: '#2e2e2b',
        text: '#f4f4f2',
        muted: '#a8a8a3',
        ink: '#d8d8d3',
        tintAlpha: '28',
    };
}

/** Adapt a `VISUAL_PALETTES` entry so dark-ink primary colors stay crisp on dark backgrounds. */
export function adaptVisualPaletteForDarkUi(palette) {
    if (!palette || !Array.isArray(palette.colors)) return palette;
    return {
        ...palette,
        colors: palette.colors.map((c) => adaptInkForDarkUi(c)),
    };
}
