/**
 * Offline self-contained visual diagram renderer for DemoBox Chromium PDF exports (`StudioPdfRenderer`).
 * Bundled into `public/assets/visual-pdf-renderer.js` and inlined into PDF HTML only when `.pdf-visual-source`
 * blocks are present. Executes synchronously during `page.setContent(html, { waitUntil: 'load' })`.
 */

import { parseVisualJson } from './visual-spec.js';
import { getVisualStyle } from './visual-styles.js';
import { BRAND_KIT_PALETTE_ID, isDarkBrandKitSnapshot } from './visual-brand-kit.js';
import { isDarkVisualStyle } from './visual-dark-adapt.js';
import { renderVisualSvgString } from './visual-svg.js';

function decodeBase64Utf8(b64) {
    const bin = atob(b64);
    const bytes = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i += 1) {
        bytes[i] = bin.charCodeAt(i);
    }
    return new TextDecoder('utf-8').decode(bytes);
}

function renderAllPdfVisuals() {
    const nodes = Array.from(document.querySelectorAll('.pdf-visual-source[data-visual]'));
    for (const el of nodes) {
        if (el.classList.contains('pdf-visual-rendered')) continue;
        const encoded = (el.getAttribute('data-visual') || '').trim();
        if (!encoded) continue;
        try {
            const raw = encoded.startsWith('{') ? encoded : decodeBase64Utf8(encoded);
            const spec = parseVisualJson(raw);
            const style = getVisualStyle(spec.style);
            const isExplicitDark = isDarkVisualStyle(style.id)
                || (spec.palette === BRAND_KIT_PALETTE_ID && isDarkBrandKitSnapshot(spec.brandKit));
            const svg = renderVisualSvgString(spec, {
                transparentBg: !isExplicitDark,
                darkUi: false,
                preferElements: true,
                fitContent: true,
            });
            el.innerHTML = svg;
            const svgEl = el.querySelector(':scope > svg');
            if (svgEl) {
                const naturalW = Number(svgEl.getAttribute('width')) || 720;
                svgEl.style.width = '100%';
                svgEl.style.maxWidth = `${Math.min(720, Math.max(240, naturalW))}px`;
                svgEl.style.height = 'auto';
                svgEl.style.display = 'block';
                svgEl.style.margin = '0 auto';
            }
            el.classList.add('pdf-visual-rendered');
        } catch {
            // Leave empty rather than dumping ugly raw JSON into an editorial PDF
            el.innerHTML = '';
        }
    }
}

if (typeof window !== 'undefined') {
    window.__renderDemoBoxPdfVisuals = renderAllPdfVisuals;
}
if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', renderAllPdfVisuals, { once: true });
    } else {
        renderAllPdfVisuals();
    }
}
