'use strict';

/**
 * <x-sandbox> — renders untrusted HTML or SVG produced by a model.
 *
 * This element *displays* a document; it never runs one on our behalf. Two
 * things make that true, and both matter:
 *
 *   1. `sandbox="allow-scripts"` without `allow-same-origin`. The frame gets an
 *      opaque origin, so scripts inside it cannot read cookies, localStorage,
 *      or reach into the host document. Adding `allow-same-origin` alongside
 *      `allow-scripts` would let the frame remove its own sandbox attribute and
 *      is the one combination that must never appear here.
 *   2. A CSP injected ahead of the document with `default-src 'none'`, so the
 *      page cannot phone home — no fetch, no XHR, no WebSocket, no remote
 *      image, script or font. Inline styles and scripts are permitted because a
 *      self-contained page is exactly what we are showing; everything that
 *      would leave the frame is not.
 *
 * Content is passed through `setContent()` rather than an attribute so a large
 * document never has to be HTML-escaped into the DOM.
 */

/** Blocks every network destination; allows only self-contained content. */
const CSP = [
    "default-src 'none'",
    "style-src 'unsafe-inline'",
    "script-src 'unsafe-inline'",
    "img-src data:",
    "font-src data:",
    "connect-src 'none'",
    "form-action 'none'",
    "frame-src 'none'",
    "base-uri 'none'",
].join('; ');

export class SandboxElement extends HTMLElement {
    constructor() {
        super();
        this.content = '';
        this.frame = null;
    }

    connectedCallback() {
        // Deliberately does not render yet. Content arrives through
        // setContent(), and rendering an empty document first would waste a
        // load — see the note in render() about reassigning srcdoc.
        if (this.content) {
            this.render();
        }
    }

    setContent(content) {
        if (content === this.content && this.frame) {
            return;
        }

        this.content = content || '';
        this.render();
    }

    render() {
        // A fresh iframe every time, rather than reassigning srcdoc on the
        // existing one: assigning srcdoc a second time does not reload the
        // frame, it leaves it blank. Replacing the element is the only
        // reliable way to show new content.
        const frame = document.createElement('iframe');
        frame.className = 'canvas-sandbox';
        frame.setAttribute('sandbox', 'allow-scripts');
        frame.setAttribute('referrerpolicy', 'no-referrer');
        frame.setAttribute('title', this.getAttribute('title') || '');
        frame.srcdoc = this.document();

        this.innerHTML = '';
        this.appendChild(frame);
        this.frame = frame;
    }

    /**
     * SVG arrives as a bare <svg> root, so it is wrapped into a page that
     * centres it. HTML is used as given, with the CSP prepended — a <meta> in
     * the markup ahead of everything else applies to the whole document.
     */
    document() {
        const meta = `<meta http-equiv="Content-Security-Policy" content="${CSP}">`;
        const content = this.content.trim();

        if (this.getAttribute('format') === 'svg') {
            return `<!doctype html><html><head>${meta}<style>`
                + 'html,body{margin:0;height:100%;display:flex;align-items:center;'
                + 'justify-content:center;background:#fff}svg{max-width:100%;'
                + 'max-height:100%}</style></head><body>' + content + '</body></html>';
        }

        // A fragment rather than a full document still renders correctly once
        // the CSP is in front of it.
        if (!/<html[\s>]/i.test(content)) {
            return `<!doctype html><html><head>${meta}</head><body>${content}</body></html>`;
        }

        if (/<head[\s>]/i.test(content)) {
            return content.replace(/<head[^>]*>/i, (match) => match + meta);
        }

        // A document with <html> but no <head>: put the CSP directly after the
        // opening tag, which is still ahead of anything that could fetch.
        return content.replace(/<html[^>]*>/i, (match) => `${match}<head>${meta}</head>`);
    }
}
