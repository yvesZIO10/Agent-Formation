/**
 * Pure Brand Kit -> Visual & Slide Theme Engine.
 * Zero React/DOM dependency so it runs identically in:
 * - Browser (Documents, Atelier Visuel, Presentations 16:9, Chat)
 * - Offline Chromium PDF export (`visual-pdf-renderer.js`)
 * - Node unit tests (`node --test`)
 */

import { parseHexRgba, wcagLuminance } from './visual-dark-adapt.js';

export const BRAND_KIT_PALETTE_ID = 'brand-kit';

const HEX_6_RE = /^#[0-9a-f]{6}$/i;
const HEX_3_RE = /^#[0-9a-f]{3}$/i;

export function normalizeHex6(raw) {
    if (typeof raw !== 'string') return null;
    const s = raw.trim();
    if (HEX_6_RE.test(s)) return s.toLowerCase();
    if (HEX_3_RE.test(s)) {
        return `#${s[1]}${s[1]}${s[2]}${s[2]}${s[3]}${s[3]}`.toLowerCase();
    }
    return null;
}

function hexToHsl(hex) {
    const p = parseHexRgba(hex);
    if (!p) return null;
    const r = p.r / 255;
    const g = p.g / 255;
    const b = p.b / 255;
    const max = Math.max(r, g, b);
    const min = Math.min(r, g, b);
    let h = 0;
    let s = 0;
    const l = (max + min) / 2;
    if (max !== min) {
        const d = max - min;
        s = l > 0.5 ? d / (2 - max - min) : d / (max + min);
        if (max === r) h = (g - b) / d + (g < b ? 6 : 0);
        else if (max === g) h = (b - r) / d + 2;
        else h = (r - g) / d + 4;
        h /= 6;
    }
    return { h: h * 360, s, l };
}

function hslToHex(h, s, l) {
    const hue = ((h % 360) + 360) % 360 / 360;
    const sat = Math.max(0, Math.min(1, s));
    const lig = Math.max(0, Math.min(1, l));
    const q = lig < 0.5 ? lig * (1 + sat) : lig + sat - lig * sat;
    const p = 2 * lig - q;
    const hue2rgb = (tRaw) => {
        let t = tRaw;
        if (t < 0) t += 1;
        if (t > 1) t -= 1;
        if (t < 1 / 6) return p + (q - p) * 6 * t;
        if (t < 1 / 2) return q;
        if (t < 2 / 3) return p + (q - p) * (2 / 3 - t) * 6;
        return p;
    };
    const r = sat === 0 ? lig : hue2rgb(hue + 1 / 3);
    const g = sat === 0 ? lig : hue2rgb(hue);
    const b = sat === 0 ? lig : hue2rgb(hue - 1 / 3);
    const to2 = (v) => Math.max(0, Math.min(255, Math.round(v * 255))).toString(16).padStart(2, '0');
    return `#${to2(r)}${to2(g)}${to2(b)}`;
}

function contrastRatio(hexA, hexB) {
    const a = parseHexRgba(hexA);
    const b = parseHexRgba(hexB);
    if (!a || !b) return 1;
    const la = wcagLuminance(a.r, a.g, a.b);
    const lb = wcagLuminance(b.r, b.g, b.b);
    const hi = Math.max(la, lb);
    const lo = Math.min(la, lb);
    return (hi + 0.05) / (lo + 0.05);
}

function hexWcagLum(hex) {
    const p = parseHexRgba(hex);
    if (!p) return null;
    return wcagLuminance(p.r, p.g, p.b);
}

function cleanFontFamily(raw) {
    if (typeof raw !== 'string') return null;
    const cleaned = raw.trim().replace(/[;{}<>]/g, '').slice(0, 120);
    return cleaned || null;
}

export function buildFontStack(family, fallback = 'Inter, system-ui, -apple-system, sans-serif') {
    const f = cleanFontFamily(family);
    if (!f) return null;
    if (f.includes(',')) return f;
    return `"${f}", ${fallback}`;
}

/** Generate harmonious companion shades when a Brand Kit only defines 1 or 2 accent colors. */
function deriveCompanionAccents(seedHex, existing) {
    const out = [...existing];
    const hsl = hexToHsl(seedHex);
    if (!hsl) return out;
    const candidates = [
        hslToHex(hsl.h + 28, Math.max(0.35, Math.min(0.82, hsl.s * 0.92)), Math.max(0.34, Math.min(0.56, hsl.l))),
        hslToHex(hsl.h - 28, Math.max(0.32, Math.min(0.8, hsl.s * 0.88)), Math.max(0.32, Math.min(0.54, hsl.l * 0.92))),
        hslToHex(hsl.h + 180, Math.max(0.28, Math.min(0.68, hsl.s * 0.72)), Math.max(0.36, Math.min(0.54, hsl.l))),
        hslToHex(hsl.h, Math.max(0.25, hsl.s * 0.8), Math.max(0.24, Math.min(0.42, hsl.l * 0.72))),
    ];
    for (const c of candidates) {
        if (out.length >= 4) break;
        if (!out.includes(c)) out.push(c);
    }
    return out;
}

/**
 * Normalize an already-serialized `spec.brandKit` snapshot so it is safe across
 * Documents, Presentations, Chat, and offline PDF export.
 */
export function normalizeBrandKitSnapshot(raw) {
    if (!raw || typeof raw !== 'object') return null;
    const rawColors = Array.isArray(raw.colors)
        ? raw.colors.map(normalizeHex6).filter(Boolean)
        : [];
    const primary = normalizeHex6(raw.primary) || rawColors[0] || null;
    if (!primary && rawColors.length === 0) return null;

    const dedup = [];
    const push = (hex) => {
        const n = normalizeHex6(hex);
        if (n && !dedup.includes(n)) dedup.push(n);
    };
    if (primary) push(primary);
    for (const c of rawColors) push(c);

    const allColors = [];
    const pushAll = (hex) => {
        const n = normalizeHex6(hex);
        if (n && !allColors.includes(n)) allColors.push(n);
    };
    for (const c of (Array.isArray(raw.allColors) ? raw.allColors : dedup)) pushAll(c);
    for (const c of dedup) pushAll(c);

    const background = normalizeHex6(raw.background);
    const surface = normalizeHex6(raw.surface);
    const text = normalizeHex6(raw.text);
    const secondary = normalizeHex6(raw.secondary) || dedup[1] || null;

    const colors = dedup.length >= 3 ? dedup.slice(0, 6) : deriveCompanionAccents(primary || dedup[0], dedup);

    return {
        name: String(raw.name || 'Brand Kit').trim().slice(0, 80) || 'Brand Kit',
        colors,
        allColors: allColors.slice(0, 12),
        primary: colors[0],
        secondary: secondary || colors[1] || colors[0],
        background,
        surface,
        text,
        headingFont: cleanFontFamily(raw.headingFont),
        bodyFont: cleanFontFamily(raw.bodyFont),
        monoFont: cleanFontFamily(raw.monoFont),
        logoUrl: typeof raw.logoUrl === 'string' && raw.logoUrl.trim() ? raw.logoUrl.trim().slice(0, 1000) : null,
    };
}

/**
 * Convert a workspace's normalized Brand Kit API payload (`GET /api/workspaces/:id/brand-kit`)
 * + optional `workspace` metadata into a self-contained visual Brand Kit theme snapshot.
 * Returns `null` if no brand colors or accent are configured yet.
 */
export function buildBrandKitSnapshot(kit, workspace = null) {
    const rawColors = Array.isArray(kit?.colors) ? kit.colors : [];
    const rawFonts = Array.isArray(kit?.fonts) ? kit.fonts : [];
    const rawLogos = Array.isArray(kit?.logos) ? kit.logos : [];

    const byRole = {
        primary: [],
        secondary: [],
        accent: [],
        background: [],
        surface: [],
        text: [],
    };
    const allColors = [];
    for (const entry of rawColors) {
        const hex = normalizeHex6(entry?.hex);
        if (!hex) continue;
        if (!allColors.includes(hex)) allColors.push(hex);
        const role = String(entry?.role || 'accent').toLowerCase();
        if (byRole[role]) byRole[role].push(hex);
        else byRole.accent.push(hex);
    }

    const wsAccent = normalizeHex6(workspace?.appearance?.accent);
    if (wsAccent && !allColors.includes(wsAccent)) {
        allColors.unshift(wsAccent);
    }

    const background = byRole.background[0] || null;
    const surface = byRole.surface[0] || null;
    const text = byRole.text[0] || null;
    const bgIsDark = background ? (hexWcagLum(background) ?? 1) < 0.25 : false;

    // Collect usable accent colors for diagram cards, badges, icons & connectors
    const accentCandidates = [
        ...byRole.primary,
        ...(byRole.primary.length === 0 && wsAccent ? [wsAccent] : []),
        ...byRole.secondary,
        ...byRole.accent,
    ];
    const accents = [];
    for (const hex of accentCandidates) {
        if (accents.includes(hex)) continue;
        const lum = hexWcagLum(hex);
        // Avoid invisible white-on-white or black-on-black card strokes when other accents exist
        if (!bgIsDark && lum !== null && lum > 0.90) continue;
        if (bgIsDark && lum !== null && lum < 0.04) continue;
        accents.push(hex);
    }
    if (accents.length === 0) {
        // Fall back to any non-background brand color or workspace accent
        for (const hex of allColors) {
            if (hex === background) continue;
            const lum = hexWcagLum(hex);
            if (!bgIsDark && lum !== null && lum > 0.92) continue;
            if (!accents.includes(hex)) accents.push(hex);
        }
    }
    if (accents.length === 0 && allColors.length > 0) {
        accents.push(allColors[0]);
    }

    const headingFont = cleanFontFamily(rawFonts.find((f) => f?.role === 'heading')?.family || rawFonts.find((f) => f?.role === 'heading')?.name);
    const bodyFont = cleanFontFamily(rawFonts.find((f) => f?.role === 'body')?.family || rawFonts.find((f) => f?.role === 'body')?.name);
    const monoFont = cleanFontFamily(rawFonts.find((f) => f?.role === 'mono')?.family || rawFonts.find((f) => f?.role === 'mono')?.name);
    const logoUrl = rawLogos[0]?.url || workspace?.logo_url || null;

    if (accents.length === 0 && !headingFont && !bodyFont) {
        return null;
    }

    return normalizeBrandKitSnapshot({
        name: workspace?.name && !workspace?.is_personal ? workspace.name : 'Brand Kit',
        colors: accents.length > 0 ? accents : ['#fa5d19'],
        allColors: allColors.length > 0 ? allColors : ['#fa5d19'],
        primary: accents[0] || '#fa5d19',
        secondary: byRole.secondary[0] || accents[1] || null,
        background,
        surface,
        text,
        headingFont,
        bodyFont,
        monoFont,
        logoUrl,
    });
}

export function isDarkBrandKitSnapshot(snapshot) {
    if (!snapshot?.background) return false;
    const lum = hexWcagLum(snapshot.background);
    return lum !== null && lum < 0.25;
}

/**
 * Resolve the effective palette for a `VisualSpec`:
 * returns the live Brand Kit palette when `spec.palette === 'brand-kit'` & `spec.brandKit` is attached,
 * otherwise delegates to preset `getVisualPalette`.
 */
export function resolveVisualPalette(spec, fallbackGetPalette) {
    if (spec?.palette === BRAND_KIT_PALETTE_ID && spec?.brandKit) {
        const snap = normalizeBrandKitSnapshot(spec.brandKit);
        if (snap) {
            return {
                id: BRAND_KIT_PALETTE_ID,
                name: snap.name || 'Brand Kit',
                colors: snap.colors,
                brandKit: snap,
            };
        }
    }
    return fallbackGetPalette(spec?.palette);
}

/**
 * Enrich a visual style object with the Brand Kit's typography, background, surface, and text contrast
 * when `spec.palette === 'brand-kit'` is active.
 */
export function resolveVisualStyleWithBrandKit(baseStyle, spec) {
    if (spec?.palette !== BRAND_KIT_PALETTE_ID || !spec?.brandKit) {
        return baseStyle;
    }
    const snap = normalizeBrandKitSnapshot(spec.brandKit);
    if (!snap) return baseStyle;

    const explicitDarkStyle = baseStyle.id === 'dark' || baseStyle.id === 'blueprint';
    const next = { ...baseStyle };

    if (snap.headingFont) {
        next.titleFont = buildFontStack(snap.headingFont, baseStyle.titleFont);
    }
    if (snap.bodyFont) {
        next.bodyFont = buildFontStack(snap.bodyFont, baseStyle.bodyFont);
    }

    if (!explicitDarkStyle) {
        const bgLum = snap.background ? hexWcagLum(snap.background) : null;
        if (snap.background && bgLum !== null) {
            // Keep near-pure white seamless on document pages; tint colored/dark brand backgrounds
            next.bg = bgLum > 0.96 ? '#ffffff' : snap.background;
        }
        const effectiveBg = next.bg || '#ffffff';
        const darkBg = (hexWcagLum(effectiveBg) ?? 1) < 0.25;

        if (snap.surface && contrastRatio(snap.surface, effectiveBg) >= 1.05) {
            next.cardBg = snap.surface;
        } else if (darkBg) {
            next.cardBg = '#1e2028';
        }

        if (snap.text && contrastRatio(snap.text, next.cardBg || effectiveBg) >= 4.2) {
            next.text = snap.text;
        } else if (darkBg) {
            next.text = '#f4f4f5';
            next.muted = '#a1a1aa';
        }

        next.ink = snap.primary || baseStyle.ink;
    }

    return next;
}

/**
 * Restyle an existing atomic `DesignCanvas` element array IN PLACE with the Brand Kit's
 * colors and typography — preserving every user drag, resize, icon swap, and custom shape!
 * Works identically on Document visuals, Atelier Visuel frames, AND 16:9 Presentation slides!
 */
export function applyBrandKitToElements(elements, rawBrandKit, styleObj = null) {
    const snap = normalizeBrandKitSnapshot(rawBrandKit);
    if (!snap || !Array.isArray(elements)) return elements;

    const colors = snap.colors;
    const isDarkBg = (styleObj && (styleObj.id === 'dark' || styleObj.id === 'blueprint'))
        || isDarkBrandKitSnapshot(snap);
    const effectiveBg = styleObj?.bg || (isDarkBg ? (snap.background || '#141417') : '#ffffff');
    const cardBg = isDarkBg
        ? (snap.surface && (hexWcagLum(snap.surface) ?? 0) < 0.35 ? snap.surface : (styleObj?.cardBg || '#1e2028'))
        : (snap.surface && (hexWcagLum(snap.surface) ?? 1) > 0.85 ? snap.surface : '#ffffff');
    const resolvedText = (snap.text && contrastRatio(snap.text, cardBg) >= 4.2)
        ? snap.text
        : (isDarkBg ? '#f4f4f5' : '#1f2328');
    const headingStack = snap.headingFont ? buildFontStack(snap.headingFont) : null;
    const bodyStack = snap.bodyFont ? buildFontStack(snap.bodyFont) : null;

    // Assign each card group (or standalone shape) a consistent Brand Kit accent color
    const groupAccentMap = new Map();
    let cardIdx = 0;
    const resolveGroupKey = (el) => el.subGroupId || el.groupId || el.id;

    for (const el of elements) {
        if (el?.type === 'shape' && el.shape !== 'line' && el.shape !== 'arrow' && el.shape !== 'pill') {
            const key = resolveGroupKey(el);
            if (!groupAccentMap.has(key)) {
                groupAccentMap.set(key, colors[cardIdx % colors.length]);
                cardIdx += 1;
            }
        }
    }

    let looseIdx = 0;
    return elements.map((el) => {
        if (!el || typeof el !== 'object') return el;
        const gKey = resolveGroupKey(el);
        const accent = groupAccentMap.get(gKey) || colors[looseIdx % colors.length];

        if (el.type === 'shape') {
            if (el.shape === 'line' || el.shape === 'arrow') {
                return { ...el, stroke: snap.primary };
            }
            if (el.shape === 'pill') {
                const pillAccent = groupAccentMap.get(gKey) || snap.primary;
                return {
                    ...el,
                    fill: `${pillAccent}24`,
                    textColor: pillAccent,
                    ...(bodyStack ? { customFontFamily: bodyStack } : {}),
                };
            }
            const shapeAccent = groupAccentMap.get(gKey) || colors[looseIdx++ % colors.length];
            const fillHex = isDarkBg
                ? cardBg
                : `${shapeAccent}14`;
            return {
                ...el,
                stroke: shapeAccent,
                fill: fillHex,
                textColor: resolvedText,
                iconColor: shapeAccent,
                badgeColor: shapeAccent,
                ...(bodyStack ? { customFontFamily: bodyStack } : {}),
            };
        }

        if (el.type === 'icon') {
            const iconAccent = groupAccentMap.get(gKey) || colors[looseIdx++ % colors.length];
            return { ...el, color: iconAccent };
        }

        if (el.type === 'connector') {
            return { ...el, stroke: snap.primary };
        }

        if (el.type === 'freehand' && !el.highlighter) {
            return { ...el, stroke: snap.primary };
        }

        if (el.type === 'text') {
            const isHeading = el.slot === 'title'
                || el.fontFamily === 'heading'
                || (!el.groupId && (Number(el.fontSize) || 20) >= 26);
            const customFont = isHeading ? (headingStack || bodyStack) : bodyStack;
            return {
                ...el,
                color: isHeading && snap.text ? resolvedText : resolvedText,
                ...(customFont ? { customFontFamily: customFont } : {}),
            };
        }

        return el;
    });
}
